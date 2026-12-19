<?php

namespace Database\Factories;

use App\Models\RelayApplication;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RelayApplication> */
class RelayApplicationFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory()];
    }
}
