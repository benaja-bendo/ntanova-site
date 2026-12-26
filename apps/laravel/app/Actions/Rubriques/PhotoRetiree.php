<?php

namespace App\Actions\Rubriques;

use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;

/** Une photo retirée en urgence, envoyée de nouveau : la même personne ne la remet pas en ligne seule, quel que soit l'écran. */
final class PhotoRetiree
{
    public const A_DEUX = 'Cette photo a été retirée de la page. Pour la remettre, une autre personne doit la relire et la publier.';

    private const TIENNENT = [...CampusSectionProposal::EN_COURS, ...CampusSectionProposal::A_VERIFIER, 'constatee'];

    public static function revient(CampusSectionProposal $item, Campus $site): bool
    {
        return self::parmi($item, $site, surDemande: false);
    }

    /** Une personne vérifiée avait demandé ce retrait : l'école et NTanova le savent avant de dire oui. */
    public static function surDemande(CampusSectionProposal $item, Campus $site): bool
    {
        return self::parmi($item, $site, surDemande: true);
    }

    private static function parmi(CampusSectionProposal $item, Campus $site, bool $surDemande): bool
    {
        if ($item->section !== 'photos' || $item->operation !== 'enregistrer') {
            return false;
        }
        $retirees = CampusSectionProposal::query()->where('institution_id', $site->institution_id)->where('section', 'photos')
            ->where('operation', 'retirer')->where('urgent', true)->whereIn('status', self::TIENNENT)->get()
            ->filter(fn (CampusSectionProposal $retrait): bool => ! $surDemande || $retrait->surDemande())->pluck('target_key')->all();
        if ($retirees === []) {
            return false;
        }
        $empreintes = self::empreintes($item);
        if (CampusMedia::query()->whereKey($retirees)->whereIn('sha256', $empreintes)->exists()) {
            return true;
        }

        // Avec d'autres zones cachées, le fichier change : l'envoi d'origine, ou la photo du relevé, dit que c'est la même.
        return CampusSectionProposal::query()->where('institution_id', $site->institution_id)->where('section', 'photos')->where('operation', 'enregistrer')
            ->whereNotNull('published_at')->whereKeyNot($item->id)->get()
            ->contains(fn (CampusSectionProposal $avant): bool => in_array($avant->payload['media_id'] ?? null, $retirees, true)
                && (array_intersect(self::empreintes($avant), $empreintes) !== []
                    || (isset($item->evidence['photo_releve']) && ($avant->evidence['photo_releve'] ?? null) === $item->evidence['photo_releve'])));
    }

    /** @return list<string> */
    private static function empreintes(CampusSectionProposal $item): array
    {
        return array_values(array_filter([$item->payload['fichier']['sha256'] ?? null, $item->payload['fichier_masque']['sha256'] ?? null]));
    }
}
