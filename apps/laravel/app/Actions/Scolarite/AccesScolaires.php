<?php

namespace App\Actions\Scolarite;

use App\Models\AcademicLink;
use App\Models\User;
use App\Support\ServicesScolaires;
use Illuminate\Support\Collection;

class AccesScolaires
{
    /** @return Collection<int,array<string,mixed>> */
    public function contextes(User $compte, ?string $ecole = null, bool $historique = false): Collection
    {
        $choix = collect();
        if (! ServicesScolaires::actif()) {
            return $choix;
        }
        foreach (['etudiant' => 'Étudiant', 'famille' => 'Représentant'] as $role => $nom) {
            if (! ServicesScolaires::actif($role)) {
                continue;
            }
            $liens = AcademicLink::query()->when($historique, fn ($q) => $q->where('user_id', $compte->id)->where('kind', $role)
                ->whereIn('status', AcademicLink::OUVERTS), fn ($q) => $q->courants($compte, $role))
                ->whereHas('campus', fn ($q) => $q->whereHas('institution')->when($ecole, fn ($q) => $q->where('institution_id', $ecole)))
                ->with(['campus', 'inscription.groupe'])->orderBy('id')->get();
            foreach ($liens as $lien) {
                $choix->push(['ecole' => $lien->campus->institution_id, 'nom' => $nom,
                    'detail' => $lien->campus->displayName().' · '.($lien->inscription?->groupe->libelle() ?? $lien->school_year),
                    'url' => $historique ? route('scolarite.demandes') : route('scolarite.'.$role, $lien)]);
            }
        }

        return $choix;
    }

    /** @return Collection<int,AcademicLink> */
    public function aRetirer(User $compte, string $ecole): Collection
    {
        if (! ServicesScolaires::actif()) {
            return collect();
        }

        return AcademicLink::query()->where('user_id', $compte->id)->whereIn('status', AcademicLink::OUVERTS)
            ->whereHas('campus', fn ($q) => $q->withTrashed()->where('institution_id', $ecole))
            ->orderBy('id')->lockForUpdate()->get();
    }

    /** @param Collection<int,mixed> $liens */
    public function fermer(User $compte, Collection $liens): void
    {
        foreach ($liens as $lien) {
            $lien->retirer($compte);
        }
    }
}
