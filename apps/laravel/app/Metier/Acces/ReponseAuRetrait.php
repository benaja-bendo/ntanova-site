<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/** Ce que la base répond au retrait d'une proposition d'horaires, en états fermés : jamais son message. */
enum ReponseAuRetrait: string
{
    /** Retirée, maintenant ou déjà (double clic, réponse perdue) : un seul événement au journal. */
    case Retiree = 'retiree';
    case SansMandat = 'sans_mandat';
    /** Pas une proposition ordinaire d'horaires de la personne sur ce site : rien n'en est dit. */
    case Introuvable = 'introuvable';
    /** La proposition a changé depuis la lecture (une question de NTanova, par exemple). */
    case ARelire = 'a_relire';
    case DejaTraitee = 'deja_traitee';
    case Saisie = 'saisie';
    case SessionFermee = 'session';

    public function libelle(): string
    {
        return match ($this) {
            self::Retiree => 'Proposition retirée. Les horaires en vigueur ne changent pas ; vous pouvez en proposer d’autres.',
            self::SansMandat => ReponseAuxHoraires::SansMandat->libelle(),
            self::Introuvable => 'Cette proposition est introuvable. Relisez la page.',
            self::ARelire => 'La proposition a changé depuis votre lecture. Relisez-la avant de la retirer.',
            self::DejaTraitee => 'NTanova a déjà traité cette proposition : elle ne se retire plus.',
            self::Saisie => 'Ce formulaire n’est plus valable : relisez la page avant de retirer.',
            self::SessionFermee => ReponseAuxHoraires::SessionFermee->libelle(),
        };
    }
}
