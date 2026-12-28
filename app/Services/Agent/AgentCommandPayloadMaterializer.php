<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Enums\AgentCommandType;
use App\Exceptions\Agent\CommandConflictException;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\Project;
use App\Models\ProjectDomain;
use App\Services\CustomDomain\CustomDomainPolicy;
use App\Support\Runtime\RuntimeFeatures;
use Illuminate\Support\Facades\Crypt;

/**
 * Shape the stored command payload for the node that is about to receive it.
 * Secrets stay encrypted at rest in `agent_commands.payload`; they are only
 * decrypted on the wire for the node the command is pinned to.
 */
final class AgentCommandPayloadMaterializer
{
    /** Key of the encrypted password in CreateDatabase, RotateDatabasePassword, CreateValkey, and RotateValkeyPassword payloads. */
    public const PASSWORD_KEY = 'password';

    /** Key of the encrypted secret access key in CreateBucket and RotateBucketKey payloads. */
    public const SECRET_KEY = 'secret_access_key';

    /** Key of a project's custom domains on the route-writing commands and UpdateProjectDomains (ADR-024). */
    public const CUSTOM_DOMAINS_KEY = 'custom_domains';

    /** Key of whether search engines are asked to leave the site out, on the route-writing commands and UpdateProjectSearchHidden. */
    public const SEARCH_HIDDEN_KEY = 'search_hidden';

    /** Key of the static site request on DeployProject (sakala-agent `static-files`). */
    public const STATIC_FILES_KEY = 'static_files';

    /**
     * @return array<string, mixed>|object
     */
    public function forNode(AgentCommand $command, AgentNode $viewer): array|object
    {
        $payload = $command->type->carriesPayload() ? ($command->payload ?? []) : [];
        $payload = $this->withCustomDomains($command, $viewer, $payload);
        $payload = $this->withSearchHidden($command, $viewer, $payload);
        $payload = $this->withStaticFiles($command, $viewer, $payload);

        if ($payload === []) {
            return (object) [];
        }

        if ($command->type->carriesEnvironment()) {
            if ($command->agent_node_id !== $viewer->id) {
                // Poll and claim already scope DeployProject and RunJob to their target;
                // this guard keeps secrets from ever leaving for another node.
                throw new CommandConflictException($command);
            }

            $environment = $this->decryptEnvironment($payload['environment'] ?? []);

            // serde expects a map here; an empty PHP array would serialise as `[]`.
            $payload['environment'] = $environment === [] ? (object) [] : $environment;
        }

        if ($command->type->carriesDatabasePassword()) {
            if ($command->agent_node_id !== $viewer->id) {
                // Database commands are pinned to the database's node; the
                // password never leaves for another one.
                throw new CommandConflictException($command);
            }

            if (is_string($payload[self::PASSWORD_KEY] ?? null)) {
                $payload[self::PASSWORD_KEY] = Crypt::decryptString($payload[self::PASSWORD_KEY]);
            }
        }

        if ($command->type->carriesValkeyPassword()) {
            if ($command->agent_node_id !== $viewer->id) {
                // Valkey commands are pinned to the store's node; the
                // password never leaves for another one.
                throw new CommandConflictException($command);
            }

            if (is_string($payload[self::PASSWORD_KEY] ?? null)) {
                $payload[self::PASSWORD_KEY] = Crypt::decryptString($payload[self::PASSWORD_KEY]);
            }
        }

        if ($command->type->carriesBucketSecret()) {
            if ($command->agent_node_id !== $viewer->id) {
                // Bucket commands are pinned to the bucket's node; the secret
                // never leaves for another one.
                throw new CommandConflictException($command);
            }

            if (is_string($payload[self::SECRET_KEY] ?? null)) {
                $payload[self::SECRET_KEY] = Crypt::decryptString($payload[self::SECRET_KEY]);
            }
        }

        return $payload;
    }

    /**
     * The project's custom domains as they are when the node polls, not when
     * the command was created (ADR-024), so a command that waited in the
     * queue never puts back a domain removed meanwhile. Only for a node with
     * the `custom-domains` capability and while the feature is on; otherwise
     * the route-writing commands carry no field and the node keeps what its
     * route has. UpdateProjectDomains requires the field, so while the
     * feature is off it carries an empty list.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withCustomDomains(AgentCommand $command, AgentNode $viewer, array $payload): array
    {
        $updatesDomains = $command->type === AgentCommandType::UpdateProjectDomains;

        if ((! $updatesDomains && ! $command->type->writesProjectRoute())
            || $command->project_id === null
            || ! $viewer->hasCapability(AgentCommandType::CUSTOM_DOMAINS_CAPABILITY)) {
            return $payload;
        }

        if (! CustomDomainPolicy::enabled()) {
            return $updatesDomains ? [self::CUSTOM_DOMAINS_KEY => []] : $payload;
        }

        $payload[self::CUSTOM_DOMAINS_KEY] = ProjectDomain::activeHostnamesFor($command->project_id);

        return $payload;
    }

    /**
     * The project's `search_hidden` as it is when the node polls, like its
     * custom domains, on every command that writes the project's route and on
     * UpdateProjectSearchHidden. A node without the `search-hidden`
     * capability gets the payload it got before.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withSearchHidden(AgentCommand $command, AgentNode $viewer, array $payload): array
    {
        if (($command->type !== AgentCommandType::UpdateProjectSearchHidden && ! $command->type->writesProjectRoute())
            || $command->project_id === null
            || ! $viewer->hasCapability(AgentCommandType::SEARCH_HIDDEN_CAPABILITY)) {
            return $payload;
        }

        $payload[self::SEARCH_HIDDEN_KEY] = (bool) Project::withTrashed()->whereKey($command->project_id)->value('search_hidden');

        return $payload;
    }

    /**
     * `static_files: true` on a DeployProject for a node with the
     * `static-files` capability while the feature is on, decided when the
     * node polls like `custom_domains`, so a command that waited for a node
     * follows the node it lands on. The agent still decides per image and
     * answers `serving: files|container`. Without both, the payload is what
     * it was before the feature.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withStaticFiles(AgentCommand $command, AgentNode $viewer, array $payload): array
    {
        if ($command->type !== AgentCommandType::DeployProject
            || ! RuntimeFeatures::staticFilesEnabled()
            || ! $viewer->hasCapability(AgentNode::STATIC_FILES_CAPABILITY)) {
            return $payload;
        }

        $payload[self::STATIC_FILES_KEY] = true;

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $environment
     * @return array<string, string>
     */
    private function decryptEnvironment(array $environment): array
    {
        $plain = [];

        foreach ($environment as $key => $value) {
            $plain[(string) $key] = Crypt::decryptString((string) $value);
        }

        return $plain;
    }
}
