<?php

namespace App\Actions\Pages;

use App\Actions\Rubriques\ComparerRubrique;
use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;

/** Les horaires en ligne qu'une demande remplacerait, et rien d'autre sur la page. */
final class ElementHoraires
{
    public function conflit(PageProposal $item, Campus $site): ?ConflitElement
    {
        $actuel = PageProposal::ranger($site->shifts);
        $nom = 'Horaires';
        if ($item->shifts_before !== null) {
            return ConflitElement::entre($nom, ['shifts' => PageProposal::ranger($item->shifts_before)], ['shifts' => $actuel],
                fn (): string => PageProposal::libelle($actuel));
        }

        return $this->publiesDepuis($item) ? new ConflitElement($nom, PageProposal::libelle($actuel)) : null;
    }

    /** Ce que lisent l'école et NTanova avant de décider, dans la forme attendue par <x-comparaison>.
     * @return array{sens:string,titres:array{avant:string,apres:string,retrait:string,vide:string},lignes:list<array{champ:string,avant:?string,apres:string}>,dates:null,notes:list<string>}
     */
    public function comparer(PageProposal $item, Campus $site): array
    {
        $ouverte = ! $item->exists || in_array($item->status, PageProposal::EN_COURS, true);
        $avant = $ouverte ? $site->shifts : $item->shifts_before;
        $sens = match ($avant) {
            null => 'inconnu',
            [] => 'ajouter',
            default => 'changer',
        };

        return [
            'sens' => $sens,
            'titres' => ComparerRubrique::titres($site, $ouverte, $sens),
            'lignes' => [['champ' => 'Horaires', 'avant' => $avant ? PageProposal::libelle($avant) : null, 'apres' => PageProposal::libelle($item->shifts)]],
            'dates' => null,
            'notes' => [],
        ];
    }

    /** Demande envoyée avant que la valeur en ligne soit gardée : une publication d'horaires depuis suffit à l'opposer. */
    private function publiesDepuis(PageProposal $item): bool
    {
        return PageProposal::query()->where('campus_id', $item->campus_id)->whereKeyNot($item->id)
            ->whereIn('status', [...PageProposal::A_VERIFIER, 'constatee'])->where('base_version', '>=', $item->base_version)->exists()
            || CampusSectionProposal::query()->where('campus_id', $item->campus_id)->where('section', 'enseignement')
                ->whereNotNull('published_at')->where('base_version', '>=', $item->base_version)->get()
                ->contains(fn (CampusSectionProposal $autre): bool => ContenuRubrique::porteHoraires($autre->payload));
    }
}
