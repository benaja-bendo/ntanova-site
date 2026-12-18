<?php

declare(strict_types=1);

namespace App\Metier\Annuaire\Accueil;

use App\Metier\Annuaire\FichePublique;
use App\Metier\Annuaire\Niveau;
use App\Metier\Annuaire\Rythme;
use Collator;

/**
 * Ce que l'accueil calcule depuis les fiches publiées (src/modele/accueil.ts) : aucun nombre, aucune ville ni aucun niveau
 * écrit à la main. Une ville paraît dès qu'elle a une fiche, un niveau dès qu'une école l'enseigne.
 */
final readonly class PageAccueil
{
    /** « Par niveau » : les six cycles, dans l'ordre des puces de « Les écoles ». */
    private const array NIVEAUX = ['M' => 'Maternelle', 'P' => 'Primaire', 'C' => 'Collège', 'L' => 'Lycée', 'T' => 'Technique', 'S' => 'Supérieur'];

    /** @param  list<FichePublique>  $fiches */
    public function __construct(private array $fiches) {}

    public function total(): int
    {
        return count($this->fiches);
    }

    public function voirLesEcoles(): string
    {
        return Compte::voirLesEcoles($this->total());
    }

    /** @return list<NiveauDeLAccueil> Les niveaux qui ont au moins une école : jamais un lien vers une liste vide. */
    public function niveaux(): array
    {
        $presentes = [];
        foreach ($this->fiches as $fiche) {
            $presentes = [...$presentes, ...Niveau::lettres($fiche->niveaux)];
        }
        $niveaux = [];
        foreach (self::NIVEAUX as $lettre => $mot) {
            if (in_array($lettre, $presentes, true)) {
                $niveaux[] = new NiveauDeLAccueil($lettre, $mot);
            }
        }

        return $niveaux;
    }

    /**
     * « Où en êtes-vous ? » : une situation sans école n'est pas proposée. « Je travaille » suit le rythme publié : le soir
     * d'abord, sinon le week-end.
     *
     * @return list<ProfilDeLAccueil>
     */
    public function profils(): array
    {
        $avec = fn (array $lettres): int => count(array_filter(
            $this->fiches,
            fn (FichePublique $fiche) => array_intersect(Niveau::lettres($fiche->niveaux), $lettres) !== [],
        ));
        $profils = [
            new ProfilDeLAccueil('Mon enfant entre à l’école', 'Maternelle, primaire', 'niveau', 'M,P', $avec(['M', 'P'])),
            new ProfilDeLAccueil('Après le CM2', 'Le collège', 'niveau', 'C', $avec(['C'])),
            new ProfilDeLAccueil('En 3e, ou j’ai le BEPC', 'Le lycée et ses séries', 'niveau', 'L', $avec(['L'])),
            new ProfilDeLAccueil('Au lycée, ou j’ai le bac', 'BTS, licence, master', 'niveau', 'S', $avec(['S'])),
        ];
        foreach ([[Rythme::Soir, 'Les cours du soir'], [Rythme::Weekend, 'Les cours du week-end']] as [$rythme, $detail]) {
            $total = count(array_filter($this->fiches, fn (FichePublique $fiche) => in_array($rythme, $fiche->rythmes, true)));
            if ($total > 0) {
                $profils[] = new ProfilDeLAccueil('Je travaille, je veux me former', $detail, 'rythme', $rythme->value, $total);
                break;
            }
        }

        return array_values(array_filter($profils, fn (ProfilDeLAccueil $profil) => $profil->total > 0));
    }

    /**
     * Les villes qui ont au moins une fiche, par ordre alphabétique ; leurs arrondissements du plus fourni au moins fourni.
     *
     * @return list<VilleDeLAccueil>
     */
    public function villes(): array
    {
        $collateur = new Collator('fr');
        $collateur->setStrength(Collator::PRIMARY);
        $parVille = [];
        foreach ($this->fiches as $fiche) {
            $parVille[$fiche->villeSlug][] = $fiche;
        }

        $villes = [];
        foreach ($parVille as $slug => $fiches) {
            $parArrondissement = [];
            foreach ($fiches as $fiche) {
                $parArrondissement[$fiche->arrondissementSlug][] = $fiche;
            }
            $puces = [];
            foreach ($parArrondissement as $slugArrondissement => $dedans) {
                $puces[] = new LieuDeLAccueil($dedans[0]->arrondissement, (string) $slugArrondissement, count($dedans));
            }
            usort($puces, fn (LieuDeLAccueil $a, LieuDeLAccueil $b) => $b->total <=> $a->total ?: (int) $collateur->compare($a->nom, $b->nom));
            $villes[] = new VilleDeLAccueil($fiches[0]->ville, (string) $slug, count($fiches), $puces);
        }
        usort($villes, fn (VilleDeLAccueil $a, VilleDeLAccueil $b) => (int) $collateur->compare($a->nom, $b->nom));

        return $villes;
    }

    public function carte(): CarteDeLAccueil
    {
        return DessinDuCongo::depuis($this->villes(), $this->fiches);
    }
}
