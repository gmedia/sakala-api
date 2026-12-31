<?php

declare(strict_types=1);

use App\Enums\NotificationCategory;
use App\Http\Resources\Api\V1\Deployment\DeploymentResource;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\DeploymentEvent;
use App\Models\DeploymentLog;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use App\Models\User;
use App\Notifications\UserAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;

// The Console generates its types from this document, so a field without a
// type, or with the wrong one, turns into `unknown` or a wrong type there.
// RefreshDatabase matters: Scramble reads column types from the schema.
uses(RefreshDatabase::class);

/**
 * @return array<string, mixed>
 */
function openApiDocumentForTypes(): array
{
    config()->set('scramble.enabled', true);

    /** @var array<string, mixed> */
    return test()->getJson('/docs/api.json')->assertOk()->json();
}

/**
 * Property paths whose schema has no type at all.
 *
 * @param  array<string, mixed>  $schema
 * @return list<string>
 */
function untypedOpenApiProperties(array $schema, string $path): array
{
    $untyped = [];

    foreach ($schema['properties'] ?? [] as $name => $property) {
        $propertyPath = $path.'.'.$name;
        $typed = array_intersect_key($property, array_flip(['type', '$ref', 'anyOf', 'oneOf', 'allOf', 'enum', 'const'])) !== [];

        if (! $typed) {
            $untyped[] = $propertyPath;
        }

        $untyped = [...$untyped, ...untypedOpenApiProperties($property, $propertyPath)];
    }

    if (is_array($schema['items'] ?? null)) {
        $untyped = [...$untyped, ...untypedOpenApiProperties($schema['items'], $path.'[]')];
    }

    foreach (['anyOf', 'oneOf', 'allOf'] as $keyword) {
        foreach ($schema[$keyword] ?? [] as $variant) {
            $untyped = [...$untyped, ...untypedOpenApiProperties($variant, $path)];
        }
    }

    return $untyped;
}

test('every property in the OpenAPI document declares a type', function (): void {
    $document = openApiDocumentForTypes();
    $untyped = [];

    foreach ($document['components']['schemas'] as $name => $schema) {
        $untyped = [...$untyped, ...untypedOpenApiProperties($schema, $name)];
    }

    foreach ($document['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            foreach ($operation['responses'] ?? [] as $status => $response) {
                $schema = $response['content']['application/json']['schema'] ?? null;

                if (is_array($schema)) {
                    $untyped = [...$untyped, ...untypedOpenApiProperties($schema, strtoupper($method)." {$path} {$status}")];
                }
            }
        }
    }

    expect($untyped)->toBe([]);
});

test('the OpenAPI document gives the field types the API sends', function (): void {
    $schemas = openApiDocumentForTypes()['components']['schemas'];

    expect($schemas['EnvironmentVariableResource']['properties']['id']['type'])->toBe('integer')
        ->and($schemas['PilotLimitsResource']['properties']['runtime_defaults']['properties']['memory_mb']['type'])->toBe('integer')
        ->and($schemas['PilotLimitsResource']['properties']['runtime_defaults']['properties']['cpu_millis']['type'])->toBe('integer')
        ->and($schemas['DeploymentEventResource']['properties']['occurred_at']['type'])->toBe('string')
        ->and($schemas['DeploymentLogResource']['properties']['recorded_at']['type'])->toBe('string')
        ->and($schemas['UnreadNotificationCountResource']['properties']['count']['type'])->toBe('integer')
        ->and($schemas['AdminUserResource']['properties']['avatar_url']['type'])->toBe(['string', 'null'])
        ->and($schemas['AgentHeartbeatResource']['properties']['metadata']['type'])->toBe(['object', 'null']);

    foreach (['category', 'title', 'message', 'project_id', 'deployment_id', 'invitation_id', 'workspace_id'] as $field) {
        expect($schemas['NotificationResource']['properties'][$field]['type'])->toBe(['string', 'null'], $field);
    }
});

test('the OpenAPI document types DTO fields by their property types, not by the factory arguments', function (): void {
    $schemas = openApiDocumentForTypes()['components']['schemas'];
    $skip = $schemas['SkippedPushResource']['properties'];
    $account = $schemas['AccountExportResource']['properties']['account']['properties'];

    expect($skip['commit_message']['type'])->toBe(['string', 'null'])
        ->and($skip['reason']['type'])->toBe('string')
        ->and($skip['reason']['enum'])->toBe(['no_changes_in_root_directory', 'auto_deploy_paused'])
        ->and($skip['example_paths']['items']['type'])->toBe('string');

    foreach (['notification_preferences', 'notification_email_preferences'] as $field) {
        expect($account[$field]['type'])->toBe('object', $field)
            ->and($account[$field]['additionalProperties']['type'])->toBe('boolean', $field);
    }
});

test('the OpenAPI document gives the status and body the API answers with', function (): void {
    $paths = openApiDocumentForTypes()['paths'];
    $data = fn (string $path, string $method, int $status): ?string => $paths[$path][$method]['responses'][$status]['content']['application/json']['schema']['properties']['data']['$ref'] ?? null;

    expect($data('/v1/app/feedback', 'post', 201))->toBe('#/components/schemas/FeedbackResource')
        ->and($data('/v1/auth/register', 'post', 202))->toBe('#/components/schemas/RegistrationResource')
        ->and($data('/v1/auth/forgot-password', 'post', 202))->toBe('#/components/schemas/VerificationNotificationResource')
        ->and($data('/v1/auth/email/verification-notification', 'post', 202))->toBe('#/components/schemas/VerificationNotificationResource')
        ->and($data('/v1/auth/email/change', 'post', 202))->toBe('#/components/schemas/UserResource')
        ->and($data('/v1/app/projects/{project}/inspection', 'post', 202))->toBe('#/components/schemas/ProjectResource')
        ->and($data('/v1/app/projects/{project}/deployments/{deployment}/cancel', 'post', 200))->toBe('#/components/schemas/DeploymentResource')
        ->and($data('/v1/app/projects/{project}/deployments/{deployment}/cancel', 'post', 202))->toBe('#/components/schemas/DeploymentResource')
        ->and($data('/agent/v1/agents/{agent}/drain', 'post', 202))->toBe('#/components/schemas/AgentNodeControlResource');

    foreach (['stop', 'suspend', 'unsuspend', 'reconcile'] as $control) {
        expect($data("/v1/admin/projects/{project}/{$control}", 'post', 202))->toBe('#/components/schemas/ProjectControlResource', $control);
    }

    $poll = $paths['/agent/v1/commands']['get']['responses'][200]['content']['application/json']['schema'];

    expect($poll['properties']['data']['items']['$ref'])->toBe('#/components/schemas/AgentCommandResource')
        ->and($poll['properties']['cancel_requested']['items']['type'])->toBe('string')
        ->and($poll['required'])->toBe(['data']);
});

test('the OpenAPI document gives the GitHub 503 errors of the endpoints that read GitHub', function (): void {
    $document = openApiDocumentForTypes();
    $body = $document['components']['responses']['GithubUnavailable']['content']['application/json']['schema'];

    expect($body['properties']['message']['type'])->toBe('string')
        ->and($body['properties']['code']['enum'])->toBe(['GITHUB_UNAVAILABLE', 'GITHUB_RATE_LIMITED'])
        ->and($body['properties']['retry_after']['type'])->toBe('integer')
        ->and($body['required'])->toBe(['message', 'code']);

    foreach ([
        ['/v1/app/github/repositories/validate', 'post'],
        ['/v1/app/github/repositories/branches', 'get'],
        ['/v1/app/projects/{project}/deployments', 'post'],
    ] as [$path, $method]) {
        expect($document['paths'][$path][$method]['responses'][503]['$ref'] ?? null)
            ->toBe('#/components/responses/GithubUnavailable', $path);
    }
});

test('the OpenAPI document describes idle sleep: the status, both wake endpoints, and their conflicts', function (): void {
    $document = openApiDocumentForTypes();
    $conflict = $document['components']['responses']['ProjectWakeConflict']['content']['application/json']['schema'];
    $console = $document['paths']['/v1/app/projects/{project}/wake']['post'];
    $public = $document['paths']['/v1/public/projects/{slug}/wake']['post'];

    expect($document['components']['schemas']['RuntimeStatus']['enum'])->toContain('sleeping')
        ->and($console['responses'][202]['content']['application/json']['schema']['properties']['data']['$ref'])->toBe('#/components/schemas/ProjectResource')
        ->and($console['responses'][409]['$ref'])->toBe('#/components/responses/ProjectWakeConflict')
        ->and($public['responses'])->toHaveKey(202)
        ->and($public['responses'][409]['$ref'])->toBe('#/components/responses/ProjectWakeConflict')
        ->and($public['security'])->toBe([])
        ->and($conflict['properties']['code']['enum'])->toBe(['PROJECT_WAKE_LIMIT_EXCEEDED', 'PROJECT_NOT_SLEEPING', 'PROJECT_SUSPENDED', 'STATIC_FILES_NEVER_SLEEP'])
        ->and($conflict['required'])->toBe(['message', 'code'])
        ->and($document['components']['schemas']['LimitProfileResource']['properties']['idle_sleep_minutes']['type'])->toBe(['integer', 'null'])
        ->and($document['components']['schemas']['PilotLimitsResource']['properties']['project_idle_sleep_minutes']['type'])->toBe('integer');
});

test('the OpenAPI document describes replicas on projects, limits, and the wake conflict', function (): void {
    $document = openApiDocumentForTypes();
    $schemas = $document['components']['schemas'];
    $project = $schemas['ProjectResource']['properties'];
    $update = $document['paths']['/v1/app/projects/{project}']['put']['requestBody']['content']['application/json']['schema'];
    $updateProperties = isset($update['$ref'])
        ? $schemas[str_replace('#/components/schemas/', '', $update['$ref'])]['properties']
        : $update['properties'];
    $conflict = $document['components']['responses']['ProjectWakeConflict']['content']['application/json']['schema'];

    expect($project['replicas']['type'])->toBe('integer')
        ->and($project['max_replicas']['type'])->toBe('integer')
        ->and($project['serving_replicas']['type'])->toBe(['integer', 'null'])
        ->and($project['replicas_ready']['type'])->toBe(['integer', 'null'])
        ->and($updateProperties['replicas']['type'])->toBe('integer')
        ->and($schemas['LimitProfileResource']['properties']['max_replicas']['type'])->toBe(['integer', 'null'])
        ->and($schemas['PilotLimitsResource']['properties']['quotas']['properties']['max_replicas']['type'])->toBe('integer')
        ->and($conflict['properties']['requested']['type'])->toBe('integer');
});

test('the OpenAPI document types the bucket default quota and the buckets on the project list', function (): void {
    $schemas = openApiDocumentForTypes()['components']['schemas'];
    $defaultQuota = $schemas['PilotLimitsResource']['properties']['buckets']['properties']['default_quota_mb'];
    $listed = $schemas['GetCollectionProjectResource'];
    $bucket = $listed['properties']['buckets']['items'];

    expect($defaultQuota['type'])->toBe('integer')
        ->and($defaultQuota)->not->toHaveKey('const')
        ->and($defaultQuota['description'])->toContain('in MB')
        ->and($listed['required'])->toContain('buckets')
        ->and($listed['properties']['buckets']['type'])->toBe('array')
        ->and($bucket['properties']['id']['type'])->toBe('string')
        ->and($bucket['properties']['name']['type'])->toBe('string')
        ->and($bucket['properties']['status']['$ref'])->toBe('#/components/schemas/BucketStatus')
        ->and($bucket['required'])->toBe(['id', 'name', 'status']);
});

test('the OpenAPI document types waiting_for_node of a custom domain as a boolean', function (): void {
    $domain = openApiDocumentForTypes()['components']['schemas']['ProjectDomainResource'];

    expect($domain['properties']['waiting_for_node']['type'])->toBe('boolean');
});

test('responses send the types the OpenAPI document gives', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->for($user)->create();
    $variable = EnvironmentVariable::factory()->create(['project_id' => $project->id, 'is_secret' => false]);
    $deployment = Deployment::factory()->for($project)->for($user, 'requester')->create();
    DeploymentEvent::factory()->create(['deployment_id' => $deployment->id]);
    DeploymentLog::factory()->create(['deployment_id' => $deployment->id]);
    $user->notify(new UserAlertNotification(NotificationCategory::DeploymentSuccess, 'Deploy berhasil', 'Toko Kue sudah jalan.', $project->id, $deployment->id));

    $this->actingAs($user, 'web');

    $id = $this->getJson("/api/v1/app/projects/{$project->id}/environment-variables")->assertOk()->json('data.0.id');
    expect($id)->toBe($variable->id)->toBeInt();

    $defaults = $this->getJson('/api/v1/app/pilot-limits')->assertOk()->json('data.runtime_defaults');
    expect($defaults['memory_mb'])->toBeInt()
        ->and($defaults['cpu_millis'])->toBeInt();

    $event = $this->getJson("/api/v1/app/projects/{$project->id}/deployments/{$deployment->id}/events")->assertOk()->json('data.0');
    expect($event['occurred_at'])->toBeString();

    $log = $this->getJson("/api/v1/app/projects/{$project->id}/deployments/{$deployment->id}/logs")->assertOk()->json('data.0');
    expect($log['recorded_at'])->toBeString();

    $notification = $this->getJson('/api/v1/app/notifications')->assertOk()->json('data.0');
    expect($notification)->toMatchArray([
        'category' => 'deployment_success',
        'title' => 'Deploy berhasil',
        'message' => 'Toko Kue sudah jalan.',
        'project_id' => $project->id,
        'deployment_id' => $deployment->id,
        'invitation_id' => null,
        'workspace_id' => null,
    ]);

    expect($this->getJson('/api/v1/app/notifications/unread-count')->assertOk()->json('data.count'))->toBe(1);
});

test('a deployment answered right after it is created sends finalization_deferred as false', function (): void {
    $deployment = Deployment::factory()->create();

    expect($deployment->wasRecentlyCreated)->toBeTrue()
        ->and((new DeploymentResource($deployment))->resolve()['finalization_deferred'])->toBeFalse();
});

test('empty audit metadata is sent as a JSON object', function (): void {
    AuditEvent::factory()->create(['metadata' => []]);

    $body = $this->actingAs(adminApiAdmin(), 'web')->getJson('/api/v1/admin/audit-events')->assertOk()->getContent();

    expect($body)->toContain('"metadata":{}');
});

test('the OpenAPI document describes regions, node placement, and the Edge route table', function (): void {
    $document = openApiDocumentForTypes();
    $schemas = $document['components']['schemas'];
    $update = $document['paths']['/v1/app/projects/{project}']['put']['requestBody']['content']['application/json']['schema'];
    $updateProperties = isset($update['$ref'])
        ? $schemas[str_replace('#/components/schemas/', '', $update['$ref'])]['properties']
        : $update['properties'];
    $node = $schemas['AdminAgentResource']['properties'];
    $routes = $document['paths']['/edge/v1/routes']['get']['responses']['200']['content']['application/json']['schema'];
    $routeTable = isset($routes['$ref']) ? $schemas[str_replace('#/components/schemas/', '', $routes['$ref'])] : $routes;

    expect($schemas['ProjectResource']['properties']['region']['type'])->toBe(['string', 'null'])
        ->and($updateProperties['region']['type'])->toBe(['string', 'null'])
        ->and($schemas['LimitProfileResource']['properties']['default_region']['type'])->toBe(['string', 'null'])
        ->and($schemas['RegionResource']['properties']['slug']['type'])->toBe('string')
        ->and($node['region']['type'])->toBe(['string', 'null'])
        ->and($node['edge_address']['type'])->toBe(['string', 'null'])
        ->and($schemas['AgentNodeCapacityResource']['properties']['free_workload_slots']['type'])->toBe(['integer', 'null'])
        ->and($schemas['AgentNodeCapacityResource']['properties']['cpu_total']['type'])->toBe(['integer', 'null'])
        ->and($schemas['AgentNodeCapacityResource']['properties']['cpu_load_1m']['type'])->toBe(['number', 'null'])
        ->and($schemas['AgentNodeCapacityResource']['properties']['disk_minimum_free_bytes']['type'])->toBe(['integer', 'null'])
        ->and($schemas['AgentNodeCapacityResource']['properties']['reported_at']['type'])->toBe(['string', 'null'])
        ->and(untypedOpenApiProperties($schemas['AgentNodeCapacityResource'], 'AgentNodeCapacityResource'))->toBe([])
        ->and($routeTable['properties']['expected_minimum_routes']['type'])->toBe('integer')
        ->and($routeTable['properties']['routes']['items']['properties']['upstreams']['items']['type'])->toBe('string')
        ->and($routeTable['properties']['skipped_routes']['items']['properties']['reason']['type'])->toBe('string')
        ->and(untypedOpenApiProperties($routeTable, 'EdgeRouteTable'))->toBe([]);
});

test('the OpenAPI document gives BUCKET_KEY_ROTATING on deploys and bucket credentials', function (): void {
    $document = openApiDocumentForTypes();
    $conflictOf = static function (string $suffix, string $method) use ($document): string {
        foreach ($document['paths'] as $path => $operations) {
            if (! str_ends_with((string) $path, $suffix) || ! isset($operations[$method]['responses'][409])) {
                continue;
            }

            $response = $operations[$method]['responses'][409];
            $ref = $response['$ref'] ?? null;

            return json_encode(is_string($ref) ? $document['components']['responses'][basename($ref)] : $response, JSON_THROW_ON_ERROR);
        }

        return '';
    };

    expect($conflictOf('projects/{project}/deployments', 'post'))->toContain('BUCKET_KEY_ROTATING')
        ->and($conflictOf('buckets/{bucket}/credentials', 'get'))->toContain('BUCKET_KEY_ROTATING');
});

test('the OpenAPI document describes static sites served without a container', function (): void {
    $document = openApiDocumentForTypes();
    $restart = json_encode($document['paths']['/v1/app/projects/{project}/restart']['post']['responses'][409], JSON_THROW_ON_ERROR);
    $reconcile = $document['paths']['/v1/admin/projects/{project}/reconcile']['post']['responses'][409]['$ref'];
    $noContainer = $document['components']['responses']['StaticFilesNoContainerException']['content']['application/json']['schema'];

    expect($document['components']['schemas']['ProjectResource']['properties']['serving_mode']['enum'])->toBe(['container', 'files', null])
        ->and($restart)->toContain('STATIC_FILES_NO_CONTAINER')
        ->and($reconcile)->toBe('#/components/responses/StaticFilesNoContainerException')
        ->and($noContainer['properties']['code']['enum'])->toBe(['STATIC_FILES_NO_CONTAINER'])
        ->and(json_encode($document, JSON_THROW_ON_ERROR))->toContain('"static_files"');
});

test('usage and quota answers have their counts typed as numbers', function (): void {
    $schemas = openApiDocumentForTypes()['components']['schemas'];

    expect($schemas['WorkspaceUsageResource']['properties']['projects_count']['type'])->toBe('integer')
        ->and($schemas['WorkspaceUsageResource']['properties']['days']['items']['properties']['compute']['type'])->toBe(['object', 'null'])
        ->and($schemas['WorkspaceQuotasResource']['properties']['warning_percent']['type'])->toBe('integer')
        ->and($schemas['WorkspaceQuotasResource']['properties']['quotas']['items']['properties']['used']['type'])->toBe(['integer', 'null']);

    foreach (['WorkspaceUsageResource', 'ProjectUsageResource', 'WorkspaceQuotasResource'] as $schema) {
        expect(untypedOpenApiProperties($schemas[$schema], $schema))->toBe([]);
    }
});

test('the campus offer for the account email is typed, always present, and nullable', function (): void {
    $schema = openApiDocumentForTypes()['components']['schemas']['InstitutionVerificationStatusResource'];
    $offer = $schema['properties']['account_email_offer'];

    expect($schema['required'])->toContain('account_email_offer')
        ->and($offer['type'])->toBe(['object', 'null'])
        ->and($offer['properties']['max_databases']['type'])->toBe('integer')
        ->and($offer['properties']['max_database_storage_mb']['type'])->toBe('integer')
        ->and($offer['required'])->toBe(['max_databases', 'max_database_storage_mb']);
});

test('the buttons after an email link are public, take only the signed query, and declare their answers', function (): void {
    $document = openApiDocumentForTypes();

    foreach (['verify' => ['user', 'hash', 'campus', 'expires', 'signature'], 'change' => ['user', 'hash', 'expires', 'signature']] as $button => $parameters) {
        $operation = $document['paths']["/v1/public/email/{$button}"]['post'];

        expect(array_column($operation['parameters'], 'name'))->toEqualCanonicalizing($parameters)
            ->and($operation)->not->toHaveKey('requestBody')
            ->and(json_encode($operation['responses']))->toContain('EMAIL_LINK_INVALID');
    }

    expect($document['components']['schemas']['ConfirmedEmailVerificationResource'])
        ->required->toBe(['email_verified', 'campus_verification'])
        ->properties->campus_verification->toMatchArray(['type' => ['string', 'null'], 'enum' => ['verified', 'refused', null]]);
});
