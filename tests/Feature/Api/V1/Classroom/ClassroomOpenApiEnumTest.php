<?php

declare(strict_types=1);

use App\Enums\AssignmentCheckOutcome;
use App\Enums\AssignmentCheckResult;
use App\Enums\AssignmentCheckSkipReason;
use App\Enums\AssignmentCheckTrigger;
use App\Enums\AssignmentParticipantStatus;
use App\Enums\ClassroomRosterIssue;
use App\Enums\ClassroomRosterRowStatus;
use App\Enums\LearnSurveyQuestionTrend;
use App\Enums\LearnSurveyReuse;
use Illuminate\Foundation\Testing\RefreshDatabase;

// The Console generates its types from the OpenAPI document. An enum written
// out by hand in a Resource annotation drifted once (`name_invalid` was
// missing from the roster issues), so the roster names the PHP enums and
// these tests hold the document to them.

uses(RefreshDatabase::class);

/** @return array<string, mixed> */
function classroomOpenApiDocument(): array
{
    config()->set('scramble.enabled', true);

    /** @var array<string, mixed> */
    return test()->getJson('/docs/api.json')->assertOk()->json();
}

test('regression: the roster preview issues and statuses are the PHP enums, name_invalid included', function (): void {
    $schemas = classroomOpenApiDocument()['components']['schemas'];
    $row = $schemas['ClassroomRosterPreviewResource']['properties']['rows']['items']['properties'];

    expect($row['issues']['items']['$ref'])->toBe('#/components/schemas/ClassroomRosterIssue')
        ->and($row['status']['$ref'])->toBe('#/components/schemas/ClassroomRosterRowStatus')
        ->and($schemas['ClassroomRosterIssue']['enum'])->toBe(array_column(ClassroomRosterIssue::cases(), 'value'))
        ->and($schemas['ClassroomRosterIssue']['enum'])->toContain('name_invalid')
        ->and($schemas['ClassroomRosterRowStatus']['enum'])->toBe(array_column(ClassroomRosterRowStatus::cases(), 'value'));
});

test('every enum schema in the document lists exactly the cases of its PHP enum', function (): void {
    $checked = 0;

    foreach (classroomOpenApiDocument()['components']['schemas'] as $name => $schema) {
        $class = 'App\\Enums\\'.$name;

        if (! isset($schema['enum']) || ! enum_exists($class)) {
            continue;
        }

        expect($schema['enum'])->toBe(array_column($class::cases(), 'value'), $name);
        $checked++;
    }

    expect($checked)->toBeGreaterThanOrEqual(2);
});

test('assignment statuses, check results, and skip reasons are the PHP enums in the document', function (): void {
    $schemas = classroomOpenApiDocument()['components']['schemas'];
    $progress = $schemas['AssignmentProgressResource']['properties'];
    $check = $schemas['AssignmentCheckResource']['properties'];
    $request = $schemas['AssignmentCheckRequestResource']['properties'];

    expect($progress['status']['$ref'])->toBe('#/components/schemas/AssignmentParticipantStatus')
        ->and($progress['failure_category']['anyOf'][0]['$ref'])->toBe('#/components/schemas/DeploymentFailureCategory')
        ->and($check['result']['$ref'])->toBe('#/components/schemas/AssignmentCheckResult')
        ->and($check['trigger']['$ref'])->toBe('#/components/schemas/AssignmentCheckTrigger')
        ->and($request['outcome']['$ref'])->toBe('#/components/schemas/AssignmentCheckOutcome')
        ->and($request['reason']['anyOf'][0]['$ref'])->toBe('#/components/schemas/AssignmentCheckSkipReason')
        ->and($schemas['AssignmentSummaryResource']['properties']['failure_categories']['items']['properties']['category']['$ref'])
        ->toBe('#/components/schemas/DeploymentFailureCategory');

    foreach ([AssignmentParticipantStatus::class, AssignmentCheckResult::class, AssignmentCheckTrigger::class, AssignmentCheckOutcome::class, AssignmentCheckSkipReason::class] as $enum) {
        expect($schemas[class_basename($enum)]['enum'])->toBe(array_column($enum::cases(), 'value'));
    }

    // The summary counts name every status, so a new status cannot be left out of `counts`.
    expect($schemas['AssignmentSummaryResource']['properties']['counts']['required'])
        ->toBe(array_column(AssignmentParticipantStatus::cases(), 'value'));
});

test('the survey answers are the PHP enums, and snapshot counts list every derived status (slice A6)', function (): void {
    $schemas = classroomOpenApiDocument()['components']['schemas'];
    $survey = $schemas['ClassroomSurveyResource']['properties'];
    $statuses = array_column(AssignmentParticipantStatus::cases(), 'value');

    expect($survey['reuse']['anyOf'][0]['$ref'])->toBe('#/components/schemas/LearnSurveyReuse')
        ->and($survey['technical_questions']['anyOf'][0]['$ref'])->toBe('#/components/schemas/LearnSurveyQuestionTrend')
        ->and($schemas['LearnSurveyReuse']['enum'])->toBe(array_column(LearnSurveyReuse::cases(), 'value'))
        ->and($schemas['LearnSurveyQuestionTrend']['enum'])->toBe(array_column(LearnSurveyQuestionTrend::cases(), 'value'))
        ->and($schemas['FeedbackCategory']['enum'])->toContain('learn_pilot')
        ->and(array_keys($schemas['AssignmentSnapshotResource']['properties']['counts']['properties']))->toEqualCanonicalizing($statuses)
        ->and(array_keys($schemas['AdminAssignmentSnapshotTotalsResource']['properties']['counts']['properties']))->toEqualCanonicalizing($statuses);
});
