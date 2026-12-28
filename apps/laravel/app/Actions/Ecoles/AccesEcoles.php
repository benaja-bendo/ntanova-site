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

    /**
     * L'adresse de chaque espace se calcule une par une : sans `$adresses`, une page qui ne les montre pas s'en passe.
     *
     * @return Collection<string,Collection<int,array<string,mixed>>>
     */
    public function fonctions(User $compte, bool $adresses = true): Collection
    {
        $choix = $this->scolarite->contextes($compte);
        $titres = SchoolOwnership::query()->enExercice()->where('user_id', $compte->id)->with('campus')->orderBy('id')->get();
        foreach ($titres as $titre) {
            $choix->push(['ecole' => $titre->institution_id, 'nom' => 'Promoteur', 'detail' => $titre->campus?->nomEtVille($titres->pluck('campus')) ?? 'Tout l’établissement', 'url' => route('promoteur.voir', $titre)]);
        }
        $mandats = SchoolMembership::query()->disponibles($compte)->with(['campus', 'fonction'])->orderBy('role')->orderBy('id')->get();
        foreach ($mandats as $mandat) {
            $choix->push(['ecole' => $mandat->institution_id, 'nom' => $mandat->libelle(), 'detail' => $mandat->campus?->nomEtVille($mandats->pluck('campus')) ?? 'Tout l’établissement', 'url' => $adresses ? AdressesEcole::espace($mandat) : null]);
        }

        return $choix->groupBy('ecole');
    }

    /**
     * Les lieux où la personne garde un rôle, mais dont l'espace privé est fermé : plus personne n'y entre.
     *
     * @return Collection<int,Campus>
     */
    public function fermees(User $compte): Collection
    {
        $lieux = SchoolMembership::query()->open()->where('user_id', $compte->id)->pluck('campus_id')
            ->merge(SchoolOwnership::query()->whereNotNull('accepted_at')->whereNull('revoked_at')->where('user_id', $compte->id)->pluck('campus_id'))->filter()->unique();

        return Campus::query()->whereKey($lieux->all())->where('private_status', '!=', 'ouvert')->whereHas('institution')->with('institution')->orderBy('id')->get();
    }

    /** @param Collection<string,Collection<int,array<string,mixed>>> $fonctions
     * @return Collection<int,Institution>
     */
    public function etablissements(Collection $fonctions, bool $pagesPubliques = false): Collection
    {
        return Institution::query()->whereKey($fonctions->keys()->all())
            ->when($pagesPubliques, fn ($query) => $query->with(['campuses' => fn ($q) => $q->publiques()->orderBy('public_number')
                ->select('institution_id', 'label', 'public_number', 'public_slug', 'city', 'neighbourhood', 'district')]))
            ->orderBy('name')->orderBy('id')->get();
    }
}
