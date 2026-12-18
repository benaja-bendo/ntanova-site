<?php

declare(strict_types=1);

namespace App\Metier\Acces;

use App\Metier\Annuaire\Accueil\Jour;

/**
 * Un message des échanges entre NTanova et l'école sur une proposition (`prive.dialogue_de`) : la question ou le refus
 * de NTanova, la réponse de l'école. Ni identifiant de message, ni personne : seulement qui parle, au nom de qui.
 * Commun à toutes les rubriques de la page de l'école.
 */
final readonly class MessageDuDialogue
{
    public function __construct(
        /** `ntanova` ou `ecole`. */
        public string $auteur,
        /** `precision`, `reponse` ou `refus`. */
        public string $genre,
        public string $texte,
        public Jour $le,
        /** L'heure au Congo, « 14:05 ». */
        public string $heure,
    ) {}

    /** Les mots d'Astro (MaPage) : « NTanova » ou « Votre école », jamais un nom de personne. */
    public function qui(): string
    {
        return $this->auteur === 'ntanova' ? 'NTanova' : 'Votre école';
    }

    public function moment(): string
    {
        return $this->le->court().' à '.$this->heure;
    }
}
