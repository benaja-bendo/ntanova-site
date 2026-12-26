<?php

namespace App\Actions\Messages;

use App\Support\TelephoneCongo;

/** Les mots d'un message reçu, tels que NTanova les lit. Le formulaire public garde les siens : il parle à la personne qui écrit. */
final class MotsDesMessages
{
    public const NATURES = [
        'contact' => 'Un message pour NTanova', 'absente' => 'Une école absente de l’annuaire',
        'erreur' => 'Une erreur sur une page', 'retrait' => 'Une information à retirer de la page',
    ];

    /** Le titre suit l'état : une fois décidé, un retrait n'est plus « à retirer ». */
    public static function titre(string $nature, ?string $decision): string
    {
        return match (true) {
            $nature !== 'retrait' || $decision === null => self::NATURES[$nature],
            $decision === 'retiree' => 'Une information retirée de la page',
            default => 'Une demande de retrait',
        };
    }

    /** Les mêmes, courts, pour un filtre. */
    public const FILTRES = ['retrait' => 'Retraits', 'erreur' => 'Erreurs', 'absente' => 'Écoles absentes', 'contact' => 'Autres messages'];

    /** Dans une phrase : « À retirer de la page : une photo ». */
    public const RETRAITS = ['tel' => 'un numéro de téléphone', 'photo' => 'une photo', 'personne' => 'une information personnelle', 'fiche' => 'la page entière', 'autre' => 'un autre élément'];

    private const VALEURS = [
        'aRetirer' => ['tel' => 'Un numéro de téléphone', 'photo' => 'Une photo', 'personne' => 'Une information personnelle', 'fiche' => 'La page entière', 'autre' => 'Un autre élément'],
        'source' => ['passage' => 'Est allé sur place', 'document' => 'A un document', 'ecole' => 'L’école le lui a dit', 'autre' => 'Autre source'],
        'reponse' => ['non' => 'Aucune réponse demandée', 'whatsapp' => 'Par WhatsApp', 'email' => 'Par e-mail'],
        'sujet' => ['ecole' => 'La page de son école', 'outils' => 'Les besoins de son école'],
    ];

    private const LIBELLES = [
        'message' => 'Message', 'deLEcole' => 'Travaille dans cette école', 'information' => 'Ce qui est faux', 'correction' => 'Ce qu’il faudrait lire',
        'source' => 'Comment cette personne le sait', 'aRetirer' => 'À retirer de la page', 'precision' => 'Précision', 'reponse' => 'Réponse souhaitée',
        'coordonnee' => 'Où lui répondre', 'nomPersonne' => 'Nom de la personne', 'nomEcole' => 'École', 'autreChose' => 'Autre précision',
        'selection' => 'Choix fait sur la page', 'origine' => 'Écrit depuis', 'motif' => 'Motif', 'fiche' => 'Page concernée',
        'formation' => 'Formation', 'groupe' => 'Rentrée ou groupe', 'classe' => 'Classe',
    ];

    public static function libelle(string $champ): string
    {
        return self::LIBELLES[$champ] ?? Formulaire::LIBELLES[$champ] ?? 'Autre information';
    }

    public static function lisible(string $champ, mixed $valeur): string
    {
        if ($champ === 'coordonnee' && is_string($valeur)) {
            return TelephoneCongo::lisible($valeur) ?? $valeur;
        }

        return is_string($valeur) && isset(self::VALEURS[$champ][$valeur]) ? self::VALEURS[$champ][$valeur]
            : ($champ === 'motif' && is_string($valeur) ? Formulaire::MOTIFS[$valeur][0] ?? $valeur : Formulaire::lisible($champ, $valeur));
    }
}
