<?php

declare(strict_types=1);

use App\Exceptions\Abuse\AutomaticSuspensionHeldException;
use App\Exceptions\Agent\CommandConflictException;
use App\Exceptions\Agent\ReportIdempotencyConflictException;
use App\Exceptions\Auth\EmailDeliveryUnavailableException;
use App\Exceptions\Auth\GithubOAuthIdentityException;
use App\Exceptions\Auth\GoogleOAuthIdentityException;
use App\Exceptions\Classroom\ClassroomStaffChangedException;
use App\Exceptions\CustomDomain\InvalidCustomDomainNameException;
use App\Exceptions\Database\DatabaseLimitExceededException;
use App\Exceptions\GitHub\GithubRateLimitedException;
use App\Exceptions\GitHub\GithubUnavailableException;
use App\Exceptions\Institution\CampusEmailNotEligibleException;
use App\Exceptions\Runtime\ActiveDeploymentLimitExceededException;
use App\Exceptions\Runtime\AvatarStorageUnavailableException;
use App\Exceptions\Schedule\ScheduleLimitExceededException;
use App\Exceptions\Workspace\TeamLimitExceededException;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Finder\Finder;

/**
 * Exceptions under app/Exceptions that are still reported: a service the API
 * depends on failed (5xx), or the exception never reaches the handler
 * because its caller catches it. Everything else there is a business
 * refusal the response explains, and is never reported.
 */
const REPORTED_EXCEPTIONS = [
    AvatarStorageUnavailableException::class,
    EmailDeliveryUnavailableException::class,
    GithubRateLimitedException::class,
    GithubUnavailableException::class,
    CommandConflictException::class,
    ReportIdempotencyConflictException::class,
    GithubOAuthIdentityException::class,
    GoogleOAuthIdentityException::class,
    InvalidCustomDomainNameException::class,
    // Caught by SuspendScanningProjectAction, which throws it to undo a suspension.
    AutomaticSuspensionHeldException::class,
    // Caught by JoinClassroomAction, which starts the join over; reaching the handler means it kept repeating.
    ClassroomStaffChangedException::class,
];

/** @return list<MessageLogged> Every log record written while $run runs. */
function logRecordsDuring(Closure $run): array
{
    $records = [];
    Event::listen(MessageLogged::class, function (MessageLogged $record) use (&$records): void {
        $records[] = $record;
    });

    $run();

    return $records;
}

test('every exception in app/Exceptions is either a refusal that is never reported or on the reported list', function (): void {
    $unmarked = [];

    foreach (Finder::create()->files()->name('*.php')->in(app_path('Exceptions')) as $file) {
        $class = 'App\\Exceptions\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
        $reflection = new ReflectionClass($class);

        if ($reflection->isAbstract() || ! $reflection->isSubclassOf(Throwable::class)) {
            continue;
        }

        $silent = $reflection->implementsInterface(ShouldntReport::class);
        $reported = in_array($class, REPORTED_EXCEPTIONS, true);

        if ($silent === $reported) {
            $unmarked[] = $class;
        }
    }

    // A new exception must choose: implement ShouldntReport (a 4xx the
    // response explains), or be added to REPORTED_EXCEPTIONS.
    expect($unmarked)->toBe([]);
});

test('regression: business refusals write nothing to the log, unexpected errors still do', function (): void {
    $refusals = logRecordsDuring(function (): void {
        report(new ActiveDeploymentLimitExceededException(limit: 1, current: 1));
        report(new ScheduleLimitExceededException(limit: 1, current: 1));
        report(new DatabaseLimitExceededException(limit: 1, current: 1));
        report(new TeamLimitExceededException(limit: 1, current: 1));
        report(CampusEmailNotEligibleException::domain());
    });

    expect($refusals)->toBe([]);

    $failure = logRecordsDuring(fn () => report(new RuntimeException('tak terduga')));

    expect($failure)->toHaveCount(1)
        ->and($failure[0]->level)->toBe('error');
});

test('the API image keeps function arguments out of exception traces', function (): void {
    $ini = parse_ini_file(base_path('docker/php/conf.d/zz-sakala.ini'), false, INI_SCANNER_TYPED);
    $dockerfile = (string) file_get_contents(base_path('Dockerfile'));

    // Without it a trace prints the first 15 characters of every string
    // argument, such as a campus email address (`match('uji.sakala@gmai...')`).
    expect($ini['zend.exception_ignore_args'] ?? null)->toBeTrue()
        ->and($dockerfile)->toContain('COPY docker/php/conf.d/zz-sakala.ini');
});
