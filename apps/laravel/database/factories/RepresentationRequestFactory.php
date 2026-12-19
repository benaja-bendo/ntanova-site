<?php

namespace Database\Factories;

use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\RepresentationRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RepresentationRequest> */
class RepresentationRequestFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'campus_id' => Campus::factory(), 'role' => RoleEcole::GestionnaireDePage, 'dialogue' => []];
    }
}
