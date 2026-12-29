<?php

namespace App\Actions\Recherche;

use App\Enums\NiveauPage;
use App\Models\Campus;
use App\Support\Enseignement;
use Illuminate\Support\Str;

/** Projection explicite, commune à la liste et à la carte. */
final class ResultatPublic
{
    /** @return array<string,mixed> */
    public static function presenter(Campus $site, Criteres $criteres): array
    {
        $url = $site->adressePublique().'/';
        $localite = implode(' · ', array_unique(array_filter([$site->label, $site->neighbourhood, $site->district, $site->city ?: $site->department])));
        $cycles = array_intersect_key(Enseignement::CYCLES, array_flip($site->cycles->pluck('cycle')->all()));
        $correspondances = array_intersect_key($cycles, array_flip($criteres->cycles()));
        $cyclePrecis = count($correspondances) === 1 ? array_key_first($correspondances) : null;
        $lien = $url;
        if ($criteres->texte->classe) {
            $lien .= '?classe=primaire-'.$criteres->texte->classe;
        } elseif ($site->getAttribute('cours')) {
            $lien .= '?formation='.$site->getAttribute('code_cours').($site->getAttribute('groupe') ? '&groupe='.$site->getAttribute('groupe') : '');
        } elseif ($cyclePrecis) {
            $lien .= '?classe='.$cyclePrecis;
        }

        // Le dessin suit ce que la ligne montre : la classe, le cours trouvé, le niveau cherché, sinon tout le site.
        $embleme = self::embleme(match (true) {
            (bool) $criteres->texte->classe => ['primaire'],
            (bool) $site->getAttribute('cycle_cours') => [$site->getAttribute('cycle_cours')],
            default => array_keys($correspondances ?: $cycles),
        });
        $logo = $site->getAttribute('logo') ? route('annuaire.media', [$site->public_number, $site->getAttribute('logo'), 'apercu'], false) : null;

        return compact('url', 'localite', 'cycles', 'cyclePrecis', 'lien', 'embleme', 'logo');
    }

    /**
     * Le dessin d’une ligne sans logo. Un groupe scolaire qui a aussi un lycée technique reste une école ; sans niveau
     * connu, rien ne dit que c’en est une.
     *
     * @param  list<string>  $cycles
     * @return 'ecole'|'superieur'|'metier'|'neutre'
     */
    public static function embleme(array $cycles): string
    {
        return match (true) {
            $cycles === [] => 'neutre',
            in_array('superieur', $cycles, true) => 'superieur',
            ! array_diff($cycles, ['technique', 'autre_formation']) => 'metier',
            default => 'ecole',
        };
    }

    /**
     * Ce que l’on sait du lieu, dit en toutes lettres : un repère ne passe jamais pour un relevé, ni une ville pour un point.
     *
     * @return array{sorte:'releve'|'approximatif'|'zone'|'inconnue',texte:string}
     */
    public static function precision(Campus $site): array
    {
        return match (true) {
            $site->latitude === null || $site->longitude === null => $site->registry_source === 'meppsa'
                ? ['sorte' => 'zone', 'texte' => 'Référencée · position à relever']
                : (filled($site->city) || filled($site->department) || filled($site->district) || filled($site->neighbourhood)
                    ? ['sorte' => 'zone', 'texte' => 'Adresse à préciser'] : ['sorte' => 'inconnue', 'texte' => 'Lieu à préciser']),
            $site->position_source === 'relais' => ['sorte' => 'releve', 'texte' => 'Position relevée sur place'],
            default => ['sorte' => 'approximatif', 'texte' => 'Repère approximatif'],
        };
    }

    /** @return array<string,mixed> */
    public static function point(Campus $site, Criteres $criteres, int $index, NiveauPage $niveau): array
    {
        $resume = self::presenter($site, $criteres);
        $precision = self::precision($site);
        $cycles = array_keys($resume['cycles']);
        $lettres = array_keys(array_filter(Enseignement::NIVEAUX, fn ($liste) => (bool) array_intersect($cycles, $liste)));

        return [
            'type' => 'Feature', 'id' => $site->public_number,
            'geometry' => $site->latitude === null || $site->longitude === null ? null : [
                'type' => 'Point', 'coordinates' => [(float) $site->longitude, (float) $site->latitude],
            ],
            'properties' => [
                'id' => $site->public_number, 'nom' => $site->institution->name, 'lieu' => $resume['localite'],
                'localite' => $site->city ?: $site->department, 'ville' => Str::slug(($site->city ?: $site->department) ?? ''), 'lien' => $resume['lien'], 'repere' => $site->landmark,
                'niveaux' => array_values($resume['cycles']), 'lettre' => Enseignement::niveau($cycles),
                'lettres' => $lettres, 'type' => $site->getAttribute('statut'), 'cours' => $site->getAttribute('cours'), 'groupe' => $site->getAttribute('nom_groupe'),
                'approximatif' => $precision['sorte'] !== 'releve', 'passage' => $site->surveyed_at?->toDateString(),
                'niveau' => $niveau->value, 'embleme' => $resume['embleme'], 'logo' => $resume['logo'],
                'preuveTexte' => $precision['texte'].($precision['sorte'] === 'approximatif' ? ' · Entrée à confirmer' : ''),
                'page' => intdiv($index, 12) + 1,
            ],
        ];
    }
}
