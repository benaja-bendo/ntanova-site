<?php

namespace Database\Factories;

use App\Models\AccessCase;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AccessCase> */
class AccessCaseFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'topic' => 'telephone'];
    }
}
