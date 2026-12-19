<?php

namespace Database\Factories;

use App\Models\AcademicLink;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AcademicLink> */
class AcademicLinkFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(), 'campus_id' => Campus::factory(), 'reference' => 'ETU-000001', 'school_year' => now()->year.'-'.now()->addYear()->year,
            'request_key' => fn ($attrs) => AcademicLink::cle($attrs['reference']), 'dialogue' => [],
        ];
    }

    public function verifie(Enrollment $inscription, SchoolMembership $mandat): static
    {
        return $this->state(fn () => ['enrollment_id' => $inscription->id, 'campus_id' => $inscription->campus_id, 'school_year' => $inscription->school_year,
            'reference' => $inscription->dossier->reference, 'status' => 'actif', 'verified_at' => now(), 'accepted_at' => now(),
            'verified_by' => $mandat->user_id, 'membership_id' => $mandat->id, 'method' => 'dossier_presence']);
    }
}
