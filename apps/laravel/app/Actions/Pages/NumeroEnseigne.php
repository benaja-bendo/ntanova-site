<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PublicationAgreement;
use App\Support\TelephoneCongo;
use Illuminate\Support\Collection;

/**
 * Quel numéro la page a-t-elle le droit de montrer quand l'école n'en donne pas ? Celui de l'enseigne, sauf après un retrait
 * urgent : tant qu'il tient, l'école n'a jamais relu ce numéro, et rien ne prend la place. La règle vit ici, et nulle part ailleurs.
 */
final readonly class NumeroEnseigne
{
    private const TIENNENT = [...CampusSectionProposal::EN_COURS, ...CampusSectionProposal::A_VERIFIER, 'constatee'];

    /**
     * Celui que la page montre dès qu'elle n'a plus de numéro donné par l'école ; null quand elle n'en montre aucun.
     *
     * @param  Collection<int, CampusSectionProposal>|null  $retraits  Les retraits déjà lus de ce site, pour ne pas les relire.
     */
    public function public(Campus $site, ?Collection $retraits = null): ?string
    {
        return blank($site->signboard_phone) || ($retraits ?? $this->retraits($site))->isNotEmpty() ? null : $site->signboard_phone;
    }

    /** Un retrait urgent cache ce numéro, d'où qu'il vienne. */
    public function masque(Campus $site, string $numero): bool
    {
        return $this->retraits($site)->contains(fn (CampusSectionProposal $retrait): bool => TelephoneCongo::memesNumeros($retrait->target_key, $numero));
    }

    /**
     * Les retraits urgents de numéro qui tiennent encore, du plus récent au plus ancien : ni refusés, ni suivis d'un numéro que l'école a redonné.
     *
     * @return Collection<int, CampusSectionProposal>
     */
    public function retraits(Campus $site): Collection
    {
        return CampusSectionProposal::query()->where('campus_id', $site->id)->where('section', 'telephone')->where('urgent', true)
            ->whereIn('status', self::TIENNENT)
            ->whereNotExists(PublicationAgreement::query()->whereColumn('campus_id', 'campus_section_proposals.campus_id')->where('section', 'telephone')
                ->whereNotNull('published_at')->whereColumn('created_at', '>', 'campus_section_proposals.created_at')->toBase())
            ->latest()->get()->toBase();
    }
}
