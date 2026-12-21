<?php

namespace Database\Factories;

use App\Models\Campus;
use App\Models\CampusMedia;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CampusMedia> */
class CampusMediaFactory extends Factory
{
    public function definition(): array
    {
        return [
            'campus_id' => Campus::factory()->publiee(), 'kind' => 'cover', 'source' => 'ecole',
            'storage_path' => 'annuaire/exemple.webp', 'width' => 480, 'height' => 320,
        ];
    }
}
