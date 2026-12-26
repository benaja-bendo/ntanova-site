<?php

namespace App\Actions\Acces;

use App\Actions\Recherche\TexteRecherche;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** Retrouver une personne par son nom, son adresse ou son école. */
final class ChercherPersonnes
{
    public const FILTRES = ['ecole' => 'Dans une école', 'relais' => 'Relais', 'equipe' => 'Équipe NTanova', 'abus' => 'Messages signalés'];

    /** @return LengthAwarePaginator<int, User> */
    public function handle(string $texte, ?string $filtre): LengthAwarePaginator
    {
        return User::query()
            ->with([
                'roles:id,name',
                'schoolMemberships' => fn ($q) => $q->ouvrentUnCompte()->with(['institution:id,name', 'institution.campuses:'.Campus::COLONNES_DU_NOM, 'campus:'.Campus::COLONNES_DU_NOM, 'fonction']),
            ])
            ->withExists(['promotions as promoteur' => fn ($q) => $q->whereNull('revoked_at')])
            ->addSelect(['abus' => $this->abus()->selectRaw('count(*)')])
            ->tap(fn (Builder $q) => $this->mots($q, $texte))
            ->when($filtre === 'ecole', fn ($q) => $q->whereHas('schoolMemberships', fn ($m) => $m->ouvrentUnCompte()))
            ->when($filtre === 'relais', fn ($q) => $q->whereHas('roles', fn ($r) => $r->where('name', Role::Relais->value)))
            ->when($filtre === 'equipe', fn ($q) => $q->whereHas('roles', fn ($r) => $r->where('name', '!=', Role::Relais->value)))
            ->when($filtre === 'abus', fn ($q) => $q->where(fn ($c) => $c->whereNotNull('dialogue_blocked_at')->orWhereExists($this->abus()->selectRaw('1'))))
            ->when($texte !== '', fn ($q) => $q->orderByRaw('lower(name)'), fn ($q) => $q->orderByDesc('created_at'))->orderBy('id')
            ->paginate(20);
    }

    /**
     * Chaque mot doit se trouver quelque part : le nom, l'adresse, ou une école où la personne a un accès.
     *
     * @param  Builder<User>  $requete
     */
    private function mots(Builder $requete, string $texte): void
    {
        foreach (preg_split('/\s+/u', trim($texte), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $mot) {
            $terme = TexteRecherche::normaliser($mot);
            $contient = fn (string $colonne): string => 'strpos('.TexteRecherche::sql($colonne).', ?) > 0';
            $requete->where(function (Builder $choix) use ($mot, $terme, $contient): void {
                $choix->whereRaw('strpos(lower(users.email), ?) > 0', [Str::lower($mot)]);
                if ($terme === '') {
                    return;
                }
                $choix->orWhereRaw($contient('users.name'), [$terme]);
                foreach (['schoolMemberships', 'promotions'] as $lien) {
                    $choix->orWhereHas($lien, fn ($q) => $q->whereNull('revoked_at')->whereHas('institution', fn ($e) => $e->whereRaw($contient('name'), [$terme])));
                }
            });
        }
    }

    /** @return Builder<SchoolEnquiry> */
    private function abus(): Builder
    {
        return SchoolEnquiry::query()->whereColumn('school_enquiries.user_id', 'users.id')->whereNotNull('abuse_reported_at');
    }
}
