<?php

namespace App\Actions\Pilotage;

use App\Actions\Pages\NiveauDePage;
use App\Enums\NiveauPage;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusMedia;
use App\Models\CampusProgram;
use App\Models\PageConfirmation;
use App\Models\PublicationAgreement;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use Illuminate\Database\Eloquent\Builder;

/** Les listes d'écoles que l'administration peut ouvrir : le nombre et la liste viennent toujours du même filtre. */
final class ListesDuCatalogue
{
    public const LISTES = [
        'en_ligne' => 'Pages en ligne',
        'horaires' => 'Pages en ligne sans horaires', 'prix' => 'Pages en ligne sans prix', 'position' => 'Pages en ligne absentes de la carte',
        'utiles' => 'Pages en ligne avec des horaires et un prix', 'a_completer' => 'Pages en ligne sans horaires ou sans prix', 'questions' => 'Écoles qui doivent encore répondre à une famille',
        'cycle' => 'Écoles sans niveau d’enseignement', 'confirmees' => 'Pages confirmées par l’école', 'compte' => 'Écoles sans compte',
    ];

    /** Les filtres de l'écran « Écoles » : leur mot court, et ce qu'ils mettent dans l'adresse. */
    public const FILTRES = [
        'en_ligne' => ['En ligne', ['liste' => 'en_ligne']], 'brouillon' => ['Brouillons', ['statut' => 'brouillon']],
        'horaires' => ['Sans horaires', ['liste' => 'horaires']], 'compte' => ['Sans compte', ['liste' => 'compte']],
    ];

    /** Utiles de temps en temps : ils restent repliés. */
    public const FILTRES_RARES = [
        'prix' => ['Sans prix', ['liste' => 'prix']], 'position' => ['Absentes de la carte', ['liste' => 'position']], 'cycle' => ['Sans niveau', ['liste' => 'cycle']],
        'confirmees' => ['Confirmées par l’école', ['liste' => 'confirmees']], 'retiree' => ['Retirées', ['statut' => 'retiree']],
    ];

    /** Ce que ces listes cherchent, et que « Il manque » ne dit pas ailleurs. */
    public const CHERCHE = ['position' => 'position sur la carte', 'cycle' => 'niveau d’enseignement', 'compte' => 'compte', 'questions' => 'réponse à une famille'];

    public function __construct(private NiveauDePage $niveaux) {}

    /** Le nombre de lieux de cette liste, compté comme elle. */
    public function compter(string $liste): int
    {
        return $this->garder(Campus::query(), $liste)->count();
    }

    /**
     * @param  Builder<Campus>  $sites
     * @return Builder<Campus>
     */
    public function garder(Builder $sites, string $liste): Builder
    {
        // Un brouillon peut manquer de tout : seules les pages en ligne comptent, sauf pour le niveau et le compte, utiles avant.
        // Une école répond encore aux familles quand sa page n'est plus en ligne.
        match ($liste) {
            'cycle', 'compte' => $sites->active(),
            'questions' => $sites->ouvert(),
            default => $sites->publiques()->ouvert(),
        };

        return $this->selon($sites, $liste);
    }

    /**
     * Parmi ces écoles, lesquelles sont concernées ? La même règle que la liste, même avant une première publication.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function parmi(array $ids, string $liste): array
    {
        return array_values($this->selon(Campus::query()->whereKey($ids), $liste, $ids)->pluck('campuses.id')->all());
    }

    /**
     * @param  Builder<Campus>  $sites
     * @param  list<string>|null  $ids  Toutes les écoles, sans précision.
     * @return Builder<Campus>
     */
    private function selon(Builder $sites, string $liste, ?array $ids = null): Builder
    {
        return match ($liste) {
            'en_ligne' => $sites,
            'horaires' => $sites->whereJsonLength('shifts', 0)->whereDoesntHave('programs', fn (Builder $q) => $q->whereIn('id', $this->avecGroupeHoraire())),
            'prix' => $sites->whereDoesntHave('fees', fn (Builder $q) => $q->whereIn('id', CampusFee::query()->actifs()->select('campus_fees.id')))
                ->whereNotIn('campuses.id', $this->prixAccordes($ids)),
            'a_completer' => $sites->where(fn (Builder $q) => $q->where(fn (Builder $r) => $this->selon($r, 'horaires', $ids))->orWhere(fn (Builder $r) => $this->selon($r, 'prix', $ids))),
            'utiles' => $sites->whereNotIn('campuses.id', $this->selon(Campus::query(), 'a_completer', $ids)->select('campuses.id')),
            // La même règle que l'accueil de l'école : une famille qui écrit de nouveau attend aussi. Ni le sujet, ni la date, ni le nombre de questions.
            'questions' => $sites->whereIn('campuses.id', SchoolEnquiry::query()->aTraiterParEcole()->select('campus_id')),
            'position' => $sites->where(fn (Builder $q) => $q->whereNull('latitude')->orWhereNull('longitude')),
            'cycle' => $sites->whereDoesntHave('cycles', fn (Builder $q) => $q->whereNull('retired_at')),
            'compte' => $sites->whereNotExists(SchoolMembership::query()->ouvrentUnCompte()->couvrantLeSiteLu()),
            'photo' => $sites->whereDoesntHave('media', fn (Builder $q) => $q->whereIn('id', CampusMedia::query()->visibles()->whereIn('kind', CampusMedia::EN_TETE)->select('campus_media.id'))),
            'confirmees' => $sites->whereIn('campuses.id', $this->confirmees()),
            default => throw new \LogicException('Liste inconnue : '.$liste),
        };
    }

    /** @return Builder<CampusProgram> */
    private function avecGroupeHoraire(): Builder
    {
        return CampusProgram::query()->actifs()->select('campus_programs.id')
            ->whereRaw("exists (select 1 from jsonb_array_elements(campus_programs.sessions) groupe where jsonb_array_length(coalesce(nullif(groupe->'slots', 'null'::jsonb), '[]'::jsonb)) > 0)");
    }

    /** La grille d'un accord est chiffrée : sa date de fin ne se lit qu'ici, en une seule lecture.
     * @param  list<string>|null  $ids
     * @return list<string> */
    private function prixAccordes(?array $ids): array
    {
        return array_values(PublicationAgreement::query()->affiches()->where('section', RubriquePublique::Frais)->when($ids !== null, fn ($q) => $q->whereIn('campus_id', $ids ?? []))->get()
            ->reject(fn (PublicationAgreement $accord): bool => $accord->expire())->pluck('campus_id')->all());
    }

    /** Le même calcul que la pastille de la page publique. Sans oui enregistré, une page ne peut pas être confirmée.
     * @return list<string> */
    private function confirmees(): array
    {
        $sites = Campus::query()->publiques()->ouvert()->whereIn('id', PageConfirmation::query()->whereNull('closed_at')->select('campus_id'))->get(['id']);
        $atteints = array_filter($this->niveaux->pour($sites), fn ($atteint): bool => $atteint->niveau->rang() >= NiveauPage::Verifiee->rang());

        return array_keys($atteints);
    }
}
