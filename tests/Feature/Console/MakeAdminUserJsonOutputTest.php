<?php

declare(strict_types=1);

use App\Enums\AdminUserCommandError;
use App\Enums\UserRole;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/*
 * Contract test for `user:admin --json` (docs/DEVELOPMENT.md#output-json).
 * The self-host installer parses this line, so its shape may only grow.
 */

uses(RefreshDatabase::class);

const ADMIN_JSON_SUCCESS_KEYS = ['email', 'username', 'role', 'created', 'changed', 'password'];

/**
 * Runs the command and returns its exit code and the one JSON line it printed.
 *
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: array<string, mixed>}
 */
function runAdminJson(string $email, array $options = []): array
{
    $exitCode = Artisan::call('user:admin', ['email' => $email, '--json' => true, ...$options]);
    $stdout = Artisan::output();

    expect(substr_count($stdout, "\n"))->toBe(1, "stdout must be exactly one line, got: {$stdout}")
        ->and(str_ends_with($stdout, "\n"))->toBeTrue();

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(trim($stdout), true, flags: JSON_THROW_ON_ERROR);

    return [$exitCode, $decoded];
}

/** @param array<string, mixed> $line */
function expectSuccessShape(array $line): void
{
    expect(array_keys($line))->toBe(ADMIN_JSON_SUCCESS_KEYS)
        ->and($line['email'])->toBeString()
        ->and($line['username'])->toBeString()
        ->and($line['role'])->toBeIn(['admin', 'user'])
        ->and($line['created'])->toBeBool()
        ->and($line['changed'])->toBeBool()
        ->and($line['password'] === null || is_string($line['password']))->toBeTrue();
}

/** @param array<string, mixed> $line */
function expectErrorLine(array $line, AdminUserCommandError $code): void
{
    expect(array_keys($line))->toBe(['error'])
        ->and(array_keys($line['error']))->toBe(['code', 'message'])
        ->and($line['error']['code'])->toBe($code->value)
        ->and($line['error']['message'])->toBeString()->not->toBeEmpty();
}

it('creates an admin with a generated password and prints it once in the JSON line', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    [$exitCode, $line] = runAdminJson('  Ops@Example.test ', ['--create' => true, '--generate-password' => true, '--reason' => 'Bootstrap server']);

    expect($exitCode)->toBe(0);
    expectSuccessShape($line);

    $user = User::query()->sole();

    expect($line)->toMatchArray([
        'email' => 'ops@example.test',
        'username' => $user->username,
        'role' => 'admin',
        'created' => true,
        'changed' => true,
    ])
        ->and($line['password'])->toBeString()->toHaveLength(24)
        ->and(Hash::check($line['password'], (string) $user->password))->toBeTrue();

    $event = AuditEvent::query()->sole();

    expect($event->action)->toBe('user.admin_created')
        ->and($event->metadata['reason'])->toBe('Bootstrap server')
        ->and(json_encode($event->getAttributes()))->not->toContain($line['password'])
        ->and(implode("\n", $logged))->not->toContain($line['password']);
});

it('prints a null password when the account already exists, and changes nothing for an admin', function (): void {
    $user = User::factory()->create(['email' => 'admin@example.test', 'role' => UserRole::Admin]);
    $passwordHash = $user->password;

    [$exitCode, $line] = runAdminJson('admin@example.test', ['--create' => true, '--generate-password' => true]);

    expect($exitCode)->toBe(0);
    expectSuccessShape($line);
    expect($line)->toBe([
        'email' => 'admin@example.test',
        'username' => $user->username,
        'role' => 'admin',
        'created' => false,
        'changed' => false,
        'password' => null,
    ])
        ->and($user->refresh()->password)->toBe($passwordHash)
        ->and(AuditEvent::query()->count())->toBe(0);
});

it('promotes an existing user without prompting for a reason', function (): void {
    $user = User::factory()->create(['email' => 'dosen@example.test', 'role' => UserRole::User]);

    [$exitCode, $line] = runAdminJson('dosen@example.test');

    expect($exitCode)->toBe(0);
    expectSuccessShape($line);
    expect($line)->toMatchArray(['role' => 'admin', 'created' => false, 'changed' => true, 'password' => null])
        ->and($user->refresh()->role)->toBe(UserRole::Admin)
        ->and(AuditEvent::query()->sole()->metadata['reason_provided'])->toBeFalse();
});

it('demotes an admin and reports the new role', function (): void {
    User::factory()->create(['role' => UserRole::Admin]);
    User::factory()->create(['email' => 'lama@example.test', 'role' => UserRole::Admin]);

    [$exitCode, $line] = runAdminJson('lama@example.test', ['--demote' => true, '--reason' => 'Selesai']);

    expect($exitCode)->toBe(0);
    expectSuccessShape($line);
    expect($line)->toMatchArray(['role' => 'user', 'created' => false, 'changed' => true, 'password' => null]);
});

it('prints one error line with a stable code and exit code 1 when nothing changes', function (string $email, array $options, AdminUserCommandError $code): void {
    User::factory()->create(['email' => 'admin@example.test', 'role' => UserRole::Admin]);

    [$exitCode, $line] = runAdminJson($email, $options);

    expect($exitCode)->toBe(1);
    expectErrorLine($line, $code);
    expect(User::query()->count())->toBe(1)
        ->and(AuditEvent::query()->count())->toBe(0);
})->with([
    'invalid email' => ['not-an-email', ['--create' => true, '--generate-password' => true], AdminUserCommandError::InvalidEmail],
    'demote with create' => ['admin@example.test', ['--demote' => true, '--create' => true], AdminUserCommandError::InvalidOptions],
    'unknown email' => ['nobody@example.test', [], AdminUserCommandError::UserNotFound],
    'no password source' => ['new@example.test', ['--create' => true], AdminUserCommandError::PasswordRequired],
    'reason too long' => ['new@example.test', ['--create' => true, '--generate-password' => true, '--reason' => str_repeat('a', 501)], AdminUserCommandError::ReasonInvalid],
    'last admin' => ['admin@example.test', ['--demote' => true], AdminUserCommandError::LastAdmin],
]);

it('never reads markup in the JSON line', function (): void {
    [, $line] = runAdminJson('<info>x</info>@example.test');

    expect($line['error']['message'])->toContain('<info>x</info>@example.test');
});

it('keeps the documented examples in the same shape as the real output', function (): void {
    $docs = (string) file_get_contents(base_path('docs/DEVELOPMENT.md'));
    $section = Str::of($docs)->after('### Output JSON')->before("\n## ")->toString();

    preg_match_all('/```json\n(.+?)\n```/s', $section, $matches);
    $examples = array_map(
        fn (string $block): array => json_decode($block, true, flags: JSON_THROW_ON_ERROR),
        $matches[1],
    );

    expect($examples)->not->toBeEmpty();

    $codes = array_column(AdminUserCommandError::cases(), 'value');

    foreach ($examples as $example) {
        if (isset($example['error'])) {
            expect(array_keys($example['error']))->toBe(['code', 'message'])
                ->and($codes)->toContain($example['error']['code']);
        } else {
            expectSuccessShape($example);
        }
    }

    foreach ($codes as $code) {
        expect($section)->toContain("`{$code}`");
    }
});
