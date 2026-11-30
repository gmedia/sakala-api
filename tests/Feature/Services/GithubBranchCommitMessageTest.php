<?php

declare(strict_types=1);

use App\Models\Project;
use App\Services\GitHub\GithubBranchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/*
 * Characterization: the branch head's message is the commit subject read by
 * CommitMessage::subject(), like a pushed commit, instead of a split on "\n".
 */

test('the branch head message is the commit subject', function (string $raw, string $subject): void {
    Http::fake([
        'api.github.com/repos/*/commits*' => Http::response([
            ['sha' => '0123456789abcdef0123456789abcdef01234567', 'commit' => ['message' => $raw]],
        ], 200),
    ]);

    $project = Project::factory()->create([
        'repository_full_name' => 'owner/repo',
        'repository_url' => 'https://github.com/owner/repo',
        'github_installation_id' => null,
    ]);

    expect(app(GithubBranchService::class)->getBranchCommit($project, 'main'))
        ->toBe(['sha' => '0123456789abcdef0123456789abcdef01234567', 'message' => $subject]);
})->with([
    'one line' => ['feat: login', 'feat: login'],
    'subject and body' => ["feat: login\n\nLonger body", 'feat: login'],
    'surrounding spaces' => ["  feat: login  \nbody", 'feat: login'],
    'Windows line ends' => ["feat: login\r\n\r\nbody", 'feat: login'],
    'a tab inside' => ["feat:\tlogin", 'feat: login'],
    'empty' => ['', ''],
]);
