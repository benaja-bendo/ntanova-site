<?php

namespace App\Actions\Pages;

use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PublicationAgreement;
use App\Models\User;
use App\Support\TelephoneCongo;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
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
     * @param  Collection<int, CampusSectionProposal>|null  $remplaces  De même, ceux que l'école a remplacés.
     */
    public function public(Campus $site, ?Collection $retraits = null, ?Collection $remplaces = null): ?string
    {
        return blank($site->signboard_phone) || ($retraits ?? $this->retraits($site))->isNotEmpty() || $this->remplace($site, $remplaces) ? null : $site->signboard_phone;
    }

    /**
     * Le numéro que l'école vient de donner paraît : ses retraits urgents encore ouverts n'ont plus rien à décider, et se ferment
     * dans la même transaction. Le site est déjà verrouillé par qui publie, comme par qui refuse ou approuve.
     */
    public function fermerRetraits(Campus $site, PublicationAgreement $nouveau, User $agent): void
    {
        CampusSectionProposal::query()->aSuivre()->where('campus_id', $site->id)->where('section', 'telephone')->where('urgent', true)
            ->orderBy('id')->lockForUpdate()->get()
            // Un accord plus ancien, pour le numéro même que l'école a retiré, ne répond pas à sa demande.
            ->reject(fn (CampusSectionProposal $retrait): bool => $retrait->created_at->gte($nouveau->created_at) && TelephoneCongo::memesNumeros($retrait->target_key, $nouveau->payload['numero']))
            ->each(function (CampusSectionProposal $retrait) use ($agent): void {
                $retrait->status = 'remplacee';
                $retrait->dialogue = [...($retrait->dialogue ?? []), ['geste' => CampusSectionProposal::NOUVEAU_NUMERO, 'texte' => '', 'le' => now('Africa/Brazzaville')->toDateString()]];
                $retrait->revision++;
                $retrait->save();
                $retrait->tracer($agent, CampusSectionProposal::NOUVEAU_NUMERO);
            });
    }

    /** Ce numéro d'enseigne est celui qu'une école a retiré, puis remplacé avant la décision de NTanova : il reste en base, jamais sur la page.
     * @param  Collection<int, CampusSectionProposal>|null  $remplaces */
    private function remplace(Campus $site, ?Collection $remplaces): bool
    {
        return ($remplaces ?? $this->remplacesPour([$site->id]))->contains(fn (CampusSectionProposal $retrait): bool => TelephoneCongo::memesNumeros($retrait->target_key, $site->signboard_phone));
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<int, CampusSectionProposal>
     */
    public function remplacesPour(array $ids): Collection
    {
        return CampusSectionProposal::query()->whereIn('campus_id', $ids)->where('section', 'telephone')->where('urgent', true)
            ->where('status', 'remplacee')->whereNull('published_at')->get(['id', 'campus_id', 'target_key'])->toBase();
    }

    /** Ce numéro est parti par un retrait urgent, et personne ne l'a remis en ligne depuis, même si un autre a pris sa place. */
    public function retire(Campus $site, string $numero): bool
    {
        $dernier = CampusSectionProposal::query()->where('campus_id', $site->id)->where('section', 'telephone')->where('urgent', true)
            ->whereIn('status', [...self::TIENNENT, 'remplacee'])->latest()->get(['id', 'target_key', 'created_at'])
            ->first(fn (CampusSectionProposal $retrait): bool => TelephoneCongo::memesNumeros($retrait->target_key, $numero));

        return $dernier !== null && ! PublicationAgreement::query()->where('campus_id', $site->id)->where('section', 'telephone')
            ->whereNotNull('published_at')->where('created_at', '>', $dernier->created_at)->get()
            ->contains(fn (PublicationAgreement $accord): bool => TelephoneCongo::memesNumeros($accord->payload['numero'] ?? null, $numero));
    }

    /** Cette personne a noté elle-même l'accord d'un numéro retiré, et l'école ne l'a pas confirmé : il lui faut une deuxième personne. */
    public function attendQuelquUn(PublicationAgreement $accord, Campus $site, User $agent): bool
    {
        return $accord->section === RubriquePublique::Telephone && $accord->note() && $accord->confirmed_at === null && $accord->author_id === $agent->id
            && $this->retire($site, (string) $accord->payload['numero']);
    }

    /**
     * Les accords prêts que cette personne ne peut pas publier pour cette raison. Le numéro est chiffré : la base écarte, puis la règle tranche.
     *
     * @return EloquentCollection<int, PublicationAgreement>
     */
    public function accordsEnAttente(User $agent, ?Campus $site = null): EloquentCollection
    {
        return PublicationAgreement::query()->with('campus.institution')->where('section', RubriquePublique::Telephone)->where('source', PublicationAgreement::NOTE)
            ->where('status', 'verifie')->whereNull('confirmed_at')->whereNull('closed_at')->where('author_id', $agent->id)
            ->whereNotIn('id', PublicationAgreement::query()->aConfirmer()->select('id'))
            ->whereIn('campus_id', Campus::query()->active()->when($site, fn ($lieu) => $lieu->whereKey($site?->id))->select('id'))
            ->whereIn('campus_id', CampusSectionProposal::query()->where('section', 'telephone')->where('urgent', true)->select('campus_id'))
            ->oldest()->get()->filter(fn (PublicationAgreement $accord): bool => $this->attendQuelquUn($accord, $accord->campus, $agent))->values();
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
        return $this->retraitsPour([$site->id]);
    }

    /**
     * Les mêmes, pour plusieurs sites en une lecture.
     *
     * @param  list<string>  $ids
     * @return Collection<int, CampusSectionProposal>
     */
    public function retraitsPour(array $ids): Collection
    {
        return CampusSectionProposal::query()->whereIn('campus_id', $ids)->where('section', 'telephone')->where('urgent', true)
            ->whereIn('status', self::TIENNENT)
            ->whereNotExists(PublicationAgreement::query()->whereColumn('campus_id', 'campus_section_proposals.campus_id')->where('section', 'telephone')
                ->whereNotNull('published_at')->whereColumn('created_at', '>', 'campus_section_proposals.created_at')->toBase())
            ->latest()->get()->toBase();
    }
}
