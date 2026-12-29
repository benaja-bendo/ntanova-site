<?php

namespace Database\Factories;

use App\Enums\ModePublication;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\Institution;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Campus>
 */
class CampusFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'institution_id' => Institution::factory(),
            'label' => null,
            'publication' => Publication::Brouillon,
            'retired_at' => null,
        ];
    }

    public function brouillon(): static
    {
        return $this->state(['publication' => Publication::Brouillon, 'retired_at' => null]);
    }

    public function publiee(): static
    {
        return $this->state(['publication' => Publication::Publiee, 'retired_at' => null]);
    }

    public function enRelecture(): static
    {
        return $this->state(['publication_mode' => ModePublication::Relecture]);
    }

    public function retiree(): static
    {
        return $this->state(['publication' => Publication::Retiree, 'retired_at' => now()]);
    }

    public function supprimee(): static
    {
        return $this->state(['deleted_at' => now()]);
    }
}
