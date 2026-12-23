<?php

namespace App\Actions\Recherche;

use Illuminate\Support\Str;

/**
 * Une recherche qui ne mène à rien, relue avec les mots de l'annuaire. À n'appeler que sur une liste vide :
 * une recherche qui trouve n'est jamais changée.
 */
final readonly class CorrigerRecherche
{
    private const LIMITES = ['q' => 100, 'ou' => 120];

    public function __construct(private ChercherSites $recherche) {}

    /** Les critères qui donnent vraiment la réponse, pour la carte et ses données. */
    public function retenir(Criteres $criteres): Criteres
    {
        return $this->recherche->requete($criteres)->exists() ? $criteres : ($this->relire($criteres)->retenus ?? $criteres);
    }

    public function relire(Criteres $criteres): Relecture
    {
        $textes = [[]];
        $sures = [];
        $evidente = true;
        foreach (['q' => $criteres->texte->termes, 'ou' => explode(' ', TexteRecherche::normaliser($criteres->valeur('ou')))] as $champ => $mots) {
            foreach (array_unique(array_filter($mots)) as $mot) {
                $vocabulaire ??= Vocabulaire::lire();
                ['mots' => $choix, 'evidente' => $seule] = $vocabulaire->rapprocher($mot, $champ === 'ou');
                if (! $choix) {
                    continue;
                }
                if ($seule) {
                    $sures[$champ][$mot] = $choix[0];
                }
                $evidente = $evidente && $seule;
                $suite = [];
                foreach ($textes as $texte) {
                    foreach ($choix as $propose) {
                        $suite[] = array_replace_recursive($texte, [$champ => [$mot => $propose]]);
                    }
                }
                $textes = array_slice($suite, 0, 3);
            }
        }
        if ($textes === [[]]) {
            return new Relecture($criteres);
        }
        $possibles = [];
        foreach ($textes as $remplacements) {
            $lus = $this->remplacer($criteres, $remplacements);
            if ($lus && $this->recherche->requete($lus)->exists()) {
                $possibles[] = $lus;
            }
        }
        $sure = $this->remplacer($criteres, $sures) ?? $criteres;

        return $evidente && $possibles && $criteres->valeur('exact') === ''
            ? new Relecture($sure, $possibles[0]) : new Relecture($sure, null, $possibles);
    }

    /** @param array<string,array<string,string>> $remplacements */
    private function remplacer(Criteres $criteres, array $remplacements): ?Criteres
    {
        $valeurs = $criteres->valeurs;
        unset($valeurs['exact']);
        foreach ($remplacements as $champ => $mots) {
            // « ECOLE MATERNEL » se relit « ecole maternelle » : pas de phrase à moitié en majuscules.
            $texte = $valeurs[$champ] === Str::upper($valeurs[$champ]) ? Str::lower($valeurs[$champ]) : $valeurs[$champ];
            $valeurs[$champ] = TexteRecherche::remplacer($texte, $mots);
            if (mb_strlen($valeurs[$champ]) > self::LIMITES[$champ]) {
                return null;
            }
        }

        return new Criteres($valeurs);
    }
}
