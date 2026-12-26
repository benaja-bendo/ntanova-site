<?php

namespace App\Actions\Ecoles;

use App\Models\Campus;
use App\Models\SchoolReport;
use App\Models\SchoolReportPhoto;
use Illuminate\Support\Collection;

/**
 * Ce qui cloche dans un relevé, en phrases courtes : les mêmes dans la liste et sur l'écran d'un relevé.
 *
 * @phpstan-import-type Releve from LireReleve
 */
final class AlertesReleve
{
    /** Le même seuil que dans l'application des relais, qui conseille alors de reprendre la position. */
    public const METRES_PRECIS = 50;

    /** Sans eux, la fiche d'une école reste creuse. Le reste se lit avec les faits. */
    public const ATTENDUS = ['type', 'niveaux', 'repère', 'date de visite'];

    public function __construct(private LireReleve $lire) {}

    /**
     * Une page de la liste : le nombre de lectures ne dépend pas du nombre de relevés.
     *
     * @param  Collection<int, SchoolReport>  $items
     * @return array<string, array{lieu:?string, visite:?string, alertes:list<string>}>
     */
    public function pour(Collection $items): array
    {
        $this->lire->precharger($items);

        return $items->mapWithKeys(function (SchoolReport $item): array {
            $releve = $item->origin === 'relais' ? $this->lire->handle($item) : null;
            $proche = $releve ? $this->lire->ecoleProche($item, $releve) : null;

            return [$item->id => [
                'lieu' => implode(', ', array_filter([$item->district, $item->city])) ?: ($proche && $proche['metres'] <= LireReleve::METRES_VILLE && $proche['site']->city ? 'Vers '.$proche['site']->city : null),
                'visite' => $releve['visite'] ?? null ? $releve['visite']->timezone('Africa/Brazzaville')->toDateString() : null,
                'alertes' => $releve ? self::phrases($item, $releve, $proche) : [],
            ]];
        })->all();
    }

    /**
     * @param  Releve  $releve
     * @param  array{site:Campus,metres:float}|null  $proche
     * @return list<string>
     */
    public static function phrases(SchoolReport $item, array $releve, ?array $proche): array
    {
        $vides = array_values(array_intersect(self::ATTENDUS, $releve['manques']));

        return array_values(array_filter([
            match (true) {
                $releve['position'] === null => 'Aucune position',
                $releve['precision'] === null => 'Position sans précision connue',
                $releve['precision'] > self::METRES_PRECIS => 'Position imprécise : à '.round($releve['precision']).' m près',
                default => null,
            },
            $proche && $proche['metres'] < ReconnaitreEcole::METRES ? 'Une école connue à '.LireReleve::distance($proche['metres']).' : '.$proche['site']->institution->name : null,
            match (true) {
                // Une correction n'est pas une visite : ses photos sont celles du relevé qu'elle reprend.
                $releve['visite_type'] === 'correction' => null,
                $item->photos->isEmpty() => 'Aucune photo',
                ! $item->photos->contains(fn (SchoolReportPhoto $photo): bool => $photo->role === 'signboard') => 'Pas de photo de l’enseigne',
                default => null,
            },
            $vides ? 'Non relevé : '.implode(', ', $vides) : null,
        ]));
    }
}
