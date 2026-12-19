<?php

namespace Database\Factories;

use App\Models\AcademicLink;
use App\Models\Enrollment;
use App\Models\FamilyAuthorization;
use App\Models\SchoolMembership;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<FamilyAuthorization> */
class FamilyAuthorizationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'academic_link_id' => function () {
                $inscription = Enrollment::factory()->create();
                $direction = SchoolMembership::factory()->directeurDuSite($inscription->campus)->create();

                return AcademicLink::factory()->verifie($inscription, $direction)->create(['kind' => 'famille'])->id;
            },
            'enrollment_id' => fn ($attrs) => AcademicLink::findOrFail($attrs['academic_link_id'])->enrollment_id,
            'user_id' => fn ($attrs) => AcademicLink::findOrFail($attrs['academic_link_id'])->user_id,
            'membership_id' => fn ($attrs) => AcademicLink::findOrFail($attrs['academic_link_id'])->membership_id,
            'verified_by' => fn ($attrs) => AcademicLink::findOrFail($attrs['academic_link_id'])->verified_by,
            'method' => 'dossier_presence', 'permissions' => ['resultats'], 'starts_at' => now()->subDay(),
            'review_at' => now()->addWeek(), 'ends_at' => now()->addMonth(),
        ];
    }
}
