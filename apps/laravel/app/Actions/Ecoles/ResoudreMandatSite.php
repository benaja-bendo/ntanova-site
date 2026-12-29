<?php

namespace App\Actions\Ecoles;

use App\Enums\PermissionEcole;
use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\InterventionAdmin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Résout un site publié par son numéro public (6 chiffres) et le mandat actif
 * correspondant du compte connecté, sans exposer les UUID dans les adresses.
 */
final class ResoudreMandatSite
{
    /** @return array{0:Campus,1:SchoolMembership} */
    public function pourPermission(
        User $acteur,
        string $numero,
        PermissionEcole $permission,
        ?string $mandatSouhaite = null,
        bool $publieUniquement = true,
    ): array {
        $site = $this->site($numero, $publieUniquement);
        if ($intervention = InterventionAdmin::pourInstitution($acteur, $site->institution_id)) {
            return [$site, InterventionAdmin::mandatVirtuel($intervention)];
        }
        $requete = SchoolMembership::query()
            ->disponibles($acteur)
            ->covering($site)
            ->autorise($acteur, $permission)
            ->with(['institution', 'campus', 'fonction']);

        return [$site, $this->choisirMandat($requete, $mandatSouhaite)];
    }

    /** @return array{0:Campus,1:SchoolMembership} */
    public function pourDirection(
        User $acteur,
        string $numero,
        ?string $mandatSouhaite = null,
        bool $publieUniquement = true,
    ): array {
        $site = $this->site($numero, $publieUniquement);
        if ($intervention = InterventionAdmin::pourInstitution($acteur, $site->institution_id)) {
            return [$site, InterventionAdmin::mandatVirtuel($intervention)];
        }
        $requete = SchoolMembership::query()
            ->disponibles($acteur)
            ->covering($site)
            ->where('role', RoleEcole::Directeur)
            ->with(['institution', 'campus', 'fonction']);

        return [$site, $this->choisirMandat($requete, $mandatSouhaite)];
    }

    /** @return array{0:Campus,1:SchoolMembership} */
    public function pourEspace(
        User $acteur,
        string $numero,
        ?string $mandatSouhaite = null,
    ): array {
        $site = $this->site($numero, false);
        if ($intervention = InterventionAdmin::pourInstitution($acteur, $site->institution_id)) {
            return [$site, InterventionAdmin::mandatVirtuel($intervention)];
        }
        $requete = SchoolMembership::query()
            ->disponibles($acteur)
            ->covering($site)
            ->with(['institution', 'campus', 'fonction']);

        return [$site, $this->choisirMandat($requete, $mandatSouhaite)];
    }

    private function site(string $numero, bool $publieUniquement): Campus
    {
        $requete = $publieUniquement
            ? Campus::query()->active()->whereNotNull('public_number')
            : Campus::query()->ouvert();

        return $requete->with('institution')->where('public_number', $numero)->firstOrFail();
    }

    /** @param Builder<SchoolMembership> $requete */
    private function choisirMandat(Builder $requete, ?string $mandatSouhaite): SchoolMembership
    {
        if ($mandatSouhaite !== null && $mandatSouhaite !== '') {
            abort_unless(Str::isUuid($mandatSouhaite), 404);

            return $requete->findOrFail($mandatSouhaite);
        }

        $mandat = $requete
            ->orderByRaw("case role when 'directeur' then 0 when 'responsable_page' then 1 when 'gestionnaire_page' then 2 else 3 end")
            ->orderByRaw('case when campus_id is not null then 0 else 1 end')
            ->orderBy('id')
            ->first();

        abort_if($mandat === null, 404);

        return $mandat;
    }
}
