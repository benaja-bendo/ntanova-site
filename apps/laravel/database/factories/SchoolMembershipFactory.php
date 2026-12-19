<?php

namespace Database\Factories;

use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Par défaut : un directeur actif de tout un établissement.
 *
 * @extends Factory<SchoolMembership>
 */
class SchoolMembershipFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'institution_id' => Institution::factory(),
            'campus_id' => null,
            'role' => RoleEcole::Directeur,
            'status' => StatutMandat::Actif,
            'granted_by' => null,
            'granted_at' => now(),
            'status_changed_at' => now(),
            'revoked_at' => null,
        ];
    }

    public function directeurEtablissement(?Institution $institution = null): static
    {
        $state = ['campus_id' => null, 'role' => RoleEcole::Directeur];

        if ($institution !== null) {
            $state['institution_id'] = $institution->getKey();
        }

        return $this->state($state);
    }

    public function directeurDuSite(?Campus $campus = null): static
    {
        return $this->pourSite(RoleEcole::Directeur, $campus);
    }

    public function gestionnaire(?Campus $campus = null): static
    {
        return $this->pourSite(RoleEcole::GestionnaireDePage, $campus);
    }

    public function suspendu(): static
    {
        return $this->state(['status' => StatutMandat::Suspendu, 'revoked_at' => null]);
    }

    public function retire(): static
    {
        return $this->state(['status' => StatutMandat::Retire, 'revoked_at' => now()]);
    }

    private function pourSite(RoleEcole $role, ?Campus $campus): static
    {
        return $this->state(function () use ($role, $campus) {
            $campus ??= Campus::factory()->create();

            return [
                'institution_id' => $campus->institution_id,
                'campus_id' => $campus->getKey(),
                'role' => $role,
            ];
        });
    }
}
