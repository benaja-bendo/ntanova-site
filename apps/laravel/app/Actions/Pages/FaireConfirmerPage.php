<?php

namespace App\Actions\Pages;

use App\Actions\Ecoles\PrevenirEcole;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Rubriques\ElementRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Une école qui a un compte lit sa page entière avant qu'elle paraisse, puis dit oui ou non. Son oui porte sur cette version
 * exacte : la page change, elle la relit. Ce n'est pas « Page confirmée », qui se donne sur une page en ligne.
 */
final class FaireConfirmerPage
{
    public const CHANGEE = 'La page a changé depuis que l’école l’a reçue, ou la personne qui a répondu n’a plus le même accès : prépare-la de nouveau, l’école la relira.';

    private const CHANGEE_ECOLE = 'NTanova a changé cette page depuis que vous l’avez ouverte. Vous lirez ici la page corrigée avant qu’elle paraisse.';

    public function __construct(
        private VerifierRepresentationSite $representation,
        private ElementRubrique $element,
        private ProposerRubrique $proposer,
        private EmpreinteDePage $empreintes,
        private PrevenirEcole $prevenir,
    ) {}

    /** Ce que dit le brouillon lui-même, sans les rubriques retenues. */
    public function empreinte(Campus $site): string
    {
        return $this->empreintes->pour([$site->id])[$site->id];
    }

    /** @return Collection<int, CampusSectionProposal> */
    public function retenues(CampusPublicationProposal $page): Collection
    {
        return CampusSectionProposal::query()->where('campus_id', $page->campus_id)
            ->whereKey(array_column($page->snapshot['propositions'] ?? [], 'id'))->orderBy('created_at')->orderBy('id')->get();
    }

    /** La page dirait-elle autre chose que ce qui a été préparé ? Sans trace de ce qui était là, on ne peut pas le promettre. */
    public function depassee(CampusPublicationProposal $page, Campus $site): bool
    {
        return $page->seen_sections === null || ($page->snapshot['empreinte'] ?? null) !== $this->empreinte($site)
            || CampusPublicationProposal::query()->whereKey($page->id)->whereRaw(CampusPublicationProposal::changee())->exists();
    }

    /**
     * La même règle que pour une correction : ce qui est commun à l'établissement revient à sa direction. Une page qui en fait
     * paraître le nom et le type pour la première fois en est.
     */
    private function estCommune(CampusPublicationProposal $page, Campus $site): bool
    {
        return $this->retenues($page)->contains($this->element->estCommun(...))
            || Campus::query()->publiques()->where('institution_id', $site->institution_id)->whereKeyNot($site->id)->doesntExist();
    }

    /** @return Collection<int, User> Les personnes de l'école qui peuvent répondre aujourd'hui. */
    public function quiPeutRepondre(CampusPublicationProposal $page, Campus $site): Collection
    {
        return $this->representation->quiConfirme($site, $this->estCommune($page, $site), $page->author_id)
            ->reject(fn (User $compte): bool => $this->aTravaillePourNTanova($compte, $page))->values();
    }

    public function peutRepondre(User $acteur, CampusPublicationProposal $page, Campus $site, SchoolMembership $mandat): bool
    {
        return ! $this->aTravaillePourNTanova($acteur, $page) && (! $this->estCommune($page, $site) || $this->proposer->peutCommun($acteur, $site, $mandat));
    }

    /** Une personne qui a préparé, écrit ou accepté une partie de cette page ne la confirme pas aussi au nom de l'école. */
    private function aTravaillePourNTanova(User $compte, CampusPublicationProposal $page): bool
    {
        return $page->author_id === $compte->id
            || $this->retenues($page)->contains(fn (CampusSectionProposal $r): bool => in_array($compte->id, [$r->author_id, $r->decided_by], true));
    }

    /** L'accès de la personne qui a dit oui vaut encore, tel qu'il était. */
    public function ouiValable(CampusPublicationProposal $page, Campus $site): bool
    {
        $auteur = User::query()->whereNotNull('email_verified_at')->sharedLock()->find($page->confirmed_by);
        $mandat = $page->mandatEncoreValable($auteur);

        return $auteur && $mandat && Campus::query()->visiblesPar($auteur, $mandat, PermissionEcole::ProposerSite)->whereKey($site->id)->exists()
            && $this->peutRepondre($auteur, $page, $site, $mandat);
    }

    public function envoyer(User $acteur, string $siteId, string $id, int $revision): void
    {
        DB::transaction(function () use ($acteur, $siteId, $id, $revision): void {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            $site = Campus::query()->active()->with('institution')->lockForUpdate()->findOrFail($siteId);
            $page = CampusPublicationProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);
            abort_unless($agent->peutEnInterne('relire') && ($page->author_id === $agent->id || $agent->peutEnInterne('decider')), 403);
            if ($page->status === 'a_confirmer' && $page->revision === $revision + 1) {
                return;
            }
            abort_unless($site->publication === Publication::Brouillon, 409);
            if ($page->status !== 'preparee' || $page->revision !== $revision) {
                ConflitElement::dejaTraitee($page->etat());
            }
            DesaccordOuvert::exiger($site);
            if (! $this->representation->parSite($site->newCollection([$site]))[$site->id]['ecoleConfirmePage']) {
                throw ValidationException::withMessages(['representation' => $this->representation->blocage($site)['motif'] ?? 'Cette école n’a pas de compte : elle ne peut pas confirmer sa page.']);
            }
            if ($this->quiPeutRepondre($page, $site)->isEmpty()) {
                throw ValidationException::withMessages(['representation' => VerifierRepresentationSite::PERSONNE]);
            }
            if ($this->depassee($page, $site)) {
                throw ValidationException::withMessages(['demande' => self::CHANGEE]);
            }
            $page->envoyerAEcole();
            $page->revision++;
            $page->save();
            $page->tracer($agent, 'transmettre');
            $this->prevenir->pageEntiere($site, $this->quiPeutRepondre($page, $site));
        }, 3);
    }

    /**
     * Le site et la dernière page envoyée à l'école, pour une personne qui peut proposer des corrections sur ce site.
     *
     * @return array{Campus, ?CampusPublicationProposal}|null Rien si la page est en ligne : l'école a alors son écran ordinaire.
     */
    public function pourEcole(User $acteur, SchoolMembership $mandat, string $siteId): ?array
    {
        $site = Campus::query()->visiblesPar($acteur, $mandat, PermissionEcole::ProposerSite)->where('publication', Publication::Brouillon)->with('institution')->find($siteId);

        return $site ? [$site, CampusPublicationProposal::query()->where('campus_id', $site->id)->pourEcole()->latest('confirmation_due_at')->latest('id')->first()] : null;
    }

    /** @param array<string,mixed> $champs */
    public function repondre(User $acteur, string $siteId, string $id, string $mandatId, array $champs): string
    {
        $base = Validator::make($champs, ['geste' => 'required|in:confirmer,refuser,annuler', 'revision' => 'required|integer|min:1'])->validate();
        $geste = $base['geste'];

        return DB::transaction(function () use ($acteur, $siteId, $id, $mandatId, $champs, $geste, $base): string {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            $mandat = SchoolMembership::query()->disponibles($agent)->with('fonction')->sharedLock()->findOrFail($mandatId);
            $site = Campus::query()->visiblesPar($agent, $mandat, PermissionEcole::ProposerSite)->with('institution')->lockForUpdate()->findOrFail($siteId);
            $page = CampusPublicationProposal::query()->where('campus_id', $site->id)->pourEcole()->lockForUpdate()->findOrFail($id);
            abort_unless($geste === 'annuler' ? $page->confirmed_by === $agent->id : $this->peutRepondre($agent, $page, $site, $mandat), 403);
            if ($page->dejaRepondu($agent, $geste, (int) $base['revision'])) {
                return $geste;
            }
            if ($page->status !== ($geste === 'annuler' ? 'confirmee' : 'a_confirmer') || $page->revision !== (int) $base['revision']) {
                ConflitElement::dejaTraitee($page->etat(true));
            }
            if ($geste === 'annuler') {
                $page->retirerAccordDeEcole($agent);
            } elseif ($geste === 'refuser') {
                $page->noterRefusDeEcole($agent, $champs);
            } else {
                if ($this->depassee($page, $site)) {
                    throw ValidationException::withMessages(['demande' => self::CHANGEE_ECOLE]);
                }
                $page->noterAccordDeEcole($agent, $mandat);
            }
            $page->revision++;
            $page->save();
            $page->tracer($agent, $geste, $mandat->id);

            return $geste;
        }, 3);
    }
}
