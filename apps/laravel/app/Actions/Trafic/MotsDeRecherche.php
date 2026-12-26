<?php

namespace App\Actions\Trafic;

use App\Actions\Recherche\Criteres;
use App\Actions\Recherche\TexteRecherche;
use App\Actions\Recherche\Vocabulaire;

/**
 * Ce qu'une recherche laisse dans les compteurs : les mots que l'annuaire connaît déjà, et le fait qu'il y en avait d'autres.
 * Le texte tapé n'est ni gardé, ni écrit dans un journal : une personne peut y mettre un nom ou un numéro.
 */
final class MotsDeRecherche
{
    private const PLUSIEURS = 4;

    /**
     * @param  array<string,array<string,string>>  $filtres  les choix que l'annuaire propose, par filtre
     * @return array{mots: string, autres: bool}|null rien si la page a été ouverte sans rien chercher
     */
    public static function lire(Criteres $criteres, array $filtres): ?array
    {
        $texte = $criteres->texte;
        $connus = [];
        $autres = false;
        $lieux = array_filter(explode(' ', TexteRecherche::normaliser($criteres->valeur('ou'))));
        $connu = function (string $mot, bool $lieu = false) use (&$vocabulaire): ?string {
            $vocabulaire ??= Vocabulaire::gardes();

            return $vocabulaire->connu($mot, $lieu);
        };
        if (TexteRecherche::numero($criteres->valeur('q')) !== null) {
            $connus[] = 'le numéro d’une école';
        } else {
            foreach ($texte->termes as $terme) {
                ($mot = $connu($terme)) === null ? $autres = true : $connus[] = $mot;
            }
        }
        array_push($connus, ...array_filter([$texte->classe === null ? null : mb_strtoupper($texte->classe), $texte->serie === null ? null : 'série '.mb_strtoupper($texte->serie), $texte->debut === null ? null : 'à partir d’une heure']));
        foreach (array_keys(Criteres::FACETTES) as $filtre) {
            foreach ($criteres->choix($filtre) as $choix) {
                isset($filtres[$filtre][$choix]) ? $connus[] = $filtres[$filtre][$choix] : $autres = true;
            }
        }
        foreach ($lieux as $lieu) {
            ($mot = $connu($lieu, true)) === null ? $autres = $autres || strlen($lieu) > 3 : $connus[] = $mot;
        }
        $connus = array_values(array_unique($connus));

        return $connus === [] && ! $autres ? null
            : ['mots' => mb_substr(implode(' · ', array_slice($connus, 0, self::PLUSIEURS)), 0, 160), 'autres' => $autres || count($connus) > self::PLUSIEURS];
    }
}
