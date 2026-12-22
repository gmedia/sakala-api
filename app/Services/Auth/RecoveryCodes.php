<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserRecoveryCode;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Single-use recovery codes: `XXXXX-XXXXX` in Crockford base32, 50 random
 * bits. That is too few for a fast hash once the database leaks, so they are
 * hashed like passwords.
 */
final class RecoveryCodes
{
    private const string ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const int GROUP_LENGTH = 5;

    /** A normalized code, the form generate() gives. */
    public const string PATTERN = '/^[0-9A-HJKMNP-TV-Z]{5}-[0-9A-HJKMNP-TV-Z]{5}$/D';

    /** @return list<string> */
    public function generate(): array
    {
        return array_map(
            fn (): string => $this->group().'-'.$this->group(),
            range(1, TwoFactorPolicy::RECOVERY_CODE_COUNT),
        );
    }

    /**
     * Deliberately slow; call it before opening a transaction.
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    public function hash(#[SensitiveParameter] array $codes): array
    {
        return array_map(static fn (string $code): string => Hash::make(self::normalize($code)), $codes);
    }

    /**
     * Replaces the whole set. Runs in the caller's transaction.
     *
     * @param  list<string>  $hashes
     */
    public function replace(User $user, array $hashes): void
    {
        $this->forget($user);

        UserRecoveryCode::query()->insert(array_map(static fn (string $hash): array => [
            'user_id' => $user->id,
            'code_hash' => $hash,
            'created_at' => now(),
        ], $hashes));
    }

    public function forget(User $user): void
    {
        UserRecoveryCode::query()->where('user_id', $user->id)->delete();
    }

    public function remaining(User $user): int
    {
        return UserRecoveryCode::query()->unused()->where('user_id', $user->id)->count();
    }

    /**
     * The unused code that matches, not yet spent. Up to ten slow hash checks;
     * call it before opening a transaction.
     */
    public function match(User $user, #[SensitiveParameter] string $code): ?UserRecoveryCode
    {
        $normalized = self::normalize($code);

        if (preg_match(self::PATTERN, $normalized) !== 1) {
            return null;
        }

        return UserRecoveryCode::query()
            ->unused()
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get()
            ->first(static fn (UserRecoveryCode $candidate): bool => Hash::check($normalized, $candidate->code_hash));
    }

    /** False when another request spent the code first, or a new set replaced it. */
    public function spend(UserRecoveryCode $code): bool
    {
        return UserRecoveryCode::query()->unused()->whereKey($code->id)->update(['used_at' => now()]) === 1;
    }

    /** Typed by hand: case, spaces, and hyphens do not matter, and I, L, and O read as 1, 1, and 0. */
    public static function normalize(#[SensitiveParameter] string $code): string
    {
        $characters = strtr(Str::upper((string) preg_replace('/[\s-]+/', '', $code)), ['I' => '1', 'L' => '1', 'O' => '0']);

        return implode('-', str_split($characters, self::GROUP_LENGTH));
    }

    private function group(): string
    {
        $group = '';

        for ($i = 0; $i < self::GROUP_LENGTH; $i++) {
            $group .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $group;
    }
}
