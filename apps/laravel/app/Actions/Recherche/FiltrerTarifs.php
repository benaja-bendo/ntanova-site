<?php

namespace App\Actions\Recherche;

use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Models\PublicationAgreement;
use Illuminate\Database\Eloquent\Builder;

/** Seul le minimum mensuel connu est comparé. Jamais de division d'un montant annuel. */
final class FiltrerTarifs
{
    /** La grille d'un accord reste chiffrée, même pour la recherche. Un seul passage sur les sites admissibles.
     * @param  Builder<Campus>  $sites
     * @return array<string,array<string,int>>
     */
    public function autorises(Builder $sites, Criteres $criteres): array
    {
        if (! $criteres->choix('frais') && ! $criteres->texte->classe) {
            return [];
        }
        $accords = [];
        $cycles = $criteres->cycles();
        foreach (PublicationAgreement::query()->affiches()->where('section', RubriquePublique::Frais)
            ->whereIn('campus_id', (clone $sites)->select('campuses.id'))->cursor() as $accord) {
            if (! $accord->intact() || $accord->expire()) {
                continue;
            }
            foreach ($accord->payload['tarifs'] as $tarif) {
                if ($classe = $criteres->texte->classe) {
                    if ($tarif['cycle'] !== 'primaire' || str_replace(' ', '', TexteRecherche::normaliser($tarif['classe'] ?? '')) !== $classe) {
                        continue;
                    }
                    if (! $criteres->choix('frais')) {
                        $accords['*'][$accord->campus_id] = 0;

                        continue;
                    }
                }
                if ($tarif['periode'] !== 'mois' || ($cycles && ! in_array($tarif['cycle'], $cycles, true))) {
                    continue;
                }
                foreach ([$tarif['cycle'], '*'] as $cycle) {
                    $accords[$cycle][$accord->campus_id] = min((int) $tarif['montant'], $accords[$cycle][$accord->campus_id] ?? PHP_INT_MAX);
                }
            }
        }

        return $accords;
    }

    /** Le tarif se teste avant de choisir la première formation du catalogue.
     * @param  Builder<Campus>|Builder<CampusProgram>  $candidats
     * @param  array<string,array<string,int>>  $accords
     */
    public function appliquer(Builder $candidats, Criteres $criteres, array $accords, bool $offre = false): void
    {
        if (! $criteres->choix('frais')) {
            return;
        }
        $tranches = array_intersect($criteres->choix('frais'), array_keys(Criteres::FRAIS));
        $grille = CampusFee::query()->actifs()->whereColumn('campus_fees.campus_id', 'campuses.id')
            ->where('period', 'mois')->selectRaw('min(minimum)');
        if ($cycles = $criteres->cycles()) {
            $grille->whereIn('campus_fees.cycle', $cycles);
        }
        if ($classe = $criteres->texte->classe) {
            $grille->whereRaw("lower(replace(level_label,' ','')) = ?", [$classe]);
        }
        if ($offre) {
            $grille->whereColumn('campus_fees.cycle', 'campus_programs.cycle')
                ->where(fn ($q) => $q->whereNull('program_id')->orWhereColumn('program_id', 'campus_programs.id'));
        }
        $candidats->where(function (Builder $frais) use ($grille, $tranches, $accords, $offre): void {
            $frais->whereRaw('false');
            foreach ($tranches as $tranche) {
                [$min,$max] = explode('-', $tranche);
                $plafond = $max !== '' ? (int) $max : PHP_INT_MAX;
                $frais->orWhereRaw('('.$grille->toSql().') between ? and ?', [...$grille->getBindings(), (int) $min, $plafond - 1]);
                foreach ($accords as $cycle => $prix) {
                    if ($offre === ($cycle === '*')) {
                        continue;
                    }
                    $ids = array_keys(array_filter($prix, fn ($n) => $n >= (int) $min && $n < $plafond));
                    if ($ids) {
                        $frais->orWhere(function (Builder $q) use ($offre, $cycle, $ids): void {
                            $q->whereIn('campuses.id', $ids);
                            if ($offre) {
                                $q->where('campus_programs.cycle', $cycle);
                            }
                        });
                    }
                }
            }
        });
    }
}
