<?php

namespace Database\Factories;

use App\Models\AcademicDocument;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AcademicDocument> */
class AcademicDocumentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'enrollment_id' => Enrollment::factory(), 'title' => 'Attestation fictive', 'body' => 'Document réservé au bénéficiaire.', 'approved_at' => now(), 'approved_by' => User::factory(),
        ];
    }
}
