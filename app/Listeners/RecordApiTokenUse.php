<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\PersonalAccessToken;
use App\Services\ApiToken\ApiTokenPolicy;
use Illuminate\Http\Request;
use Laravel\Sanctum\Events\TokenAuthenticated;

/**
 * Records when and from where a personal access token was last used, for the
 * Console list ("2 jam lalu dari 103.x.x.x"). Sanctum's own `last_used_at`
 * write is off (`sanctum.last_used_at`) because it writes on every request;
 * this one writes at most once per LAST_USED_RESOLUTION_SECONDS per token,
 * or at once when the IP address or user agent changed. Only the latest
 * value is kept. Sanctum fires the event only after ApiTokenAuthentication
 * accepted the token.
 */
final class RecordApiTokenUse
{
    public function __construct(
        private readonly Request $request,
    ) {}

    public function handle(TokenAuthenticated $event): void
    {
        $token = $event->token;

        if (! $token instanceof PersonalAccessToken) {
            return;
        }

        $ip = $this->request->ip();
        $ip = $ip === null ? null : mb_substr($ip, 0, ApiTokenPolicy::IP_MAX_LENGTH);
        $userAgent = $this->request->userAgent();
        $userAgent = $userAgent === null || $userAgent === '' ? null : mb_substr($userAgent, 0, ApiTokenPolicy::USER_AGENT_MAX_LENGTH);

        $recent = $token->last_used_at !== null
            && $token->last_used_at->gt(now()->subSeconds(ApiTokenPolicy::LAST_USED_RESOLUTION_SECONDS));

        if ($recent && $token->last_used_ip === $ip && $token->last_used_user_agent === $userAgent) {
            return;
        }

        // Like Sanctum's own write: a read-only request stays read-only for the
        // sticky read/write connection logic.
        $connection = $token->getConnection();
        $hadModifiedRecords = $connection->hasModifiedRecords();

        $token->forceFill([
            'last_used_at' => now(),
            'last_used_ip' => $ip,
            'last_used_user_agent' => $userAgent,
        ]);
        $token->timestamps = false;
        $token->saveQuietly();
        $token->timestamps = true;

        $connection->setRecordModificationState($hadModifiedRecords);
    }
}
