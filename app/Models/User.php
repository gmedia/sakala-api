<?php

declare(strict_types=1);

namespace App\Models;

use App\Data\Notification\NotificationPreferencesData;
use App\Enums\LegalDocument;
use App\Enums\NotificationCategory;
use App\Enums\OnboardingProfile;
use App\Enums\OnboardingSource;
use App\Enums\UserRole;
use App\Enums\WorkspaceRole;
use App\Notifications\Auth\ResetPasswordNotification;
use App\Notifications\Auth\VerifyEmailNotification;
use App\Services\Auth\TwoFactorPolicy;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Auth\MustVerifyEmail as MustVerifyEmailTrait;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\Contracts\HasAbilities;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\TransientToken;

/**
 * @property int $id
 * @property string $name
 * @property string $username
 * @property string $email
 * @property string|null $pending_email
 * @property array<string, bool>|null $notification_preferences
 * @property array<string, bool>|null $notification_email_preferences
 * @property CarbonImmutable|null $created_at
 * @property Carbon|null $email_verified_at
 * @property string|null $password
 * @property UserRole $role
 * @property string|null $avatar_url
 * @property OnboardingSource|null $onboarding_source
 * @property OnboardingProfile|null $onboarding_role
 * @property CarbonImmutable|null $onboarding_completed_at
 * @property CarbonImmutable|null $last_login_at
 * @property UserRole $role
 * @property CarbonImmutable|null $credentials_added_at When a session of the account last created a way to confirm it: a first password, two-factor authentication, or new recovery codes.
 * @property int $session_generation Raised to end every session started before (SessionGeneration).
 * @property int|null $max_owned_teams Null follows config('sakala.workspaces.max_owned_teams_per_user').
 */
#[Fillable([
    'name',
    'email',
    'pending_email',
    'notification_preferences',
    'notification_email_preferences',
    'username',
    'password',
    'role',
    'avatar_url',
    'avatar_path',
    'onboarding_source',
    'onboarding_role',
    'onboarding_completed_at',
    'last_login_at',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, MustVerifyEmailTrait, Notifiable;

    /** @var array<string, mixed> The column default, so a user that was just created carries it too. */
    protected $attributes = [
        'session_generation' => 0,
    ];

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    /**
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    public function notificationPreferences(): NotificationPreferencesData
    {
        return NotificationPreferencesData::fromStored($this->notification_preferences, $this->notification_email_preferences);
    }

    public function wantsNotification(NotificationCategory $category): bool
    {
        return $this->notificationPreferences()->preferences[$category->value];
    }

    /** False for a category without an email channel. Independent of the in-app preference. */
    public function wantsNotificationEmail(NotificationCategory $category): bool
    {
        return $this->notificationPreferences()->email[$category->value] ?? false;
    }

    /**
     * Channel the database notifications are pushed on; see routes/channels.php.
     */
    public function receivesBroadcastNotificationsOn(): string
    {
        return 'users.'.$this->id;
    }

    /**
     * Admin powers (policy bypasses, admin routes, quota bypasses) belong to a
     * person signed in to the Console, never to a token they made. Fails
     * closed: any access token other than Sanctum's session marker counts. While
     * admins must have a second factor, an admin without one has none of them
     * either; for the account's role alone, read `role`.
     */
    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin
            && ! $this->actsThroughAccessToken()
            && ! $this->hasAdminRoleWithoutRequiredTwoFactor();
    }

    /** An admin who has to enrol in two-factor authentication before the role does anything (TwoFactorPolicy::requiredByAdminRole()). */
    public function hasAdminRoleWithoutRequiredTwoFactor(): bool
    {
        return TwoFactorPolicy::requiredByAdminRole($this) && ! $this->hasTwoFactorEnabled();
    }

    /**
     * Whether this instance was authenticated by an access token, such as a
     * personal access token, rather than the Console session. The token is
     * attached to this instance only: a copy loaded again from the database
     * answers false.
     */
    public function actsThroughAccessToken(): bool
    {
        // Sanctum documents a PersonalAccessToken here, but the property is
        // null until a guard sets it, and a session request gets a TransientToken.
        /** @var HasAbilities|null $token */
        $token = $this->currentAccessToken();

        return $token !== null && ! $token instanceof TransientToken;
    }

    /** @return HasMany<OAuthAccount, $this> */
    public function oauthAccounts(): HasMany
    {
        return $this->hasMany(OAuthAccount::class);
    }

    /**
     * The TOTP secret, confirmed or still waiting for its first code.
     *
     * @return HasOne<UserTwoFactor, $this>
     */
    public function twoFactor(): HasOne
    {
        return $this->hasOne(UserTwoFactor::class);
    }

    /** @return HasMany<UserRecoveryCode, $this> */
    public function recoveryCodes(): HasMany
    {
        return $this->hasMany(UserRecoveryCode::class);
    }

    /**
     * Whether signing in needs a second factor. Follows the account, not
     * SAKALA_TWO_FACTOR_ENABLED: turning the flag off must not weaken an
     * account that already enrolled.
     */
    public function hasTwoFactorEnabled(): bool
    {
        return $this->twoFactor()->whereNotNull('confirmed_at')->exists();
    }

    /** @return HasMany<LegalAcceptance, $this> */
    public function legalAcceptances(): HasMany
    {
        return $this->hasMany(LegalAcceptance::class);
    }

    /**
     * Whether this user still has to accept the current terms or acceptable use
     * version. The privacy notice is not part of this: it is only acknowledged.
     */
    public function requiresLegalAcceptance(): bool
    {
        $accepted = $this->legalAcceptances()
            ->where(fn (Builder $query) => $query
                ->where(['document' => LegalDocument::Terms->value, 'version' => LegalDocument::Terms->currentVersion()])
                ->orWhere(fn (Builder $query) => $query
                    ->where(['document' => LegalDocument::AcceptableUse->value, 'version' => LegalDocument::AcceptableUse->currentVersion()])))
            ->count();

        return $accepted < 2;
    }

    /**
     * Projects this user created, in any workspace. Ownership is the workspace's:
     * see personalWorkspace() and workspaces().
     *
     * @return HasMany<Project, $this>
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * Campus email claims of this account (ADR-025), every status.
     *
     * @return HasMany<InstitutionVerification, $this>
     */
    public function institutionVerifications(): HasMany
    {
        return $this->hasMany(InstitutionVerification::class);
    }

    /**
     * The one campus invitation email of this account, or its objection to it (ADR-025).
     *
     * @return HasOne<CampusInvitation, $this>
     */
    public function campusInvitation(): HasOne
    {
        return $this->hasOne(CampusInvitation::class);
    }

    /**
     * The account's places in classes (ADR-026).
     *
     * @return HasMany<ClassroomEnrollment, $this>
     */
    public function classroomEnrollments(): HasMany
    {
        return $this->hasMany(ClassroomEnrollment::class);
    }

    /**
     * Classes this account teaches or mentors (ADR-026).
     *
     * @return HasMany<ClassroomStaff, $this>
     */
    public function classroomStaff(): HasMany
    {
        return $this->hasMany(ClassroomStaff::class);
    }

    /** @return HasOne<Workspace, $this> */
    public function personalWorkspace(): HasOne
    {
        return $this->hasOne(Workspace::class, 'personal_user_id');
    }

    /** @return BelongsToMany<Workspace, $this, WorkspaceMember, 'membership'> */
    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class, 'workspace_members')
            ->using(WorkspaceMember::class)
            ->as('membership')
            ->withPivot(['id', 'role'])
            ->withTimestamps();
    }

    /**
     * Teams this account owns that require two-factor authentication. Reads
     * the setting only; SAKALA_TWO_FACTOR_ENABLED decides whether it counts.
     *
     * @return BelongsToMany<Workspace, $this, WorkspaceMember, 'membership'>
     */
    public function ownedTeamsRequiringTwoFactor(): BelongsToMany
    {
        return $this->workspaces()
            ->wherePivot('role', WorkspaceRole::Owner->value)
            ->whereNotNull('workspaces.two_factor_required_at');
    }

    /** @return HasMany<WorkspaceMember, $this> */
    public function workspaceMemberships(): HasMany
    {
        return $this->hasMany(WorkspaceMember::class);
    }

    /** The cap on teams this user may own; an admin can raise it per user. */
    public function maxOwnedTeams(): int
    {
        return $this->max_owned_teams ?? (int) config('sakala.workspaces.max_owned_teams_per_user', 2);
    }

    /** @return BelongsToMany<GithubInstallation, $this> */
    public function githubInstallations(): BelongsToMany
    {
        return $this->belongsToMany(GithubInstallation::class)->withPivot('last_verified_at')->withTimestamps();
    }

    /** @return HasMany<Deployment, $this> */
    public function requestedDeployments(): HasMany
    {
        return $this->hasMany(Deployment::class, 'requested_by');
    }

    /** @return HasMany<Feedback, $this> */
    public function feedbacks(): HasMany
    {
        return $this->hasMany(Feedback::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'onboarding_source' => OnboardingSource::class,
            'onboarding_role' => OnboardingProfile::class,
            'onboarding_completed_at' => 'immutable_datetime',
            'last_login_at' => 'immutable_datetime',
            'credentials_added_at' => 'immutable_datetime',
            'notification_preferences' => 'array',
            'notification_email_preferences' => 'array',
            'created_at' => 'immutable_datetime',
            'max_owned_teams' => 'integer',
            'session_generation' => 'integer',
        ];
    }
}
