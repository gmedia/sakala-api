<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\LoginMethod;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;

final class ConsoleAuthenticationRedirect
{
    public function dashboard(): string
    {
        return $this->url('/dashboard');
    }

    public function githubOAuthCallback(): string
    {
        return $this->url('/auth/github/callback');
    }

    public function githubOAuthCallbackError(BackedEnum $failure): string
    {
        return $this->url('/auth/github/callback', ['error' => (string) $failure->value]);
    }

    /**
     * Where a provider login goes on when it needs a second factor. `via` says
     * which page to open after it: the GitHub callback page, or the dashboard.
     */
    public function twoFactorChallenge(LoginMethod $via): string
    {
        return $this->url('/login/verifikasi', ['via' => $via->value]);
    }

    public function emailVerificationSuccess(): string
    {
        return $this->url('/email-verified', ['status' => 'success']);
    }

    public function emailVerificationError(): string
    {
        return $this->url('/email-verified', ['status' => 'error']);
    }

    public function passwordReset(string $token, string $email): string
    {
        return $this->url('/reset-password', ['token' => $token, 'email' => $email]);
    }

    public function forgotPassword(): string
    {
        return $this->url('/forgot-password');
    }

    public function emailChangeSuccess(): string
    {
        return $this->url('/email-changed', ['status' => 'success']);
    }

    public function emailChangeError(): string
    {
        return $this->url('/email-changed', ['status' => 'error']);
    }

    public function githubInstallationSuccess(): string
    {
        return $this->url('/projects/new', ['github_installation' => 'connected']);
    }

    public function githubInstallationError(BackedEnum $failure): string
    {
        return $this->url('/projects/new', [
            'github_installation' => 'error',
            'error' => (string) $failure->value,
        ]);
    }

    public function workspace(string $workspaceId): string
    {
        return $this->url('/workspaces/'.rawurlencode($workspaceId));
    }

    /** In its workspace, whichever one is active in the Console. */
    public function database(string $databaseId, string $workspaceId): string
    {
        return $this->url('/databases/'.rawurlencode($databaseId).'?workspace='.rawurlencode($workspaceId));
    }

    public function project(string $projectId): string
    {
        return $this->url('/projects/'.rawurlencode($projectId));
    }

    public function deployment(string $projectId, string $deploymentId): string
    {
        return $this->url('/projects/'.rawurlencode($projectId).'/deployments/'.rawurlencode($deploymentId));
    }

    /** The project's runtime log search, from `$since` (ISO 8601 UTC). */
    public function projectLogs(string $projectId, DateTimeInterface $since): string
    {
        return $this->url('/projects/'.rawurlencode($projectId).'/logs', [
            'since' => CarbonImmutable::instance($since)->utc()->toIso8601ZuluString(),
        ]);
    }

    public function notificationSettings(): string
    {
        return $this->url('/settings', ['tab' => 'notifications']);
    }

    /** A class's page (ADR-026): its assignments for a participant, its overview for staff. */
    public function classroom(string $classroomId): string
    {
        return $this->url('/kelas/'.rawurlencode($classroomId));
    }

    /** The Kampus tab of the settings page (ADR-025). */
    public function campusSettings(): string
    {
        return $this->url('/settings', ['tab' => 'campus']);
    }

    /** The account and security tab of the settings page. */
    public function accountSettings(): string
    {
        return $this->url('/settings', ['tab' => 'account']);
    }

    /** The Token API tab of the settings page (api #130). */
    public function apiTokenSettings(): string
    {
        return $this->url('/settings', ['tab' => 'api-tokens']);
    }

    /**
     * The console page that confirms an email unsubscribe. It receives the query
     * of the signed API link unchanged, because the signature covers it byte for
     * byte, and POSTs it back to the same API path.
     */
    public function notificationUnsubscribe(string $signedQuery): string
    {
        return $this->url('/notifications/unsubscribe').($signedQuery === '' ? '' : '?'.$signedQuery);
    }

    /**
     * The page whose button verifies the login email. Like the unsubscribe
     * page, it POSTs this signed query back unchanged (EmailLinkConfirmation).
     */
    public function emailVerificationConfirm(string $signedQuery): string
    {
        return $this->url('/verify-email').'?'.$signedQuery;
    }

    /** The page whose button applies an email change, with a signed query of the same kind. */
    public function emailChangeConfirm(string $signedQuery): string
    {
        return $this->url('/confirm-email-change').'?'.$signedQuery;
    }

    public function login(): string
    {
        return $this->url('/login');
    }

    public function loginError(BackedEnum $failure): string
    {
        return $this->url('/login', ['error' => (string) $failure->value]);
    }

    /** @param array<string, string> $query */
    private function url(string $path, array $query = []): string
    {
        $url = rtrim((string) config('sakala.console_url'), '/').$path;

        if ($query === []) {
            return $url;
        }

        return $url.'?'.http_build_query($query, encoding_type: PHP_QUERY_RFC3986);
    }
}
