<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Scramble\TokenApiDocumentation;
use App\Support\Scramble\TokenApiFieldTables;
use Illuminate\Console\Command;
use JsonException;

/**
 * Writes the field tables of docs/TOKEN_API.md from the committed token API
 * snapshot (TokenApiFieldTables). `composer docs:export:token` runs it after
 * exporting the snapshot; `--check` only reports whether the document is
 * current, for the test suite.
 */
final class RenderTokenApiTablesCommand extends Command
{
    /** The contract document whose tables are generated, relative to the repository root. */
    public const DOCUMENT_PATH = 'docs/TOKEN_API.md';

    protected $signature = 'docs:token-api-tables
        {--check : Only compare; exit 1 when docs/TOKEN_API.md is out of date}';

    protected $description = 'Render the token API field tables in docs/TOKEN_API.md from docs/openapi/token-v1.json';

    public function handle(TokenApiFieldTables $tables): int
    {
        $snapshot = file_get_contents(base_path(TokenApiDocumentation::SNAPSHOT_PATH));
        $markdown = file_get_contents(base_path(self::DOCUMENT_PATH));

        if ($snapshot === false || $markdown === false) {
            $this->components->error('The snapshot or docs/TOKEN_API.md cannot be read.');

            return self::FAILURE;
        }

        try {
            /** @var array<string, mixed> $document */
            $document = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->components->error('The snapshot is not valid JSON.');

            return self::FAILURE;
        }

        $updated = $tables->replaceIn($markdown, $tables->render($document));

        if ($updated === null) {
            $this->components->error('docs/TOKEN_API.md has no token-api-tables markers.');

            return self::FAILURE;
        }

        if ($this->option('check')) {
            if ($updated !== $markdown) {
                $this->components->error('docs/TOKEN_API.md is out of date: run composer docs:export:token.');

                return self::FAILURE;
            }

            $this->components->info('docs/TOKEN_API.md matches the snapshot.');

            return self::SUCCESS;
        }

        file_put_contents(base_path(self::DOCUMENT_PATH), $updated);
        $this->components->info('docs/TOKEN_API.md tables written.');

        return self::SUCCESS;
    }
}
