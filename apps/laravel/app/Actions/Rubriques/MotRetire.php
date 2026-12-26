<?php

namespace App\Actions\Rubriques;

use App\Actions\Recherche\TexteRecherche;
use App\Models\Campus;
use App\Models\CampusSectionProposal;

/** Un mot de la direction retiré à la demande d'une personne vérifiée : l'école et NTanova le savent avant d'en remettre un. */
final class MotRetire
{
    public const REVIENT = 'Ce mot a été retiré à la demande d’une personne.';

    public const AUTRE = 'Un mot a été retiré à la demande d’une personne.';

    /**
     * La phrase à dire pour ce texte, ou avant qu'il soit écrit. Un texte différent n'est plus signalé une fois qu'un autre mot a paru depuis.
     * Le même texte l'est toujours.
     */
    public static function avertissement(Campus $site, ?string $texte = null): ?string
    {
        $mots = CampusSectionProposal::query()->where('institution_id', $site->institution_id)->where('section', 'mot_direction');
        $retraits = $mots->clone()->where('operation', 'retirer')->where('urgent', true)->whereIn('status', PhotoRetiree::TIENNENT)->latest()->get()
            ->filter(fn (CampusSectionProposal $retrait): bool => $retrait->surDemande());
        if ($retraits->isEmpty()) {
            return null;
        }
        if ($texte !== null && $retraits->contains(fn (CampusSectionProposal $retrait): bool => self::lu($retrait->payload['avant']['statement_body'] ?? '') === self::lu($texte))) {
            return self::REVIENT;
        }

        return $mots->clone()->where('operation', 'enregistrer')->where('published_at', '>', $retraits->first()->created_at)->exists() ? null : self::AUTRE;
    }

    /** Ni les espaces, ni la casse, ni les accents, ni la ponctuation n'en font un autre texte. */
    private static function lu(string $texte): string
    {
        return TexteRecherche::normaliser($texte);
    }
}
