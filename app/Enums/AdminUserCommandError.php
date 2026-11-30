<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why `artisan user:admin` changed nothing, as `error.code` of its `--json`
 * output. A stable contract for scripts such as the self-host installer
 * (docs/DEVELOPMENT.md#output-json): add values, never rename them.
 */
enum AdminUserCommandError: string
{
    /** The email argument is not a valid address. */
    case InvalidEmail = 'invalid_email';

    /** `--demote` was combined with `--create`, `--name`, or `--generate-password`. */
    case InvalidOptions = 'invalid_options';

    /** No account has the email, and `--create` was not given (or `--demote` was). */
    case UserNotFound = 'user_not_found';

    /** A new account needs `--generate-password`, since `--json` never prompts. */
    case PasswordRequired = 'password_required';

    /** `--reason` is longer than the 500 characters the audit log accepts. */
    case ReasonInvalid = 'reason_invalid';

    /** `--demote` on the last admin. */
    case LastAdmin = 'last_admin';
}
