<?php

namespace App\Actions\Ecoles;

use App\Actions\Scolarite\AccesScolaires;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\User;
use App\Support\AdressesEcole;
use Illuminate\Support\Collection;

/** Menu calculé à la demande. Chaque destination contrôle elle-même le droit et l'objet. */
final class AccesEcoles
{
    public function __construct(private readonly AccesScolaires $scolarite) {}

    /** @return Collection<string,Collection<int,array<string,mixed>>> */
    public function fonctions(User $compte): Collection
    {
        $choix = $this->scolarite->contextes($compte);
        $titres = SchoolOwnership::query()->enExercice()->where('user_id', $compte->id)->with('campus')->orderBy('id')->get();
        foreach ($titres as $titre) {
            $choix->push(['ecole' => $titre->institution_id, 'nom' => 'Promoteur', 'detail' => $this->lieu($titre->campus), 'url' => route('promoteur.voir', $titre)]);
        }
        $mandats = SchoolMembership::query()->disponibles($compte)->with(['campus', 'fonction'])->orderBy('role')->orderBy('id')->get();
        foreach ($mandats as $mandat) {
            $choix->push(['ecole' => $mandat->institution_id, 'nom' => $mandat->libelle(), 'detail' => $this->lieu($mandat->campus), 'url' => AdressesEcole::espace($mandat)]);
        }

        return $choix->groupBy('ecole');
    }

    /** @param Collection<string,Collection<int,array<string,mixed>>> $fonctions
     * @return Collection<int,Institution>
     */
    public function etablissements(Collection $fonctions, bool $pagesPubliques = false): Collection
    {
        return Institution::query()->whereKey($fonctions->keys()->all())
            ->when($pagesPubliques, fn ($query) => $query->with(['campuses' => fn ($q) => $q->publiques()->orderBy('public_number')
                ->select('institution_id', 'label', 'public_number', 'public_slug', 'city')]))
            ->orderBy('name')->orderBy('id')->get();
    }

    private function lieu(?Campus $site): string
    {
        return $site ? implode(' · ', array_unique(array_filter([$site->displayName(), $site->city]))) : 'Tout l’établissement';
    }
}
