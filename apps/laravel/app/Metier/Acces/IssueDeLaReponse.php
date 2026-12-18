<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/** Ce que la base répond à la réponse de l'école, en états fermés : jamais son message. */
enum IssueDeLaReponse: string
{
    /** La réponse est partie : la proposition repasse en relecture chez NTanova. */
    case Repondue = 'repondue';
    /** La base avait déjà reçu cette réponse (double appui, réponse perdue) : rien n'est écrit deux fois. */
    case Rejouee = 'rejouee';
    /** Déjà reçue, mais NTanova a posé depuis une nouvelle question : elle reste à traiter. */
    case RejoueeNouvelleQuestion = 'rejouee_nouvelle_question';
    /** La question a changé depuis la lecture : une nouvelle question, par exemple. */
    case ARelire = 'a_relire';
    /** Une réponse est déjà partie pour cette question, peut-être d'une autre personne de l'école. */
    case DejaRepondue = 'deja_repondue';
    /** La proposition est retirée ou tranchée : rien ne s'y répond plus. */
    case DejaTraitee = 'deja_traitee';
    /** Ce formulaire est déjà parti avec un autre texte. */
    case ConflitDeReponse = 'conflit_reponse';
    /** Pas une proposition ordinaire d'horaires de ce site : rien n'en est dit. */
    case Introuvable = 'introuvable';
    case SansMandat = 'sans_mandat';
    case Saisie = 'saisie';
    case SessionFermee = 'session';

    public function libelle(): string
    {
        return match ($this) {
            self::Repondue => 'Réponse envoyée à NTanova. La proposition repart en relecture ; les horaires en vigueur ne changent pas.',
            self::Rejouee => 'Votre réponse était déjà arrivée chez NTanova : rien n’a été envoyé deux fois.',
            self::RejoueeNouvelleQuestion => 'Votre réponse était déjà arrivée. NTanova a posé depuis une nouvelle question : lisez-la ci-dessous.',
            self::ARelire => 'La question de NTanova a changé depuis votre lecture. Relisez-la avant de répondre.',
            self::DejaRepondue => 'Une réponse est déjà partie pour cette question, peut-être d’une autre personne de l’école. Relisez les échanges.',
            self::DejaTraitee => 'Cette proposition n’attend plus de réponse : elle a été retirée ou NTanova l’a tranchée. Relisez la page.',
            self::ConflitDeReponse => 'Ce formulaire est déjà parti avec un autre texte. Relisez les échanges avant de répondre.',
            self::Introuvable => 'Cette proposition est introuvable. Relisez la page.',
            self::SansMandat => ReponseAuxHoraires::SansMandat->libelle(),
            self::Saisie => 'Votre réponse doit compter de 3 à 1 000 caractères.',
            self::SessionFermee => ReponseAuxHoraires::SessionFermee->libelle(),
        };
    }
}
