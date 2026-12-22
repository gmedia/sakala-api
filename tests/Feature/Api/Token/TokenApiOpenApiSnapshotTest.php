<?php

declare(strict_types=1);

use App\Support\Scramble\TokenApiDocumentation;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * The committed contract of the token API (api #130, PR C):
 * docs/OPENAPI.md and docs/TOKEN_API.md. A change to a token route, its
 * request, or a resource it returns changes the generated document; this
 * test then fails until the snapshot is exported again
 * (`composer docs:export:token`), and CI's oasdiff job decides whether that
 * change breaks clients.
 */

uses(RefreshDatabase::class);

/** @return array<string, mixed> */
function tokenApiGeneratedDocument(): array
{
    config()->set('scramble.enabled', true);

    /** @var array<string, mixed> */
    return test()->getJson('/docs/token-api.json')->assertOk()->json();
}

/** @return array<string, mixed> */
function tokenApiSnapshot(): array
{
    /** @var array<string, mixed> */
    return json_decode((string) file_get_contents(base_path(TokenApiDocumentation::SNAPSHOT_PATH)), true, flags: JSON_THROW_ON_ERROR);
}

test('the committed snapshot is the document the code generates; run composer docs:export:token after a change', function (): void {
    expect(tokenApiGeneratedDocument())->toBe(tokenApiSnapshot());
});

test('the snapshot covers exactly the token routes, each behind the bearer scheme with its scope', function (): void {
    $snapshot = tokenApiSnapshot();
    $operations = [];

    foreach ($snapshot['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            $operations['api.'.$operation['operationId']] = [
                'method' => strtoupper($method),
                'path' => ltrim(str_replace('{environmentVariable}', '{variable}', $path), '/'),
                'scopes' => $operation['security'][0][TokenApiDocumentation::SECURITY_SCHEME],
            ];
        }
    }

    $expected = array_map(static fn (array $endpoint): array => [
        'method' => $endpoint['method'],
        'path' => $endpoint['path'],
        'scopes' => $endpoint['scope'] === null ? [] : [$endpoint['scope']->value],
    ], tokenApiEndpoints());

    ksort($operations);
    ksort($expected);

    expect($operations)->toBe($expected)
        ->and($snapshot['servers'])->toBe([['url' => '/api/token/v1']])
        ->and($snapshot['components']['securitySchemes'][TokenApiDocumentation::SECURITY_SCHEME])->toMatchArray(['type' => 'http', 'scheme' => 'bearer'])
        ->and($snapshot['components']['responses']['AuthenticationException']['content']['application/json']['schema']['properties']['code']['enum'])->toBe(['TOKEN_INVALID'])
        ->and($snapshot['components']['responses']['AuthorizationException']['content']['application/json']['schema']['properties']['code']['enum'])->toBe(['TOKEN_SCOPE_MISSING']);

    // Only deploy and rollback need the current terms, so only their 403 names that code.
    foreach (['/projects/{project}/deployments', '/projects/{project}/deployments/{deployment}/rollback'] as $path) {
        expect($snapshot['paths'][$path]['post']['responses']['403']['content']['application/json']['schema']['properties']['code']['enum'])
            ->toBe(['TOKEN_SCOPE_MISSING', 'LEGAL_ACCEPTANCE_REQUIRED']);
    }
});

test('the Console document never includes the token API', function (): void {
    config()->set('scramble.enabled', true);

    $paths = array_keys($this->getJson('/docs/api.json')->assertOk()->json('paths'));

    expect(array_filter($paths, static fn (string $path): bool => str_starts_with($path, '/token/')))->toBe([])
        ->and($paths)->toContain('/v1/app/projects');
});
