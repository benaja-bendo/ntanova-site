<?php

namespace Database\Factories;

use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<GovernanceCase> */
class GovernanceCaseFactory extends Factory
{
    public function definition(): array
    {
        return ['institution_id' => Institution::factory(), 'opened_by' => User::factory(), 'reason' => 'Désaccord fictif'];
    }
}
