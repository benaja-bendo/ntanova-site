<?php

namespace App\Actions\Formations;

use App\Actions\Rubriques\ComparerRubrique;
use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\ProgramProposal;
use App\Support\Enseignement;

/**
 * Ce qu'une correction de formation ou de groupe change sur la page, sous la même forme que les rubriques.
 * Ni le motif privé ni l'échange avec l'établissement n'y entrent : l'école et l'administration lisent la même chose.
 *
 * @phpstan-import-type Texte from ComparerRubrique
 */
final class ComparerFormation
{
    /** @return array{sens:string,titres:array{avant:string,apres:string,retrait:string,vide:string},lignes:list<array{champ:string,avant:Texte,apres:Texte}>,dates:array{avant:string,apres:string}|null,notes:list<string>}|null */
    public function handle(ProgramProposal $item, Campus $site): ?array
    {
        if (! $item->payload || ! in_array($item->operation, ['corriger', 'modifier_groupe'], true)) {
            return null;
        }
        $apercu = ElementFormation::apercu($item);
        ['avant' => $garde, 'apres' => $apres] = $apercu['groupe'] ?? $apercu;
        $ouverte = in_array($item->status, [...ProgramProposal::EN_PREPARATION, ...ProgramProposal::EN_COURS], true);
        $actuel = $ouverte ? ElementFormation::enLigne($item) : null;
        $avant = $actuel ?? $garde ?? [];

        $ecrire = $item->operation === 'corriger' ? $this->formation(...) : $this->groupe(...);
        [$lus, $proposes] = [$ecrire($avant), $ecrire($apres ?? [])];
        $lignes = [];
        foreach ($proposes as $champ => $texte) {
            if ($lus[$champ] !== $texte) {
                $lignes[] = ['champ' => $champ, 'avant' => $lus[$champ], 'apres' => $texte];
            }
        }
        $jour = $item->operation === 'corriger' ? 'details_declared_on' : 'checked_on';
        $dates = ['avant' => (string) Enseignement::date($avant[$jour] ?? null), 'apres' => (string) Enseignement::date($apres[$jour] ?? null)];

        return [
            'sens' => 'changer',
            'titres' => ComparerRubrique::titres($site, $actuel !== null, 'changer'),
            'lignes' => $lignes,
            'dates' => $dates['avant'] === $dates['apres'] ? null : $dates,
            'notes' => [],
        ];
    }

    /** @param array<string,mixed> $offre
     * @return array<string,Texte>
     */
    private function formation(array $offre): array
    {
        return [
            'Nom de la formation' => $offre['title'] ?? null,
            'Niveau proposé' => Enseignement::CYCLES[$offre['cycle'] ?? ''] ?? null,
            'Domaine' => $offre['domain_name'] ?? null,
            'Diplôme' => Enseignement::DIPLOMES[$offre['diploma'] ?? ''] ?? null,
            'Série' => $offre['track'] ?? null,
            'Durée' => Enseignement::duree(new CampusProgram($offre)),
            'Quand ont lieu les cours' => array_values(array_intersect_key(Enseignement::RYTHMES, array_flip($offre['schedules'] ?? []))) ?: null,
            'Niveau d’admission' => $offre['admission_level'] ?? null,
            'Mode de sélection' => Enseignement::SELECTION[$offre['selection'] ?? ''] ?? null,
            'Diplôme délivré par' => $offre['diploma_issuer'] ?? null,
        ];
    }

    /** Un jour par ligne : une séance en moins se voit sans comparer deux listes.
     * @param  array<string,mixed>  $groupe
     * @return array<string,Texte>
     */
    private function groupe(array $groupe): array
    {
        $champs = [
            'Nom du groupe' => $groupe['title'] ?? null,
            'Date de début' => Enseignement::date($groupe['starts_on'] ?? null),
            'Date de fin' => Enseignement::date($groupe['ends_on'] ?? null),
        ];
        foreach (Enseignement::JOURS as $numero => $jour) {
            $heures = array_map(
                fn (array $s): string => str_replace(':', ' h ', $s['start']).' à '.str_replace(':', ' h ', $s['end']),
                array_values(array_filter($groupe['slots'] ?? [], fn (array $s): bool => $s['day'] === $numero)),
            );
            $champs[$jour] = count($heures) > 1 ? $heures : $heures[0] ?? null;
        }

        return $champs + ['Places' => ($groupe['full'] ?? false) ? 'Groupe complet' : 'À confirmer'];
    }
}
