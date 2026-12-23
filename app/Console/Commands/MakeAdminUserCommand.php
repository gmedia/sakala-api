<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Admin\ChangeUserRoleAction;
use App\Actions\Admin\CreateAdminUserAction;
use App\Console\Commands\Concerns\AsksForAuditReason;
use App\Enums\AdminUserCommandError;
use App\Enums\UserRole;
use App\Exceptions\Admin\LastAdminException;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The documented way to get the first admin, to promote later ones, and to
 * demote one, without tinker. It never creates an account unless asked to
 * with --create, and never changes the password or sign-in methods of an
 * existing account. Every change writes an audit event with the operator's
 * reason, like the admin API does.
 *
 * With --json it prints exactly one JSON line on stdout and never prompts:
 * the result, or `error` when nothing changed. That line is a stable contract
 * for scripts (the self-host installer reads it); see
 * docs/DEVELOPMENT.md#output-json before changing it.
 */
final class MakeAdminUserCommand extends Command
{
    use AsksForAuditReason;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'user:admin
        {email : Email of the account to promote or demote, or to create with --create}
        {--create : Create the account when no user has this email}
        {--demote : Take the admin role away from the account instead of granting it}
        {--reason= : Why, stored in the audit event (asked for in a terminal when missing)}
        {--name= : Display name for a new account (defaults to the part of the email before @)}
        {--generate-password : For a new account, generate a random password and print it once instead of prompting}
        {--json : Print one JSON line for scripts instead of text, and never prompt (docs/DEVELOPMENT.md#output-json)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Promote an existing user to admin, create a new admin account, or demote an admin';

    public function handle(ChangeUserRoleAction $changeUserRole, CreateAdminUserAction $createAdminUser): int
    {
        if ($this->json()) {
            // A script reads stdout: a prompt would hang it or mix into the JSON line.
            $this->input->setInteractive(false);
        }

        /** @var string $rawEmail */
        $rawEmail = $this->argument('email');
        $email = Str::lower(trim($rawEmail));

        if (Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:255']])->fails()) {
            return $this->refuse(AdminUserCommandError::InvalidEmail, "{$rawEmail} is not a valid email address.");
        }

        if ($this->option('demote') && ($this->option('create') || $this->option('generate-password') || $this->option('name') !== null)) {
            return $this->refuse(AdminUserCommandError::InvalidOptions, '--demote only takes an email and --reason. Nothing changed.');
        }

        $user = User::query()->where('email', $email)->first();

        if ($user instanceof User) {
            return $this->option('demote')
                ? $this->demote($changeUserRole, $user)
                : $this->promote($changeUserRole, $user);
        }

        if (! $this->option('create') || $this->option('demote')) {
            $hint = $this->option('demote') ? '' : ' Check the address, or pass --create to create a new admin account.';

            return $this->refuse(AdminUserCommandError::UserNotFound, "No user has the email {$email}.{$hint}");
        }

        return $this->create($createAdminUser, $email);
    }

    private function promote(ChangeUserRoleAction $changeUserRole, User $user): int
    {
        if ($this->option('generate-password') && ! $this->json()) {
            $this->components->warn('--generate-password only applies to new accounts; the existing password is unchanged.');
        }

        if ($user->role === UserRole::Admin) {
            if ($this->json()) {
                return $this->succeed($user, created: false, changed: false);
            }

            $this->components->info("{$user->email} is already an admin. Nothing changed.");

            return self::SUCCESS;
        }

        $reason = $this->reason();

        if ($reason === null) {
            return self::FAILURE;
        }

        $changeUserRole->handleFromConsole($user, UserRole::Admin, $reason);

        if ($this->json()) {
            return $this->succeed($user->refresh(), created: false, changed: true);
        }

        $this->components->info("Promoted {$user->email} (username {$user->username}) to admin.");
        $this->line('  Their password and sign-in methods are unchanged. Admin endpoints accept their session from the next request.');
        $this->explainRequiredTwoFactor($user->refresh());
        $this->line('  Recorded in the audit log as user.role_changed.');

        return self::SUCCESS;
    }

    private function demote(ChangeUserRoleAction $changeUserRole, User $user): int
    {
        if ($user->role !== UserRole::Admin) {
            if ($this->json()) {
                return $this->succeed($user, created: false, changed: false);
            }

            $this->components->info("{$user->email} is not an admin. Nothing changed.");

            return self::SUCCESS;
        }

        $reason = $this->reason();

        if ($reason === null) {
            return self::FAILURE;
        }

        try {
            $changeUserRole->handleFromConsole($user, UserRole::User, $reason);
        } catch (LastAdminException) {
            return $this->refuse(AdminUserCommandError::LastAdmin, "{$user->email} is the last admin. Promote another account first, then demote this one. Nothing changed.");
        }

        if ($this->json()) {
            return $this->succeed($user->refresh(), created: false, changed: true);
        }

        $this->components->info("Demoted {$user->email} (username {$user->username}) to user.");
        $this->line('  Admin endpoints refuse their session from the next request.');
        $this->line('  Recorded in the audit log as user.role_changed.');

        return self::SUCCESS;
    }

    private function create(CreateAdminUserAction $createAdminUser, string $email): int
    {
        /** @var string|null $nameOption */
        $nameOption = $this->option('name');
        $name = Str::squish($nameOption ?? '');
        $name = $name !== '' ? $name : Str::before($email, '@');

        $generated = (bool) $this->option('generate-password');
        $password = $generated ? Str::password(24) : $this->askPassword();

        if ($password === null) {
            return self::FAILURE;
        }

        $reason = $this->reason();

        if ($reason === null) {
            return self::FAILURE;
        }

        $user = $createAdminUser->handle($email, $name, $password, $reason);

        if ($this->json()) {
            return $this->succeed($user, created: true, changed: true, password: $generated ? $password : null);
        }

        $this->components->info("Created admin account {$user->email} (username {$user->username}).");

        if ($generated) {
            $this->line('  Password, shown only this once: '.$password);
            $this->line('  Store it in a password manager now, or change it after the first sign-in.');
        }

        $this->line('  The email is marked verified. Terms acceptance and onboarding are asked on the first sign-in.');
        $this->explainRequiredTwoFactor($user);
        $this->line('  Recorded in the audit log as user.admin_created.');

        return self::SUCCESS;
    }

    private function explainRequiredTwoFactor(User $user): void
    {
        if ($user->hasAdminRoleWithoutRequiredTwoFactor()) {
            $this->line('  Admin endpoints refuse them until they turn on two-factor authentication in the account settings.');
        }
    }

    private function askPassword(): ?string
    {
        if (! $this->input->isInteractive()) {
            $this->refuse(AdminUserCommandError::PasswordRequired, $this->json()
                ? 'A new account needs --generate-password with --json, which never prompts. Nothing was created.'
                : 'A new account needs a password. Run the command in a terminal to be prompted, or pass --generate-password.');

            return null;
        }

        $password = (string) $this->secret('Password for the new admin account');
        $confirmation = (string) $this->secret('Repeat the password');

        if ($password !== $confirmation) {
            $this->components->error('The passwords do not match. Nothing was created.');

            return null;
        }

        $validator = Validator::make(['password' => $password], ['password' => ['required', 'string', Password::defaults()]]);

        if ($validator->fails()) {
            $this->components->error($validator->errors()->first('password').' Nothing was created.');

            return null;
        }

        return $password;
    }

    private function json(): bool
    {
        return (bool) $this->option('json');
    }

    /** The account after the command, as the one `--json` line. The password appears only here, never in a log or the audit event. */
    private function succeed(User $user, bool $created, bool $changed, #[\SensitiveParameter] ?string $password = null): int
    {
        $this->writeJson([
            'email' => $user->email,
            'username' => $user->username,
            'role' => $user->role->value,
            'created' => $created,
            'changed' => $changed,
            'password' => $password,
        ]);

        return self::SUCCESS;
    }

    /** Nothing changed: the error line with --json, the usual message otherwise. */
    private function refuse(AdminUserCommandError $code, string $message): int
    {
        if ($this->json()) {
            $this->writeJson(['error' => ['code' => $code->value, 'message' => $message]]);
        } else {
            $this->components->error($message);
        }

        return self::FAILURE;
    }

    protected function refuseReason(string $message): void
    {
        $this->refuse(AdminUserCommandError::ReasonInvalid, $message);
    }

    /** @param array<string, mixed> $payload */
    private function writeJson(array $payload): void
    {
        // Raw: an address or message must never be read as console markup.
        $this->output->writeln(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            OutputInterface::OUTPUT_RAW,
        );
    }
}
