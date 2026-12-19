<?php

namespace Database\Factories;

use App\Models\Institution;
use App\Models\SchoolOwnership;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SchoolOwnership> */
class SchoolOwnershipFactory extends Factory
{
    public function definition(): array
    {
        return ['institution_id' => Institution::factory(), 'user_id' => User::factory(), 'verified_by' => User::factory(), 'verified_on' => today(),
            'verification_channel' => 'ecrit', 'evidence' => 'Vérification fictive', 'accepted_at' => now()];
    }
}
