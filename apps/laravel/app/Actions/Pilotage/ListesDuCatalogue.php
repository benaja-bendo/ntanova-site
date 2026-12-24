<?php

namespace App\Actions\Pilotage;

use App\Actions\Pages\NiveauDePage;
use App\Enums\NiveauPage;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Models\PageConfirmation;
use App\Models\PublicationAgreement;
use Illuminate\Database\Eloquent\Builder;

/** Les listes d'écoles que l'administration peut ouvrir : le nombre et la liste viennent toujours du même filtre. */
final class ListesDuCatalogue
{
    public const LISTES = [
        'en_ligne' => 'Pages en ligne',
        'horaires' => 'Pages sans horaires', 'prix' => 'Pages sans prix', 'position' => 'Pages absentes de la carte',
        'cycle' => 'Écoles sans niveau d’enseignement', 'confirmees' => 'Pages confirmées par l’école',
    ];

    public function __construct(private NiveauDePage $niveaux) {}

    /** Les quatre nombres de l'annuaire, chacun compté comme la liste qu'il ouvre.
     * @return array{en_ligne:int, confirmees:int, horaires:int, prix:int} */
    public function reperes(): array
    {
        $compter = fn (string $liste): int => $this->garder(Campus::query(), $liste)->count();

        return ['en_ligne' => $compter('en_ligne'), 'confirmees' => $compter('confirmees'), 'horaires' => $compter('horaires'), 'prix' => $compter('prix')];
    }

    /**
     * @param  Builder<Campus>  $sites
     * @return Builder<Campus>
     */
    public function garder(Builder $sites, string $liste): Builder
    {
        // Un brouillon peut manquer de tout : seules les pages en ligne comptent, sauf pour le niveau, utile avant.
        $liste === 'cycle' ? $sites->active() : $sites->publiques()->ouvert();

        return $this->selon($sites, $liste);
    }

    /** Cette école est-elle concernée ? La même règle que la liste, même avant sa première publication. */
    public function manque(Campus $site, string $liste): bool
    {
        return $this->selon(Campus::query()->whereKey($site->id), $liste, $site)->exists();
    }

    /**
     * @param  Builder<Campus>  $sites
     * @return Builder<Campus>
     */
    private function selon(Builder $sites, string $liste, ?Campus $seul = null): Builder
    {
        return match ($liste) {
            'en_ligne' => $sites,
            'horaires' => $sites->whereJsonLength('shifts', 0)->whereDoesntHave('programs', fn (Builder $q) => $q->whereIn('id', $this->avecGroupeHoraire())),
            'prix' => $sites->whereDoesntHave('fees', fn (Builder $q) => $q->whereIn('id', CampusFee::query()->actifs()->select('campus_fees.id')))
                ->whereNotIn('campuses.id', $this->prixAccordes($seul)),
            'position' => $sites->where(fn (Builder $q) => $q->whereNull('latitude')->orWhereNull('longitude')),
            'cycle' => $sites->whereDoesntHave('cycles', fn (Builder $q) => $q->whereNull('retired_at')),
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
     * @return list<string> */
    private function prixAccordes(?Campus $seul): array
    {
        return array_values(PublicationAgreement::query()->affiches()->where('section', RubriquePublique::Frais)->when($seul, fn ($q) => $q->where('campus_id', $seul?->id))->get()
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
