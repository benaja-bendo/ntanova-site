<?php

namespace App\Support\Demandes;

/**
 * Les mots des états d'une demande, écrits ici et nulle part ailleurs : ce que lit l'école, puis ce que lit NTanova.
 * Les accords de publication gardent leurs propres noms d'état en base, d'où quelques lignes au masculin.
 */
final class MotsDEtat
{
    /** @var array<string, array{string, string}> */
    public const MOTS = [
        'envoyee' => ['Envoyée à NTanova', 'À relire'],
        'precision' => ['Précision demandée', 'Précision demandée'],
        'acceptee' => ['Acceptée, bientôt en ligne', 'À publier'],
        'a_confirmer' => ['À confirmer', 'À confirmer par l’école'],
        'confirmee' => ['Confirmée, bientôt en ligne', 'Confirmée par l’école, à publier'],
        'sans_reponse' => ['Sans réponse, non publiée', 'Sans réponse de l’école après 30 jours'],
        'refusee' => ['Refusée', 'Refusée'],
        'retiree' => ['Demande retirée', 'Demande retirée'],
        'remplacee' => ['Remplacée ou retirée', 'Version remplacée ou retirée'],
        'remplacee_numero' => ['Remplacée par le nouveau numéro publié', 'Remplacée par le nouveau numéro publié'],
        // Une information déjà masquée, ou qu'un visiteur demande d'ôter.
        'retrait_demande' => ['Retrait demandé', 'Retrait demandé'],
        // Seule l'administration les voit : NTanova publie elle-même, faute de compte ou de page.
        'retrait_a_confirmer' => ['Retrait à confirmer', 'Retrait à confirmer'],
        'avec_la_page' => ['Paraîtra avec la page', 'Paraîtra avec la page'],
        // Une première publication préparée, que personne n'a encore relue.
        'page_preparee' => ['Préparée par NTanova', 'À relire'],
        // Lue par l'école, puis modifiée : son oui ne vaut plus.
        'page_changee' => ['NTanova prépare une page corrigée', 'À préparer de nouveau'],
        'page_depassee' => ['NTanova prépare une page corrigée', 'Dépassée'],
        // Une question préparée par NTanova, avant toute demande.
        'preparee' => ['Question préparée', 'Question préparée'],
        'contactee' => ['Contact effectué', 'Contact effectué'],
        'recue' => ['Réponse reçue', 'Réponse reçue'],
        // Les accords de publication.
        'soumis' => ['Envoyé à NTanova', 'À relire'],
        'verifie' => ['Accepté, bientôt en ligne', 'À publier'],
        'verifie_note' => ['À confirmer', 'Noté, pas encore publié'],
        'verifie_confirme' => ['Confirmé, bientôt en ligne', 'Confirmé par l’école, à publier'],
        // Le numéro avait été retiré : la personne qui a noté l'accord ne le publie pas seule.
        'a_deux' => ['À confirmer', 'En attente'],
        // Un désaccord sur qui dirige l'école : l'école ne lit pas ce mot, NTanova lit la raison juste dessous.
        'desaccord' => ['Reçue par NTanova', 'En attente'],
        'expire' => ['Accord expiré', 'Accord expiré'],
        'retire_avant' => ['Annulé avant publication', 'Annulé avant publication'],
        'refuse' => ['Refusé', 'Refusé'],
        'retire' => ['Accord retiré', 'Accord retiré'],
        'ancienne_retiree' => ['Retiré de la page', 'Retiré de la page'],
        'remplace' => ['Remplacé', 'Remplacé'],
    ];

    public static function mot(string $etat, bool $ecole, bool $retrait = false): string
    {
        $mot = (self::MOTS[$etat] ?? [$etat, $etat])[$ecole ? 0 : 1];

        return $retrait ? str_replace('bientôt en ligne', 'bientôt retirée', $mot) : $mot;
    }
}
