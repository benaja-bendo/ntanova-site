<?php

namespace App\Support;

use App\Actions\Pages\RetourEnLigne;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\User;
use Illuminate\Support\Str;

/** Après un geste de suivi, dire ce qui s'est passé, et surtout ce qui n'est pas encore en ligne. */
final class MessageDeSuivi
{
    public const RESTE_A_PUBLIER = 'Accepté, pas encore en ligne. Il reste à publier.';

    public const RESTE_A_UN_AUTRE = 'Accepté, pas encore en ligne. Une personne habilitée doit encore le publier.';

    /** La demande décidée à l'instant, que la liste montre une fois au-dessus de la suivante. */
    public const TRAITEE = 'traitee';

    /** Une seule phrase pour toute mise en ligne ; « publié » ou « retiré », et la vérification qui suit. */
    public static function apresPublication(bool $retrait = false): string
    {
        return ($retrait ? 'C’est retiré.' : 'C’est publié.').' La page publique se vérifie toute seule dans les cinq minutes.';
    }

    /** @param string|null $revient Ce que la fin d'un retrait urgent rend aux familles : voir RetourEnLigne. */
    public static function apresGeste(string $geste, bool $parEcole, ?string $revient = null): string
    {
        if ($revient !== null && in_array($geste, ['refuser', 'annuler'], true)) {
            return ($geste === 'refuser' ? 'Retrait refusé. ' : 'Demande retirée. ').Str::ucfirst($revient).RetourEnLigne::PHRASE.'.';
        }

        return match ($geste) {
            'preciser' => 'Demande de précision envoyée. La page publique ne change pas.',
            'repondre' => $parEcole
                ? 'Réponse envoyée à NTanova. La page publique ne change pas encore.'
                : 'Réponse envoyée. La page publique ne change pas encore.',
            'refuser' => 'Proposition refusée. La page publique ne change pas.',
            'annuler' => 'C’est retiré. La page publique ne change pas.',
            'transmettre' => 'Envoyé à l’école. Rien n’est publié sans sa confirmation.',
            default => 'Suivi mis à jour.',
        };
    }

    /**
     * Après « Accepter » : le message, et l'ancre du bouton qui publie quand cette personne l'a sous la main.
     *
     * @return array{string,string}
     */
    public static function apresAccord(CampusSectionProposal|ProgramProposal|PageProposal $item, Campus $site, User $acteur): array
    {
        $retrait = $item instanceof CampusSectionProposal && $item->operation === 'retirer';
        if (! $retrait && ! $item instanceof PageProposal && $site->publication === Publication::Brouillon) {
            return ['Accepté. Cela paraîtra avec '.$site->miseEnLigne().' de la page.', ''];
        }
        if (! $acteur->peutEnInterne('publier') || (! $item instanceof PageProposal && ! $item->publiablePar($acteur))) {
            return [self::RESTE_A_UN_AUTRE, ''];
        }

        return [self::RESTE_A_PUBLIER, '#publier-'.$item->id];
    }
}
