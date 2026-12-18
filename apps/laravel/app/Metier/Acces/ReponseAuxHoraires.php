<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/** Ce que la base répond à un envoi d'horaires, en états fermés : jamais son message. */
enum ReponseAuxHoraires: string
{
    case Envoyee = 'envoyee';
    /** La base avait déjà reçu cet envoi (double clic, réponse perdue) : la même proposition, rien de plus. */
    case Rejouee = 'rejouee';
    /** Pas, ou plus, de mandat actif sur ce site ; site inconnu ou retiré. */
    case SansMandat = 'sans_mandat';
    /** La fiche a changé depuis la lecture. */
    case ARelire = 'a_relire';
    case DejaEnAttente = 'deja_en_attente';
    case Suspendu = 'suspendu';
    case Saisie = 'saisie';
    /** Le même envoi est déjà parti avec un autre contenu. */
    case ConflitDEnvoi = 'conflit_envoi';
    /** Un ancien envoi rejoué alors que sa proposition est retirée ou tranchée : rien n'est rouvert. */
    case EnvoiClos = 'envoi_clos';
    case SessionFermee = 'session';

    public function libelle(): string
    {
        return match ($this) {
            self::Envoyee => 'Proposition envoyée à NTanova. Les horaires en vigueur ne changent pas avant sa relecture.',
            self::Rejouee => 'Votre proposition était déjà arrivée chez NTanova : rien n’a été envoyé deux fois.',
            self::SansMandat => 'Votre accès ne permet pas de proposer une correction pour ce site. Vos accès ont été relus.',
            self::ARelire => 'La page a changé depuis votre lecture. Relisez les horaires en vigueur avant d’envoyer.',
            self::DejaEnAttente => 'Une correction des horaires de ce site attend déjà la relecture de NTanova. Suivez-la ci-dessous.',
            self::Suspendu => 'NTanova a suspendu les nouvelles corrections pour le moment. Réessayez plus tard.',
            self::Saisie => 'Cette correction ne peut pas partir : vérifiez ce que vous avez choisi.',
            self::ConflitDEnvoi => 'Ce formulaire est déjà parti avec un autre choix. Votre proposition est ci-dessous ; relisez la page pour en faire une autre plus tard.',
            self::EnvoiClos => 'Ce formulaire a déjà servi pour une proposition qui n’attend plus. Rien n’a été rouvert : relisez la page.',
            self::SessionFermee => 'Votre session a pris fin. Reconnectez-vous.',
        };
    }
}
