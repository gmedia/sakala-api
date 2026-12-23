<?php

declare(strict_types=1);

use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportSource;
use App\Enums\AbuseReportStatus;
use App\Jobs\Abuse\SendAbuseReportAcknowledgement;
use App\Models\AbuseReport;
use App\Models\AbuseReportEvent;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Notifications\Abuse\AbuseReportReceivedNotification;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    enableAbuseReports();
    fakeTurnstile();
    Notification::fake();
});

/** The form as a browser sends it, from an address of its own unless told otherwise. */
function submitAbuseForm(array $fields = [], string $ip = '198.51.100.7'): TestResponse
{
    static $token = 0;
    $token++;

    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->call('POST', '/api/v1/public/abuse-reports', array_filter([
        'target_url' => 'https://toko-palsu.sakala.app/masuk?next=1',
        'category' => 'phishing',
        'description' => "Meniru halaman masuk bank.\nMinta PIN.",
        'reporter_email' => 'pelapor@example.test',
        'reporter_name' => 'Rani Pelapor',
        'cf-turnstile-response' => "token-{$token}",
        ...$fields,
    ], static fn (mixed $value): bool => $value !== null), server: ['HTTP_ACCEPT' => 'text/html']);
}

/** The path and query the browser is sent to, always on the landing. */
function abuseFormTarget(TestResponse $response): string
{
    $response->assertStatus(303);
    $location = (string) $response->headers->get('Location');

    expect($location)->toStartWith(ABUSE_LANDING_URL.'/')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');

    return substr($location, strlen(ABUSE_LANDING_URL));
}

test('a report is kept, matched to the project, and answered with its reference', function (): void {
    $project = Project::factory()->create(['slug' => 'toko-palsu']);

    $target = abuseFormTarget(submitAbuseForm());
    $report = AbuseReport::query()->sole();

    expect($target)->toBe('/lapor/terima-kasih?ref='.$report->reference)
        ->and($report->reference)->toMatch('/^LP-[2-9A-HJKMNP-Z]{10}$/')
        ->and($report)
        ->source->toBe(AbuseReportSource::PublicForm)
        ->category->toBe(AbuseReportCategory::Phishing)
        ->status->toBe(AbuseReportStatus::New)
        ->target_url->toBe('https://toko-palsu.sakala.app/masuk?next=1')
        ->target_host->toBe('toko-palsu.sakala.app')
        ->project_id->toBe($project->id)
        ->workspace_id->toBe($project->workspace_id)
        ->reporter_email->toBe('pelapor@example.test')
        ->description->toBe("Meniru halaman masuk bank.\nMinta PIN.")
        ->and(AbuseReportEvent::query()->sole())
        ->type->toBe(AbuseReportEventType::Submitted)
        ->actor_id->toBeNull()
        ->and(AuditEvent::query()->where('action', 'like', 'abuse_report.%')->exists())->toBeFalse();

    Http::assertSent(fn (Request $request): bool => $request->url() === TURNSTILE_VERIFY_URL
        && $request['secret'] === 'turnstile-secret'
        && str_starts_with((string) $request['response'], 'token-')
        && ! isset($request['remoteip']));
});

test('the reporter is encrypted and the IP address is nowhere in the database', function (): void {
    submitAbuseForm(ip: '198.51.100.77');

    $rows = json_encode([DB::table('abuse_reports')->get(), DB::table('abuse_report_events')->get(), DB::table('audit_events')->get()], JSON_THROW_ON_ERROR);

    expect($rows)->not->toContain('pelapor@example.test')
        ->not->toContain('Rani Pelapor')
        ->not->toContain('Minta PIN')
        ->not->toContain('198.51.100.77')
        ->and(json_encode(AbuseReport::query()->sole()))->not->toContain('reporter')->not->toContain('Rani');
});

test('the answer is the same for a project, a custom domain, and an address Sakala does not serve', function (string $url, ?string $matches): void {
    $project = Project::factory()->create(['slug' => 'toko-palsu']);
    projectDomain($project, ['hostname' => 'www.tokopalsu.com'], verified: true);
    projectDomain(Project::factory()->create(), ['hostname' => 'pending.example.com']);

    $target = abuseFormTarget(submitAbuseForm(['target_url' => $url]));
    $report = AbuseReport::query()->sole();

    expect($target)->toBe('/lapor/terima-kasih?ref='.$report->reference)
        ->and($report->project_id)->toBe($matches === null ? null : $project->id);
})->with([
    'project address' => ['https://toko-palsu.sakala.app', 'project'],
    'uppercase, a trailing dot, and no scheme' => ['TOKO-PALSU.sakala.app./x', 'project'],
    'verified custom domain' => ['http://www.tokopalsu.com:8080/', 'project'],
    'unverified claim' => ['https://pending.example.com', null],
    'unknown slug' => ['https://tidak-ada.sakala.app', null],
    'deeper name' => ['https://a.toko-palsu.sakala.app', null],
    'the platform itself' => ['https://sakala.app', null],
    'somewhere else' => ['https://example.org', null],
]);

test('a deleted project is not matched', function (): void {
    Project::factory()->create(['slug' => 'toko-palsu'])->delete();

    submitAbuseForm();

    expect(AbuseReport::query()->sole()->project_id)->toBeNull();
});

test('a wrong field sends the browser back with field names and nothing that was typed', function (array $fields, string $names): void {
    expect(abuseFormTarget(submitAbuseForm($fields)))->toBe('/lapor?error=invalid&fields='.rawurlencode($names))
        ->and(AbuseReport::query()->exists())->toBeFalse();

    Http::assertNothingSent();
})->with([
    'no address' => [['target_url' => null], 'target_url'],
    'javascript address' => [['target_url' => 'javascript:alert(1)'], 'target_url'],
    'file address' => [['target_url' => 'file:///etc/passwd'], 'target_url'],
    'array address' => [['target_url' => ['a']], 'target_url'],
    'unknown category' => [['category' => 'x'], 'category'],
    'empty description' => [['description' => '  '], 'description'],
    'NUL byte' => [['description' => "a\0b"], 'description'],
    'broken UTF-8' => [['description' => "a\xC3\x28b"], 'description'],
    'long description' => [['description' => str_repeat('a', 5001)], 'description'],
    'bad email' => [['reporter_email' => 'bukan email'], 'reporter_email'],
    'email the mailer refuses' => [['reporter_email' => 'korban(1)@example.test'], 'reporter_email'],
    'line break in the email' => [['reporter_email' => "a@example.test\nBcc: b@example.test"], 'reporter_email'],
    'two fields' => [['category' => null, 'description' => null], 'category,description'],
]);

test('the language picks between two fixed pages and never an address', function (mixed $language, string $form, string $thanks): void {
    expect(abuseFormTarget(submitAbuseForm(['lang' => $language, 'category' => 'x'])))->toStartWith($form.'?')
        ->and(abuseFormTarget(submitAbuseForm(['lang' => $language])))->toStartWith($thanks.'?ref=');
})->with([
    ['en', '/en/report', '/en/report/thank-you'],
    ['id', '/lapor', '/lapor/terima-kasih'],
    ['https://evil.example', '/lapor', '/lapor/terima-kasih'],
]);

test('a filled trap field gets the usual thanks and keeps nothing', function (): void {
    expect(abuseFormTarget(submitAbuseForm(['website' => 'https://spam.example'])))->toMatch('#^/lapor/terima-kasih\?ref=LP-[2-9A-HJKMNP-Z]{10}$#')
        ->and(AbuseReport::query()->exists())->toBeFalse();

    Http::assertNothingSent();
    Notification::assertNothingSent();
});

test('a missing or refused Turnstile token keeps nothing', function (): void {
    expect(abuseFormTarget(submitAbuseForm(['cf-turnstile-response' => null])))->toBe('/lapor?error=captcha');

    Http::swap(new Factory);
    fakeTurnstile(passes: false, errors: ['timeout-or-duplicate']);
    expect(abuseFormTarget(submitAbuseForm()))->toBe('/lapor?error=captcha')
        ->and(AbuseReport::query()->exists())->toBeFalse();
});

test('a Turnstile that cannot answer refuses the report and logs no personal data', function (Closure $break): void {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    $break();
    Log::spy();

    expect(abuseFormTarget(submitAbuseForm()))->toBe('/lapor?error=unavailable')
        ->and(AbuseReport::query()->exists())->toBeFalse();

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context = []): bool => ! str_contains($message.json_encode($context), 'pelapor')
        && ! str_contains($message.json_encode($context), 'token-'));
})->with([
    'no secret' => [fn () => config(['services.turnstile.secret' => null])],
    'wrong secret' => [fn () => fakeTurnstile(passes: false, errors: ['invalid-input-secret'])],
    'server error' => [fn () => Http::fake([TURNSTILE_VERIFY_URL => Http::response('', 502)])],
    'no connection' => [fn () => Http::fake([TURNSTILE_VERIFY_URL => Http::failedConnection()])],
]);

test('a double submit is one report with one reference and one email', function (): void {
    $first = abuseFormTarget(submitAbuseForm(['cf-turnstile-response' => 'same']));
    $second = abuseFormTarget(submitAbuseForm(['cf-turnstile-response' => 'same']));

    expect($second)->toBe($first)->and(AbuseReport::query()->count())->toBe(1);
    Http::assertSentCount(1);
    Notification::assertSentOnDemandTimes(AbuseReportReceivedNotification::class, 1);
});

test('the acknowledgement holds the reference and nothing that was typed', function (): void {
    Project::factory()->create(['slug' => 'toko-palsu']);
    submitAbuseForm();
    $reference = AbuseReport::query()->sole()->reference;

    Notification::assertSentOnDemand(
        AbuseReportReceivedNotification::class,
        function (AbuseReportReceivedNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($reference): bool {
            $mail = (string) $notification->toMail($notifiable)->render();

            expect($mail)->toContain($reference)->toContain('phishing')
                ->not->toContain('toko-palsu')->not->toContain('Rani')->not->toContain('PIN');

            return $notifiable->routes['mail'] === 'pelapor@example.test';
        },
    );
});

test('no email goes out without an address, with delivery off, or past the daily limit of one address', function (): void {
    submitAbuseForm(['reporter_email' => null]);
    config(['sakala.email_delivery_enabled' => false]);
    submitAbuseForm();
    Notification::assertNothingSent();

    config(['sakala.email_delivery_enabled' => true]);

    foreach (range(1, 5) as $i) {
        submitAbuseForm(['reporter_email' => $i % 2 ? 'korban@example.test' : 'KORBAN@example.test'], ip: "198.51.100.{$i}");
    }

    Notification::assertSentOnDemandTimes(AbuseReportReceivedNotification::class, 3);
    expect(AbuseReport::query()->count())->toBe(7);
});

test('the sixth report in an hour from one address goes back to the form', function (): void {
    foreach (range(1, 5) as $ignored) {
        submitAbuseForm();
    }

    expect(abuseFormTarget(submitAbuseForm(['lang' => 'en'])))->toBe('/en/report?error=rate_limited')
        ->and(AbuseReport::query()->count())->toBe(5)
        ->and(abuseFormTarget(submitAbuseForm(ip: '198.51.100.8')))->toStartWith('/lapor/terima-kasih');

    $this->travel(61)->minutes();
    expect(abuseFormTarget(submitAbuseForm()))->toStartWith('/lapor/terima-kasih');
});

test('with the flag off the form is not there and keeps nothing', function (): void {
    enableAbuseReports(false);

    submitAbuseForm()->assertNotFound();

    expect(AbuseReport::query()->exists())->toBeFalse();
    Http::assertNothingSent();
});

test('the slower half of a double submit answers with the report of the faster one', function (): void {
    Http::swap(new Factory);
    Http::preventStrayRequests();
    $winner = null;
    Http::fake([TURNSTILE_VERIFY_URL => function (Request $request) use (&$winner) {
        $winner = AbuseReport::factory()->create(['submission_key' => hash('sha256', (string) $request['response'])]);

        return Http::response(['success' => true]);
    }]);

    $target = abuseFormTarget(submitAbuseForm());

    expect($target)->toBe('/lapor/terima-kasih?ref='.$winner->reference)
        ->and(AbuseReport::query()->count())->toBe(1);
    Notification::assertNothingSent();
});

test('a report that cannot be stored goes back to the form and logs none of it', function (): void {
    AbuseReport::creating(fn () => throw new QueryException('pgsql', 'insert', ['Minta PIN'], new PDOException('gagal')));
    Log::spy();

    expect(abuseFormTarget(submitAbuseForm()))->toBe('/lapor?error=unavailable');

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => ! str_contains($message.json_encode($context), 'PIN'));
});

test('a refused acknowledgement is retried, then given up without the address and without a failed job', function (): void {
    Notification::swap(new ChannelManager(app()));
    Mail::shouldReceive('mailer')->andThrow(new RuntimeException('550 pelapor@example.test rejected'));
    Log::spy();
    $job = new SendAbuseReportAcknowledgement('pelapor@example.test', 'LP-7KQ2M9XWTB', AbuseReportCategory::Phishing);

    $job->withFakeQueueInteractions();
    $job->handle();
    $job->assertReleased(60);

    $last = (clone $job)->withFakeQueueInteractions();
    $last->job->attempts = 3;
    $last->handle();
    $last->assertNotReleased();
    $last->assertNotFailed();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['reference'] === 'LP-7KQ2M9XWTB'
        && ! str_contains($message.json_encode($context), 'pelapor'));
});
