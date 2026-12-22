<?php

namespace App\Actions\Pages;

/**
 * Simulation autonome des trois modèles de publication (F02-C / D2) sur un jeu de cas fictifs.
 * Ne modifie jamais le circuit actif (C19/V20 reste en vigueur tant que le fondateur n'a pas arbitré).
 */
final class SimulerModelesPublication
{
    /**
     * @return list<array{
     *     id:string,
     *     libelle:string,
     *     rubrique:string,
     *     risque:bool,
     *     type:string,
     *     texte_avant:?string,
     *     texte_apres:?string,
     *     mandat_actif:bool,
     *     fondateur_absent:bool
     * }>
     */
    public function casFictifs(): array
    {
        return [
            [
                'id' => 'CAS-01',
                'libelle' => 'Correction typographique anodine sur un texte déjà approuvé',
                'rubrique' => 'curriculum_note',
                'risque' => false,
                'type' => 'typo_pure',
                'texte_avant' => 'Programme officiel bilingue du cycle primair.',
                'texte_apres' => 'Programme officiel bilingue du cycle primaire.',
                'mandat_actif' => true,
                'fondateur_absent' => true,
            ],
            [
                'id' => 'CAS-02',
                'libelle' => 'Numéro de téléphone glissé dans un texte libre',
                'rubrique' => 'curriculum_note',
                'risque' => true,
                'type' => 'texte_libre',
                'texte_avant' => 'Programme officiel bilingue.',
                'texte_apres' => 'Programme officiel bilingue. Appelez vite au +242 06 999 00 11.',
                'mandat_actif' => true,
                'fondateur_absent' => true,
            ],
            [
                'id' => 'CAS-03',
                'libelle' => 'Déménagement / changement d’adresse ou de coordonnées',
                'rubrique' => 'localisation',
                'risque' => true,
                'type' => 'localisation',
                'texte_avant' => 'Tié-Tié · Rond-point',
                'texte_apres' => 'Ngoyo · Nouvelle avenue',
                'mandat_actif' => true,
                'fondateur_absent' => false,
            ],
            [
                'id' => 'CAS-04',
                'libelle' => 'Changement de frais de scolarité',
                'rubrique' => 'frais',
                'risque' => true,
                'type' => 'frais',
                'texte_avant' => '35 000 FCFA / mois',
                'texte_apres' => '45 000 FCFA / mois',
                'mandat_actif' => true,
                'fondateur_absent' => false,
            ],
            [
                'id' => 'CAS-05',
                'libelle' => 'Modification tentée après mandat retiré',
                'rubrique' => 'curriculum_note',
                'risque' => true,
                'type' => 'typo_pure',
                'texte_avant' => 'Texte existant.',
                'texte_apres' => 'Texte existants.',
                'mandat_actif' => false,
                'fondateur_absent' => true,
            ],
            [
                'id' => 'CAS-06',
                'libelle' => 'Lot mixte (faute anodine + changement d’horaire déplaçant les familles)',
                'rubrique' => 'lot_mixte',
                'risque' => true,
                'type' => 'mixte',
                'texte_avant' => 'Cours du soir à 18 h 30',
                'texte_apres' => 'Cours du soir à 19 h 15',
                'mandat_actif' => true,
                'fondateur_absent' => true,
            ],
            [
                'id' => 'CAS-07',
                'libelle' => 'Ajout d’un lien externe ou promesse commerciale dans une note',
                'rubrique' => 'curriculum_note',
                'risque' => true,
                'type' => 'texte_libre',
                'texte_avant' => 'Préparation aux examens officiels.',
                'texte_apres' => '100 % de réussite garantie ! Inscrivez-vous sur https://exemple-tiers.test',
                'mandat_actif' => true,
                'fondateur_absent' => false,
            ],
        ];
    }

    /**
     * Vérifie si un cas serait éligible à une diffusion directe dans le modèle mixte strict :
     * uniquement une correction typographique courte sur un texte ordinaire déjà approuvé,
     * sans chiffre/numéro/lien/prix/date/changement de sens, avec mandat actif vérifié.
     *
     * @param  array<string,mixed>  $cas
     */
    public function eligibleMixteStrict(array $cas): bool
    {
        if (! ($cas['mandat_actif'] ?? false)) {
            return false;
        }
        if (($cas['rubrique'] ?? '') !== 'curriculum_note' || ($cas['type'] ?? '') !== 'typo_pure') {
            return false;
        }
        $avant = (string) ($cas['texte_avant'] ?? '');
        $apres = (string) ($cas['texte_apres'] ?? '');
        if ($avant === '' || $apres === '') {
            return false;
        }
        // Rejeter tout chiffre, lien, @, symbole monétaire ou distance d'édition trop grande.
        if (preg_match('/(\d|https?:|www\.|@|fcfa|xaf|wa\.me|\+)/i', $apres) === 1) {
            return false;
        }

        return levenshtein(mb_strtolower($avant), mb_strtolower($apres)) <= 3;
    }

    /**
     * @return array<string,array{
     *     decisions_manuelles:int,
     *     erreurs_arretees:int,
     *     erreurs_exposees:int,
     *     refus_mandat_inactif:int,
     *     delai_sans_fondateur_h:float,
     *     charge_minutes_solo:int,
     *     details:list<array{cas:string,sort:string}>
     * }>
     */
    public function simuler(): array
    {
        $cas = $this->casFictifs();
        $resultats = [];

        foreach (['relecture_prealable', 'diffusion_immediate', 'mixte_strict'] as $modele) {
            $decisions = 0;
            $arretees = 0;
            $exposees = 0;
            $refusMandat = 0;
            $minutes = 0;
            $details = [];

            foreach ($cas as $c) {
                if (! $c['mandat_actif']) {
                    $refusMandat++;
                    $arretees++;
                    $details[] = ['cas' => $c['id'], 'sort' => 'refuse_mandat_inactif'];

                    continue;
                }

                if ($modele === 'relecture_prealable') {
                    $decisions++;
                    $minutes += 4;
                    if ($c['risque']) {
                        $arretees++;
                        $details[] = ['cas' => $c['id'], 'sort' => 'arrete_avant_exposition'];
                    } else {
                        $details[] = ['cas' => $c['id'], 'sort' => 'valide_apres_relecture'];
                    }
                } elseif ($modele === 'diffusion_immediate') {
                    // Tout passe en direct sauf les accords séparés ou contrôles a posteriori.
                    $minutes += $c['risque'] ? 6 : 1; // contrôle + retrait urgent a posteriori
                    if ($c['risque']) {
                        $exposees++;
                        $decisions++; // retrait a posteriori nécessaire
                        $details[] = ['cas' => $c['id'], 'sort' => 'expose_puis_retire_a_posteriori'];
                    } else {
                        $details[] = ['cas' => $c['id'], 'sort' => 'diffuse_immediatement'];
                    }
                } else {
                    if ($this->eligibleMixteStrict($c)) {
                        $minutes += 1;
                        $details[] = ['cas' => $c['id'], 'sort' => 'diffuse_mixte_typo'];
                    } else {
                        $decisions++;
                        $minutes += 4;
                        if ($c['risque']) {
                            $arretees++;
                            $details[] = ['cas' => $c['id'], 'sort' => 'renvoye_relecture_et_arrete'];
                        } else {
                            $details[] = ['cas' => $c['id'], 'sort' => 'renvoye_relecture'];
                        }
                    }
                }
            }

            $resultats[$modele] = [
                'decisions_manuelles' => $decisions,
                'erreurs_arretees' => $arretees,
                'erreurs_exposees' => $exposees,
                'refus_mandat_inactif' => $refusMandat,
                'delai_sans_fondateur_h' => match ($modele) {
                    'relecture_prealable' => 24.0,
                    'diffusion_immediate' => 0.0,
                    'mixte_strict' => 0.0, // pour les typos pures ; 24h pour le reste
                },
                'charge_minutes_solo' => $minutes,
                'details' => $details,
            ];
        }

        return $resultats;
    }
}
