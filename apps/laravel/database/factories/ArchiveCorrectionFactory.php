<?php

namespace Database\Factories;

use App\Models\ArchiveCorrection;
use App\Models\ArchiveGrant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ArchiveCorrection> */
class ArchiveCorrectionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'archive_grant_id' => ArchiveGrant::factory(), 'reason' => 'Précision fictive à vérifier',
        ];
    }
}
