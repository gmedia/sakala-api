<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Enums\WorkspaceRole;
use App\Models\LimitProfile;
use App\Models\ManagedBucket;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceQuotaState;
use App\Notifications\UserAlertNotification;
use App\Notifications\Workspace\QuotaNoticeMailNotification;
use App\Services\Workspace\WorkspaceQuotaGauges;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.quota_notices.enabled' => true, 'sakala.notifications.email_coalesce_minutes' => 30]);
    Notification::fake();
    $this->owner = User::factory()->create();
    $this->profile = LimitProfile::factory()->create(['max_projects' => 5, 'max_active_containers' => 10, 'max_buckets' => 5, 'max_bucket_storage_mb' => 1000]);
    $this->workspace = teamWorkspace($this->owner, attributes: ['name' => 'Tim Kopi', 'limit_profile_id' => $this->profile->id]);
    $this->workspace->forceFill(['created_at' => now()->subYear()])->save();
});

/** Runs the sweep, 15 minutes after whatever came before. */
function checkQuotas(object $test): void
{
    $test->travel(15)->minutes();
    $test->artisan('quotas:check')->assertSuccessful();
}

function addQuotaProjects(object $test, int $count, ?Workspace $workspace = null): void
{
    Project::factory()->count($count)->inWorkspace($workspace ?? $test->workspace, $test->owner)->create();
}

test('owners and members are told in the app, verified owners by email, viewers and outsiders not at all', function (): void {
    [$secondOwner, $unverified, $member, $viewer, $outsider] = [
        User::factory()->create(), User::factory()->unverified()->create(), User::factory()->create(), User::factory()->create(), User::factory()->create(['role' => UserRole::Admin]),
    ];
    addWorkspaceMember($this->workspace, $secondOwner, WorkspaceRole::Owner);
    addWorkspaceMember($this->workspace, $unverified, WorkspaceRole::Owner);
    addWorkspaceMember($this->workspace, $member, WorkspaceRole::Member);
    addWorkspaceMember($this->workspace, $viewer, WorkspaceRole::Viewer);
    checkQuotas($this);
    Notification::assertNothingSent();

    addQuotaProjects($this, 4);
    checkQuotas($this);

    foreach ([$this->owner, $secondOwner, $unverified, $member] as $user) {
        Notification::assertSentTo($user, UserAlertNotification::class, fn (UserAlertNotification $notice): bool => $notice->category->value === 'quota'
            && $notice->title === 'Kuota workspace hampir habis'
            && $notice->message === 'Pemakaian workspace Tim Kopi: proyek 4 dari 5. Saat penuh, proyek baru tidak bisa dibuat.'
            && $notice->workspaceId === $this->workspace->id);
    }

    Notification::assertSentTo([$this->owner, $secondOwner], QuotaNoticeMailNotification::class);
    Notification::assertNotSentTo([$unverified, $member], QuotaNoticeMailNotification::class);
    Notification::assertNothingSentTo([$viewer, $outsider]);
});

test('a crossing is told once however often the sweep runs', function (): void {
    checkQuotas($this);
    addQuotaProjects($this, 4);

    foreach (range(1, 5) as $run) {
        checkQuotas($this);
    }

    Notification::assertSentToTimes($this->owner, UserAlertNotification::class, 1);
    Notification::assertSentToTimes($this->owner, QuotaNoticeMailNotification::class, 1);
});

test('the first look at an existing workspace is silent, a workspace made today is not', function (): void {
    addQuotaProjects($this, 5);
    $fresh = teamWorkspace($this->owner, attributes: ['name' => 'Baru', 'limit_profile_id' => $this->profile->id]);
    addQuotaProjects($this, 5, $fresh);

    checkQuotas($this);
    checkQuotas($this);

    Notification::assertSentToTimes($this->owner, QuotaNoticeMailNotification::class, 1);
    Notification::assertSentTo($this->owner, QuotaNoticeMailNotification::class, fn (QuotaNoticeMailNotification $mail): bool => $mail->workspaceId === $fresh->id);
});

test('quotas that cross together are one notification and one email', function (): void {
    checkQuotas($this);
    addQuotaProjects($this, 5);
    $node = storageNode();

    foreach (['foto', 'video', 'arsip', 'cadangan'] as $name) {
        bucketIn($this->workspace, $node, ['name' => $name, 'quota_mb' => 100, 'reserved_quota_mb' => 100, 'size_bytes' => 90 * 1024 * 1024]);
    }

    checkQuotas($this);

    Notification::assertSentToTimes($this->owner, UserAlertNotification::class, 1);
    Notification::assertSentToTimes($this->owner, QuotaNoticeMailNotification::class, 1);
    Notification::assertSentTo($this->owner, QuotaNoticeMailNotification::class, fn (QuotaNoticeMailNotification $mail): bool => count($mail->quotas) === 6
        && $mail->toMail($this->owner)->subject === '6 kuota workspace Tim Kopi di Sakala hampir habis');
    // The buckets are emailed only; buckets:check-usage tells the app.
    Notification::assertSentTo($this->owner, UserAlertNotification::class, fn (UserAlertNotification $notice): bool => str_contains($notice->message, 'proyek 5 dari 5, bucket 4 dari 5')
        && ! str_contains($notice->message, 'foto'));
});

test('a crossing inside the mail window waits for its end and is dropped when it clears', function (): void {
    config(['sakala.notifications.email_coalesce_minutes' => 40]);
    checkQuotas($this);
    addQuotaProjects($this, 4);
    checkQuotas($this);

    $bucket = bucketIn($this->workspace, storageNode(), ['name' => 'foto', 'quota_mb' => 100, 'reserved_quota_mb' => 100, 'size_bytes' => 90 * 1024 * 1024]);
    checkQuotas($this);
    checkQuotas($this);
    Notification::assertSentToTimes($this->owner, QuotaNoticeMailNotification::class, 1);

    checkQuotas($this);
    Notification::assertSentToTimes($this->owner, QuotaNoticeMailNotification::class, 2);

    $bucket->update(['size_bytes' => 100 * 1024 * 1024]);
    checkQuotas($this);
    $bucket->update(['size_bytes' => 0]);
    checkQuotas($this);
    checkQuotas($this);
    checkQuotas($this);
    Notification::assertSentToTimes($this->owner, QuotaNoticeMailNotification::class, 2);
});

test('a crossing told less than a week ago is told late, when it is still there', function (): void {
    checkQuotas($this);
    addQuotaProjects($this, 5);
    checkQuotas($this);
    Project::query()->where('workspace_id', $this->workspace->id)->limit(5)->get()->each->delete();
    checkQuotas($this);
    addQuotaProjects($this, 5);
    checkQuotas($this);
    Notification::assertSentToTimes($this->owner, QuotaNoticeMailNotification::class, 1);

    $this->travel(7)->days();
    checkQuotas($this);
    checkQuotas($this);
    Notification::assertSentToTimes($this->owner, QuotaNoticeMailNotification::class, 2);
    Notification::assertSentToTimes($this->owner, UserAlertNotification::class, 2);
});

test('a full quota that eased inside the mail window is emailed once it is full again', function (): void {
    checkQuotas($this);
    addQuotaProjects($this, 4);
    checkQuotas($this);
    addQuotaProjects($this, 1);
    checkQuotas($this);
    $last = Project::query()->where('workspace_id', $this->workspace->id)->firstOrFail();
    $last->delete();
    checkQuotas($this);
    Notification::assertSentToTimes($this->owner, QuotaNoticeMailNotification::class, 1);

    addQuotaProjects($this, 1);
    checkQuotas($this);
    checkQuotas($this);
    Notification::assertSentToTimes($this->owner, QuotaNoticeMailNotification::class, 2);
    Notification::assertSentTo($this->owner, QuotaNoticeMailNotification::class, fn (QuotaNoticeMailNotification $mail): bool => str_ends_with((string) $mail->toMail($this->owner)->subject, ' habis')
        && ! str_contains((string) $mail->toMail($this->owner)->subject, 'hampir'));
});

test('deleting the bucket that was emailed about does not open the mail window', function (): void {
    checkQuotas($this);
    $bucket = bucketIn($this->workspace, storageNode(), ['quota_mb' => 100, 'reserved_quota_mb' => 100, 'size_bytes' => 90 * 1024 * 1024]);
    checkQuotas($this);
    $bucket->delete();
    addQuotaProjects($this, 4);
    checkQuotas($this);
    Notification::assertSentToTimes($this->owner, QuotaNoticeMailNotification::class, 1);

    checkQuotas($this);
    Notification::assertSentToTimes($this->owner, QuotaNoticeMailNotification::class, 2);
    expect(WorkspaceQuotaState::query()->where('resource_id', $bucket->id)->exists())->toBeFalse();
});

test('a full class seat points its participant to the teacher', function (): void {
    config(['sakala.learn.enabled' => true]);
    $participant = User::factory()->create();
    $seat = learnJoin($participant, learnJoinToken($this->owner, learnClassroom($this->owner, learnHost($this->owner))));
    checkQuotas($this);
    Project::factory()->count(2)->inWorkspace($seat, $participant)->create();
    checkQuotas($this);

    Notification::assertSentTo($participant, UserAlertNotification::class, fn (UserAlertNotification $notice): bool => $notice->category->value === 'quota'
        && str_contains($notice->message, 'proyek 2 dari 2') && str_contains($notice->message, 'hubungi pengajar'));
    // The class staff only reads the seat.
    Notification::assertNotSentTo($this->owner, UserAlertNotification::class, fn (UserAlertNotification $notice): bool => $notice->workspaceId === $seat->id && $notice->category->value === 'quota');
});

test('lowering a profile that many workspaces use sends no email', function (): void {
    $workspaces = collect(range(1, 5))->map(function (): Workspace {
        $workspace = teamWorkspace($this->owner, attributes: ['limit_profile_id' => $this->profile->id]);
        addQuotaProjects($this, 3, $workspace);

        return $workspace;
    });
    addQuotaProjects($this, 3);
    checkQuotas($this);
    $this->profile->update(['max_projects' => 3, 'max_active_containers' => 2]);
    checkQuotas($this);
    checkQuotas($this);

    Notification::assertNotSentTo($this->owner, QuotaNoticeMailNotification::class);
    Notification::assertSentToTimes($this->owner, UserAlertNotification::class, $workspaces->count() + 1);
});

test('the bell and the email each follow their own preference', function (): void {
    checkQuotas($this);
    $this->owner->update(['notification_preferences' => ['quota' => false]]);
    $member = User::factory()->create(['notification_email_preferences' => ['quota' => false]]);
    addWorkspaceMember($this->workspace, $member, WorkspaceRole::Owner);
    addQuotaProjects($this, 4);
    checkQuotas($this);

    Notification::assertNotSentTo($this->owner, UserAlertNotification::class);
    Notification::assertSentTo($this->owner, QuotaNoticeMailNotification::class);
    Notification::assertSentTo($member, UserAlertNotification::class);
    Notification::assertNotSentTo($member, QuotaNoticeMailNotification::class);
});

test('no email goes out while email delivery is off, and none is made up for later', function (): void {
    checkQuotas($this);
    config(['sakala.email_delivery_enabled' => false]);
    addQuotaProjects($this, 4);
    checkQuotas($this);
    config(['sakala.email_delivery_enabled' => true]);
    $this->travel(1)->hours();
    checkQuotas($this);

    Notification::assertSentToTimes($this->owner, UserAlertNotification::class, 1);
    Notification::assertNotSentTo($this->owner, QuotaNoticeMailNotification::class);
});

test('turning the notices off forgets everything, and on again starts silently', function (): void {
    checkQuotas($this);
    config(['sakala.quota_notices.enabled' => false]);
    addQuotaProjects($this, 5);
    checkQuotas($this);
    expect(WorkspaceQuotaState::query()->count())->toBe(0);
    config(['sakala.quota_notices.enabled' => true]);
    checkQuotas($this);
    checkQuotas($this);

    Notification::assertNothingSent();
    expect(WorkspaceQuotaState::query()->where('quota', 'projects')->where('workspace_id', $this->workspace->id)->sole()->level?->value)->toBe('reached');
});

test('the state of a deleted bucket and of a deleted workspace goes away', function (): void {
    $bucket = bucketIn($this->workspace, storageNode(), ['size_bytes' => 1, 'quota_mb' => 100, 'reserved_quota_mb' => 100]);
    checkQuotas($this);
    expect(WorkspaceQuotaState::query()->where('resource_id', $bucket->id)->exists())->toBeTrue();

    ManagedBucket::query()->whereKey($bucket->id)->delete();
    addQuotaProjects($this, 1);
    checkQuotas($this);
    expect(WorkspaceQuotaState::query()->where('resource_id', $bucket->id)->exists())->toBeFalse();

    Project::query()->forceDelete();
    $this->workspace->delete();
    expect(WorkspaceQuotaState::query()->where('workspace_id', $this->workspace->id)->exists())->toBeFalse();
});

test('a workspace that fails does not keep the others from being told', function (): void {
    checkQuotas($this);
    $broken = teamWorkspace($this->owner);
    addQuotaProjects($this, 4);
    WorkspaceQuotaState::creating(static fn (WorkspaceQuotaState $state): ?bool => $state->workspace_id === $broken->id ? throw new RuntimeException('broken') : null);

    $this->artisan('quotas:check')->assertFailed();

    Notification::assertSentTo($this->owner, QuotaNoticeMailNotification::class);
});

test('an empty workspace is read once, then left alone', function (): void {
    checkQuotas($this);
    $this->travel(1)->hours();
    $before = WorkspaceQuotaState::query()->where('workspace_id', $this->workspace->id)->max('updated_at');
    $this->artisan('quotas:check')->expectsOutputToContain('Checked 0 workspace(s)')->assertSuccessful();

    expect(WorkspaceQuotaState::query()->where('workspace_id', $this->workspace->id)->max('updated_at'))->toBe($before);
});

test('a participant is pointed to the teacher, a team to the admins', function (): void {
    $gauge = app(WorkspaceQuotaGauges::class)->for($this->workspace)[0];
    $lines = static fn (bool $seat): string => implode(' ', (new QuotaNoticeMailNotification('w', 'Kursi 1', $seat, [$gauge]))->toMail(User::factory()->create())->introLines);

    expect($lines(true))->toContain('hubungi pengajar')->not->toContain('admin Sakala')
        ->and($lines(false))->toContain('admin Sakala');
});

test('the check runs every 15 minutes on one server', function (): void {
    $event = collect(app(Schedule::class)->events())->first(static fn ($event): bool => str_ends_with((string) $event->command, 'quotas:check'));

    expect($event->expression)->toBe('*/15 * * * *')->and($event->onOneServer)->toBeTrue()->and($event->withoutOverlapping)->toBeTrue();
});
