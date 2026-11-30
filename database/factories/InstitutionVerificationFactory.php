<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\InstitutionVerificationStatus;
use App\Models\InstitutionVerification;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InstitutionVerification> */
class InstitutionVerificationFactory extends Factory
{
    public function definition(): array
    {
        $local = fake()->unique()->bothify('mhs####');

        return [
            'user_id' => User::factory(),
            'kind' => InstitutionVerification::KIND_CAMPUS_EMAIL,
            'status' => InstitutionVerificationStatus::Verified,
            'email' => "{$local}@mhs.kampus.ac.id",
            'canonical_email' => "{$local}@mhs.kampus.ac.id",
            'institution_domain' => 'kampus.ac.id',
            'verified_at' => now(),
            'verified_until' => now()->addMonthsNoOverflow(12),
        ];
    }
}
