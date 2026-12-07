<?php

declare(strict_types=1);

use App\Enums\AgentAuthStatus;
use App\Http\Middleware\EnsureAgentToken;
use App\Models\AgentNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

/*
 * Characterization of the agent token read after moving to
 * Request::bearerToken(), as EnsureEdgeToken already does.
 */

const AGENT_MIDDLEWARE_TOKEN = 'agent-secret-token';

function agentMiddlewareStatus(?string $authorization, ?string $agentId): int
{
    $request = Request::create('/api/agent/v1/heartbeat', 'POST');

    if ($authorization !== null) {
        $request->headers->set('Authorization', $authorization);
    }

    if ($agentId !== null) {
        $request->headers->set('X-Agent-Id', $agentId);
    }

    try {
        return (new EnsureAgentToken)->handle($request, fn (): Response => new Response('ok'))->getStatusCode();
    } catch (HttpException $exception) {
        return $exception->getStatusCode();
    }
}

test('the agent token is read from the Bearer header', function (?string $authorization, bool $withAgentId, int $status): void {
    $agent = AgentNode::factory()->create([
        'auth_status' => AgentAuthStatus::Active,
        'token_hash' => hash_hmac('sha256', AGENT_MIDDLEWARE_TOKEN, (string) config('app.key')),
    ]);

    expect(agentMiddlewareStatus($authorization, $withAgentId ? $agent->agent_id : null))->toBe($status);
})->with([
    'the agent form' => ['Bearer '.AGENT_MIDDLEWARE_TOKEN, true, 200],
    'lower-case scheme (RFC 6750)' => ['bearer '.AGENT_MIDDLEWARE_TOKEN, true, 200],
    'no agent id' => ['Bearer '.AGENT_MIDDLEWARE_TOKEN, false, 401],
    'no header' => [null, true, 401],
    'empty token' => ['Bearer ', true, 401],
    'another scheme' => ['Basic '.AGENT_MIDDLEWARE_TOKEN, true, 401],
    'a wrong token' => ['Bearer wrong-token', true, 401],
    'the token without a scheme' => [AGENT_MIDDLEWARE_TOKEN, true, 401],
]);
