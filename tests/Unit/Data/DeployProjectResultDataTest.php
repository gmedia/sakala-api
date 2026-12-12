<?php

declare(strict_types=1);

use App\Data\Agent\DeployProjectResultData;
use App\Enums\ServingMode;

test('serving is read from the result, or from the committed result a deferred finalization keeps', function (?array $result, ?ServingMode $expected): void {
    expect(DeployProjectResultData::fromArray($result)->serving)->toBe($expected);
})->with([
    'files' => [['serving' => 'files'], ServingMode::Files],
    'container' => [['serving' => 'container'], ServingMode::Container],
    'committed result' => [['finalization_deferred' => true, 'committed_result' => ['serving' => 'files']], ServingMode::Files],
    // Without `static_files: true` the agent sends no field: today's result.
    'absent' => [['applied_resources' => null], null],
    'noop runtime' => [null, null],
    'unknown value' => [['serving' => 'edge'], null],
    'not a string' => [['serving' => true], null],
]);
