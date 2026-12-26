<?php

namespace App\Actions\Messages;

use App\Actions\Pages\RenseignementsPublics;
use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\PublicRequest;
use App\Models\User;
use Illuminate\Support\Collection;

/** Le lien entre une demande de retrait et ce qui est vraiment retiré. L'information partie de la page, la demande avance d'elle-même. */
final readonly class AvancerRetrait
{
    /** Ce que la demande peut faire retirer. Un numéro demandé ne fait pas retirer une photo. */
    private const PORTEE = ['tel' => ['telephone'], 'photo' => ['photos']];

    /** Une seule chose à retirer : une fois partie, il ne reste rien. Une information personnelle peut être écrite ailleurs. */
    private const UNE_SEULE = ['tel', 'photo', 'fiche'];

    private const FAITS = [...CampusSectionProposal::A_VERIFIER, 'constatee'];

    public static function verifiee(PublicRequest $message): bool
    {
        return $message->kind === 'retrait' && ($message->handling['removal']['outcome'] ?? null) === 'concernee' && ! empty($message->handling['removal']['checked_at']);
    }

    public static function concerne(PublicRequest $message, string $rubrique): bool
    {
        return in_array($rubrique, self::PORTEE[$message->contenu()['aRetirer'] ?? ''] ?? ['telephone', 'photos', 'mot_direction'], true);
    }

    /** Le retrait que cette demande a lancé, et qu'une autre personne doit confirmer. */
    public function enAttente(PublicRequest $message): ?CampusSectionProposal
    {
        return $this->retraits($message)->first(fn (CampusSectionProposal $retrait): bool => in_array($retrait->status, CampusSectionProposal::EN_COURS, true));
    }

    /** Ce que cette demande a déjà fait retirer. @return Collection<int, CampusSectionProposal> */
    public function faits(PublicRequest $message): Collection
    {
        return $this->retraits($message)->filter(fn (CampusSectionProposal $retrait): bool => in_array($retrait->status, self::FAITS, true))->values();
    }

    /** Où le numéro retiré se lit encore, dans les textes de la page. @return list<string> */
    public function restes(PublicRequest $message): array
    {
        $site = $this->site($message);

        return $site === null ? [] : $this->faits($message)->where('section', 'telephone')
            ->flatMap(fn (CampusSectionProposal $retrait): array => ContenuRubrique::textesAvecNumero($site, (string) $retrait->target_key))->unique()->values()->all();
    }

    /** Quelque chose que cette demande a fait retirer se voit de nouveau. */
    public function revenu(PublicRequest $message): bool
    {
        $site = $this->site($message);

        return $site !== null && $this->faits($message)->contains(fn (CampusSectionProposal $retrait): bool => match ($retrait->section) {
            'telephone' => in_array($retrait->target_key, ContenuRubrique::numerosAffiches($site), true),
            'mot_direction' => RenseignementsPublics::mot($site) === $retrait->payload['avant']['statement_body'],
            default => CampusMedia::query()->visibles()->whereKey($retrait->target_key)->exists(),
        });
    }

    /** Le retrait vient de se terminer : la demande passe à la réponse, sans autre geste. Sauf s'il reste quelque chose à relire. */
    public function finir(PublicRequest $message, User $agent): bool
    {
        if (! self::verifiee($message) || $message->decision !== null || ! in_array($message->state, ['ouverte', 'en_attente'], true)
            || ! in_array($message->contenu()['aRetirer'] ?? '', self::UNE_SEULE, true)
            || $this->faits($message)->isEmpty() || $this->enAttente($message) !== null || $this->restes($message) !== [] || $this->revenu($message)) {
            return false;
        }
        $this->noter($message, $agent);

        return true;
    }

    /** Une autre personne a confirmé le retrait, sur l'écran des demandes : le message suit, avec sa version. */
    public function apresPublication(?PublicRequest $message, User $agent): void
    {
        if ($message !== null && $this->finir($message, $agent)) {
            $message->state = 'ouverte';
            $message->handling = ['events' => [...($message->handling['events'] ?? []), ['what' => 'retrait_fini', 'at' => now()->toIso8601String(), 'by_user' => $agent->id]]] + $message->handling;
            $message->row_version++;
            $message->save();
        }
    }

    public function noter(PublicRequest $message, User $agent): void
    {
        $instant = now()->toIso8601String();
        $message->decision = 'retiree';
        $message->handling = ['removal' => ['removed_at' => $instant] + ($message->handling['removal'] ?? []), 'decided_at' => $instant] + $message->handling;
        // Cette trace survit au message effacé. Aucun nom, texte, numéro ni référence de demande.
        activity('retraits')->causedBy($agent)->event('retrait')->withProperties([
            'site' => $message->campus_id, 'elements' => $this->faits($message)->pluck('section')->unique()->values()->all() ?: [$message->contenu()['aRetirer'] ?? 'autre'],
        ])->log('Retrait terminé');
    }

    /** @return Collection<int, CampusSectionProposal> */
    private function retraits(PublicRequest $message): Collection
    {
        return CampusSectionProposal::query()->where('public_request_id', $message->id)->latest()->orderBy('id')->get()->toBase();
    }

    private function site(PublicRequest $message): ?Campus
    {
        return $message->campus_id === null ? null : Campus::query()->publiques()->find($message->campus_id);
    }
}
