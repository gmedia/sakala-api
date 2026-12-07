<?php

declare(strict_types=1);

use App\Enums\RepositoryUrlError;
use App\Exceptions\GitHub\InvalidRepositoryUrlException;
use App\Support\GitHub\RepositoryParser;

/*
 * The forms the API accepts are the Console's: both run this fixture
 * (src/lib/features/projects/validation/github-repository-urls.fixture.json there).
 */

/** @return array{accepted: list<array{input: string, url: string, full_name: string, branch: string|null}>, rejected: list<array{input: string, reason: string}>} */
function repositoryUrlFixture(): array
{
    return json_decode((string) file_get_contents(base_path('tests/Fixtures/contracts/github-repository-urls.json')), true, flags: JSON_THROW_ON_ERROR);
}

it('accepts every form in the shared fixture and stores the canonical address', function (): void {
    $parser = new RepositoryParser;

    foreach (repositoryUrlFixture()['accepted'] as $case) {
        $parsed = $parser->parse($case['input']);

        expect([
            'url' => $parsed->repository_url,
            'full_name' => $parsed->repository_full_name,
            'branch' => $parsed->branch,
            'provider' => $parsed->repository_provider,
        ])->toBe([
            'url' => $case['url'],
            'full_name' => $case['full_name'],
            'branch' => $case['branch'],
            'provider' => 'github',
        ], "input: {$case['input']}");
    }
});

it('refuses every rejected input in the shared fixture with its reason', function (): void {
    $parser = new RepositoryParser;

    foreach (repositoryUrlFixture()['rejected'] as $case) {
        try {
            $parser->parse($case['input']);
            $reason = null;
        } catch (InvalidRepositoryUrlException $exception) {
            $reason = $exception->reason->value;
            expect($exception->getMessage())->toBe($exception->reason->message());
        }

        expect($reason)->toBe($case['reason'], "input: {$case['input']}");
    }
});

it('covers every reason in the fixture', function (): void {
    $reasons = array_unique(array_column(repositoryUrlFixture()['rejected'], 'reason'));

    expect(array_values(array_diff(array_column(RepositoryUrlError::cases(), 'value'), $reasons)))->toBe([]);
});

it('shows the example address in every message but the GitHub-only one', function (): void {
    foreach (RepositoryUrlError::cases() as $reason) {
        if ($reason !== RepositoryUrlError::NotGithub) {
            expect($reason->message())->toContain(RepositoryParser::EXAMPLE);
        }
    }
});

it('is still an InvalidArgumentException for older callers', function (): void {
    expect(fn () => (new RepositoryParser)->parse('https://gitlab.com/owner/repo'))
        ->toThrow(InvalidArgumentException::class, 'Saat ini Sakala hanya mendukung repository dari GitHub.');
});
