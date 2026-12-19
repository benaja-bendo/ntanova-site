<?php

namespace App\Actions\Scolarite;

use App\Enums\PermissionEcole;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\ServicesScolaires;
use Illuminate\Support\Collection;

class PerimetreScolaire
{
    /** @return array{SchoolMembership,Campus} */
    public function exiger(User $acteur, string $id, string $siteId, PermissionEcole $droit): array
    {
        ServicesScolaires::exiger();
        $site = Campus::query()->ouvert()->sharedLock()->findOrFail($siteId);
        $mandat = SchoolMembership::query()->disponibles($acteur)->covering($site)->sharedLock()->findOrFail($id);
        if ($mandat->school_function_id) {
            SchoolFunction::query()->sharedLock()->findOrFail($mandat->school_function_id);
        }
        abort_unless(SchoolMembership::query()->autorise($acteur, $droit, $mandat)->exists(), 404);

        return [$mandat, $site];
    }

    /** @return Collection<int,Campus> */
    public function sites(User $acteur, SchoolMembership $mandat): Collection
    {
        if (! ServicesScolaires::actif()) {
            return collect();
        }

        return Campus::query()->ouvert()->where('institution_id', $mandat->institution_id)
            ->when($mandat->campus_id, fn ($q) => $q->whereKey($mandat->campus_id))
            ->orderBy('label')->get()->filter(fn ($site) => $this->droits($acteur, $mandat, $site) !== []);
    }

    /** @return list<string> */
    public function droits(User $acteur, SchoolMembership $mandat, Campus $site): array
    {
        $droits = [];
        foreach ([PermissionEcole::PreparerDossier, PermissionEcole::DeciderLien, PermissionEcole::GererDocuments] as $permission) {
            if (SchoolMembership::query()->autorise($acteur, $permission, $mandat)->covering($site)->exists()) {
                $droits[] = $permission->value;
            }
        }

        return $droits;
    }
}
