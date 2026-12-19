<?php

namespace Database\Factories;

use App\Enums\CanalVerification;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Par défaut : l'invitation en attente d'un gestionnaire de page sur un site, faite par un compte quelconque.
 *
 * @extends Factory<SchoolInvitation>
 */
class SchoolInvitationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email' => fake()->unique()->safeEmail(),
            'role' => RoleEcole::GestionnaireDePage,
            'institution_id' => Institution::factory(),
            'campus_id' => null,
            'status' => StatutInvitation::EnAttente,
            'invited_by' => User::factory(),
            'expires_at' => now()->addDays(SchoolInvitation::VALIDITE_EN_JOURS),
        ];
    }

    /**
     * Un gestionnaire de page sur ce site (créé au besoin), établissement du site compris.
     */
    public function gestionnaire(?Campus $campus = null): static
    {
        return $this->state(function () use ($campus) {
            $campus ??= Campus::factory()->publiee()->create();

            return [
                'role' => RoleEcole::GestionnaireDePage,
                'institution_id' => $campus->institution_id,
                'campus_id' => $campus->getKey(),
                'verification_channel' => null,
                'verified_on' => null,
                'verification_note' => null,
            ];
        });
    }

    /**
     * Un directeur de tout l'établissement, vérifié auprès de l'école.
     */
    public function directeurEtablissement(?Institution $institution = null): static
    {
        return $this->state(fn () => [
            'role' => RoleEcole::Directeur,
            'institution_id' => ($institution ?? Institution::factory()->create())->getKey(),
            'campus_id' => null,
        ])->verifiee();
    }

    /**
     * Un directeur limité à un site, vérifié auprès de l'école.
     */
    public function directeurDuSite(?Campus $campus = null): static
    {
        return $this->state(function () use ($campus) {
            $campus ??= Campus::factory()->publiee()->create();

            return [
                'role' => RoleEcole::Directeur,
                'institution_id' => $campus->institution_id,
                'campus_id' => $campus->getKey(),
            ];
        })->verifiee();
    }

    public function verifiee(): static
    {
        return $this->state([
            'verification_channel' => CanalVerification::Appel,
            'verified_on' => today()->subDay()->toDateString(),
            'verification_note' => 'Désignation confirmée par la direction de l’école.',
        ]);
    }

    public function pour(string $email): static
    {
        return $this->state(['email' => $email]);
    }

    public function parUnDirecteur(User $directeur): static
    {
        return $this->state(['invited_by' => $directeur->getKey()]);
    }

    public function echue(): static
    {
        return $this->state(['expires_at' => now()->subMinute()]);
    }

    public function expiree(): static
    {
        return $this->state(['status' => StatutInvitation::Expiree, 'expires_at' => now()->subDay()]);
    }

    public function annulee(): static
    {
        return $this->state(['status' => StatutInvitation::Annulee, 'cancelled_at' => now()]);
    }

    public function acceptee(?User $compte = null): static
    {
        return $this->state(function (array $attributes) use ($compte) {
            $compte ??= User::factory()->create();

            return [
                'status' => StatutInvitation::Acceptee,
                'email' => $compte->email,
                'accepted_at' => now(),
                'accepted_by' => $compte->getKey(),
                'membership_id' => SchoolMembership::factory()->create([
                    'user_id' => $compte->getKey(),
                    'institution_id' => $attributes['institution_id'],
                    'campus_id' => $attributes['campus_id'],
                    'role' => $attributes['role'],
                ])->getKey(),
            ];
        });
    }
}
