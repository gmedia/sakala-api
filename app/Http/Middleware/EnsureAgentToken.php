<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\AgentAuthStatus;
use App\Models\AgentNode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureAgentToken
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // The `Bearer` scheme is case-insensitive (RFC 6750); read like the Edge middleware.
        $token = $request->bearerToken();
        $agentId = $request->header('X-Agent-Id');

        if (! $token || ! $agentId) {
            abort(401, 'Unauthorized');
        }

        $agent = AgentNode::where('agent_id', $agentId)->first();

        if (! $agent) {
            abort(401, 'Unauthorized');
        }

        $expected = hash_hmac('sha256', $token, (string) config('app.key'));
        if (! hash_equals($agent->token_hash, $expected)) {
            abort(401, 'Unauthorized');
        }

        if ($agent->auth_status !== AgentAuthStatus::Active) {
            abort(403, 'Forbidden');
        }

        $request->merge(['agent' => $agent]);

        return $next($request);
    }
}
