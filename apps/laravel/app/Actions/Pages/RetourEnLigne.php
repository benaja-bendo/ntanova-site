<?php

namespace App\Actions\Pages;

use App\Enums\Publication;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\PublicationAgreement;
use App\Support\TelephoneCongo;

/**
 * Un retrait urgent cache aussitôt. Refusé ou repris, il rend ce qu'il cachait : cette classe dit quoi, avant et après la
 * décision, pour qu'aucun écran n'annonce « la page ne change pas » quand elle change.
 */
final readonly class RetourEnLigne
{
    public const PHRASE = ' est de nouveau visible des familles';

    /** NTanova a caché cette information : la même personne ne la remet pas en ligne en annulant sa demande. */
    public const A_DEUX = 'Ce retrait cache une information. Pour la remettre en ligne, une autre personne doit refuser ce retrait.';

    public function __construct(private NumeroEnseigne $enseigne) {}

    /** « le numéro +242 06 … », « la photo », « le logo » ou « le mot de la direction » ; null quand cette demande ne cache, ou n'a caché, rien que la page montrerait. */
    public function quoi(CampusSectionProposal $item, Campus $site): ?string
    {
        if (! $item->urgent || $site->publication !== Publication::Publiee || $site->public_number === null) {
            return null;
        }

        return match ($item->section) {
            'telephone' => $this->numero($item, $site),
            'mot_direction' => $this->mot($item, $site),
            default => $this->photo($item),
        };
    }

    private function numero(CampusSectionProposal $item, Campus $site): ?string
    {
        $accord = PublicationAgreement::query()->affiches()->where('campus_id', $site->id)->where('section', RubriquePublique::Telephone)->first();
        $donne = $accord !== null && ! $accord->expire() ? $accord->payload['numero'] : $site->public_phone;
        $autres = $this->enseigne->retraits($site)->reject(fn (CampusSectionProposal $retrait): bool => $retrait->id === $item->id)->values();
        $cache = $autres->contains(fn (CampusSectionProposal $retrait): bool => TelephoneCongo::memesNumeros($retrait->target_key, $item->target_key));
        // Sans numéro donné par l'école, la page montre celui de l'enseigne, avec sa propre règle.
        $montre = filled($donne) ? $donne : $this->enseigne->public($site, $autres);

        return ! $cache && TelephoneCongo::memesNumeros($montre, $item->target_key) ? 'le numéro '.TelephoneCongo::lisible($item->target_key) : null;
    }

    private function mot(CampusSectionProposal $item, Campus $site): ?string
    {
        $ailleurs = CampusSectionProposal::query()->aSuivre()->where('institution_id', $site->institution_id)->where('section', 'mot_direction')
            ->where('urgent', true)->whereKeyNot($item->id)->exists();

        return blank($site->statement_body) || $ailleurs ? null : 'le mot de la direction';
    }

    private function photo(CampusSectionProposal $item): ?string
    {
        $media = CampusMedia::query()->actifs()->find($item->target_key);
        $ailleurs = CampusSectionProposal::query()->aSuivre()->where('section', 'photos')->where('urgent', true)
            ->where('target_key', $item->target_key)->whereKeyNot($item->id)->exists();

        return match (true) {
            $media === null || $ailleurs => null,
            $media->kind === 'logo' => 'le logo',
            // Une photo de l'enseigne ne paraît que sans photo choisie en tête.
            $media->kind === 'signboard' && CampusMedia::query()->actifs()->where('campus_id', $media->campus_id)->where('kind', 'cover')->exists() => null,
            default => 'la photo',
        };
    }
}
