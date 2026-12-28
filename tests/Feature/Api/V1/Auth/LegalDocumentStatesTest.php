<?php

declare(strict_types=1);

use App\Enums\LegalAcceptanceAction;
use App\Enums\LegalAcceptanceSource;
use App\Enums\LegalDocument;
use App\Models\LegalAcceptance;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    announcedTogether();
    config()->set('sakala.landing_url', 'https://site.example.test/');
    $this->travelTo(CarbonImmutable::parse('2027-03-01 00:00:00', 'Asia/Jakarta'));
    $this->user = User::factory()->create();
    LegalAcceptance::query()->delete();
    $this->actingAs($this->user, 'web');
});

function recordLegal(User $user, LegalDocument $document, string $version): void
{
    LegalAcceptance::query()->insert([
        'user_id' => $user->id, 'document' => $document->value, 'version' => $version,
        'action' => LegalAcceptanceAction::Accepted->value, 'source' => LegalAcceptanceSource::Reacceptance->value, 'occurred_at' => now(),
    ]);
}

/** @return array<string, array<string, mixed>> by document */
function legalStates(): array
{
    return array_column(test()->getJson('/api/v1/auth/legal-acceptance')->assertOk()->json('data'), null, 'document');
}

test('shows what waits for agreement with its changes, and the notice apart', function (): void {
    recordLegal($this->user, LegalDocument::Terms, 'syarat-v7');
    recordLegal($this->user, LegalDocument::AcceptableUse, 'penggunaan-wajar-v8');
    recordLegal($this->user, LegalDocument::PrivacyNotice, 'privasi-v7');

    $this->getJson('/api/v1/auth/legal-acceptance')->assertOk()->assertExactJson(['data' => [
        ['document' => 'terms', 'title' => 'Syarat Layanan', 'url' => 'https://site.example.test/syarat', 'version' => 'syarat-v8', 'status' => 'needs_agreement', 'recorded_version' => 'syarat-v7', 'changes_since' => 'syarat-v7', 'changes' => ['Syarat delapan.']],
        ['document' => 'acceptable_use', 'title' => 'Kebijakan Penggunaan Wajar', 'url' => 'https://site.example.test/penggunaan-wajar', 'version' => 'penggunaan-wajar-v8', 'status' => 'current', 'recorded_version' => 'penggunaan-wajar-v8', 'changes_since' => null, 'changes' => []],
        // Two versions behind, and the last change only.
        ['document' => 'privacy_notice', 'title' => 'Pemberitahuan Privasi', 'url' => 'https://site.example.test/privasi', 'version' => 'privasi-v9', 'status' => 'changed', 'recorded_version' => 'privasi-v7', 'changes_since' => 'privasi-v8', 'changes' => ['Privasi sembilan.']],
    ]]);
});

test('agreement covers every version since the one agreed to, or lists nothing rather than a part', function (): void {
    recordLegal($this->user, LegalDocument::Terms, 'syarat-v6');
    expect(legalStates()['terms'])->toMatchArray(['changes_since' => 'syarat-v6', 'changes' => ['Syarat tujuh.', 'Syarat delapan.']]);

    LegalAcceptance::query()->delete();
    recordLegal($this->user, LegalDocument::Terms, 'syarat-v1');
    expect(legalStates()['terms'])->toMatchArray(['status' => 'needs_agreement', 'recorded_version' => 'syarat-v1', 'changes_since' => null, 'changes' => []]);
});

test('an account without a record has to agree, and nothing changed for it', function (): void {
    $states = legalStates();

    expect(array_column($states, 'status', 'document'))->toBe(['terms' => 'needs_agreement', 'acceptable_use' => 'needs_agreement', 'privacy_notice' => 'changed'])
        ->and(array_merge(...array_column($states, 'changes')))->toBe([])
        ->and(array_filter(array_column($states, 'recorded_version')))->toBe([]);
});

test('a version that is not in force yet is not shown', function (): void {
    recordLegal($this->user, LegalDocument::Terms, 'syarat-v7');
    $this->travelTo(CarbonImmutable::parse('2027-02-28 23:59:59', 'Asia/Jakarta'));

    expect(legalStates()['terms'])->toMatchArray(['version' => 'syarat-v7', 'status' => 'current']);
});

test('agreeing to the versions shown leaves nothing waiting, and the flag says the same', function (): void {
    $this->getJson('/api/v1/auth/user')->assertJsonPath('data.legal_acceptance_required', true);
    $states = legalStates();

    $this->postJson('/api/v1/auth/legal-acceptance', [
        'accept_terms' => true,
        'terms_version' => $states['terms']['version'],
        'acceptable_use_version' => $states['acceptable_use']['version'],
    ])->assertOk()->assertJsonPath('data.legal_acceptance_required', false);

    expect(array_unique(array_column(legalStates(), 'status')))->toBe(['current']);
});

test('needs a session, and shows no other account\'s record', function (): void {
    recordLegal(User::factory()->create(), LegalDocument::Terms, 'syarat-v5');
    expect(legalStates()['terms']['recorded_version'])->toBeNull();

    auth('web')->logout();
    $this->getJson('/api/v1/auth/legal-acceptance')->assertUnauthorized();
});
