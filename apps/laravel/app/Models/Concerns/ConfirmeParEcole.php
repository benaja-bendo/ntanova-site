<?php

namespace App\Models\Concerns;

use App\Actions\Pages\ConflitElement;
use App\Models\CampusSectionProposal;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\Enseignement;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Une correction que NTanova prépare pour une école qui a un compte : l'école la confirme ou la refuse, puis NTanova publie.
 * L'échéance dit que l'école devait répondre ; elle reste une fois la réponse donnée, et marque la demande pour toujours.
 *
 * @property Carbon|null $confirmation_due_at
 */
trait ConfirmeParEcole
{
    use SuitAffichage {
        etat as private etatCommun;
    }

    public const JOURS_POUR_REPONDRE = 30;

    /** Ce que lit NTanova après l'envoi. */
    public const ENVOYEE = 'C’est envoyé à l’école. La page ne change pas tant qu’elle n’a pas confirmé.';

    /** Ce que lit l'école après sa réponse. */
    public const REPONSES = [
        'confirmer' => 'Merci, c’est confirmé. NTanova va mettre la page à jour. Vous verrez ici quand ce sera fait.',
        'refuser' => 'Merci. La page ne change pas. NTanova a reçu votre raison.',
    ];

    /** Une réponse négative ou un silence reste au tableau de bord de NTanova pendant ce temps. */
    public const JOURS_A_LIRE = 14;

    protected function initializeConfirmeParEcole(): void
    {
        $this->mergeCasts(['confirmation_due_at' => 'datetime']);
    }

    /** Ce que l'école peut lire : ses propres demandes, et celles que NTanova lui a envoyées.
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function pourEcole(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereNotNull('membership_id')->orWhereNotNull('confirmation_due_at'));
    }

    /** L'école n'a pas répondu à temps.
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function sansReponse(Builder $query): void
    {
        $query->where('status', 'a_confirmer')->where('confirmation_due_at', '<=', now());
    }

    /** Ce qui attend l'école, et ce qu'elle vient de refuser ou de laisser sans réponse.
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function chezEcole(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->where('status', 'a_confirmer')->orWhere(fn (Builder $r) => $r->whereNotNull('confirmation_due_at')
            ->whereIn('status', ['refusee', 'sans_reponse'])->where('updated_at', '>=', now()->subDays(self::JOURS_A_LIRE))));
    }

    public function envoyerAEcole(): void
    {
        $this->status = 'a_confirmer';
        $this->confirmation_due_at = now()->addDays(self::JOURS_POUR_REPONDRE);
    }

    /** NTanova l'a préparée : l'accord de l'école n'en fait pas une déclaration de l'école. */
    public function assistee(): bool
    {
        return $this->confirmation_due_at !== null;
    }

    /** L'école l'a écrite elle-même. */
    public function parEcole(): bool
    {
        return $this->membership_id !== null && ! $this->assistee();
    }

    public function visibleParEcole(): bool
    {
        return $this->membership_id !== null || $this->assistee();
    }

    /**
     * Qui publie : une autre personne que celles qui ont écrit et confirmé. Quand l'école a confirmé, elle est cette autre
     * personne : l'auteur habilité à publier sans collègue publie alors sa propre correction.
     */
    public function publiablePar(User $agent): bool
    {
        return ! $this->participe($agent)
            || ($this->assistee() && $this->confirmed_by !== $agent->id && $agent->peutEnInterne('publier_sans_compte'));
    }

    /** @throws ValidationException Rien ne se publie sans la réponse attendue, même en appelant l'adresse à la main. */
    public function exigerDecision(int $revision): void
    {
        if ($this->status === 'a_confirmer') {
            throw ValidationException::withMessages(['demande' => 'L’école n’a pas encore confirmé cette correction. Rien n’a été publié.']);
        }
        $decidee = $this->assistee()
            ? $this->status === 'confirmee' && $this->confirmed_by !== null
            : $this->status === 'acceptee' && $this->decided_by !== null && $this->decided_at !== null;
        if (! $decidee || $this->revision !== $revision) {
            ConflitElement::dejaTraitee($this->etat());
        }
    }

    /** La même personne renvoie la réponse qu'elle vient de donner : rien à refaire. */
    public function dejaRepondu(User $acteur, string $geste, int $revision): bool
    {
        return $this->assistee() && $revision === $this->revision - 1 && match ($geste) {
            'confirmer' => $this->status === 'confirmee' && $this->confirmed_by === $acteur->id,
            'refuser' => $this->status === 'refusee' && $this->decided_by === $acteur->id,
            default => false,
        };
    }

    /** L'accord de l'école garde le mandat de la personne et sa version : un accès retiré ensuite arrête la publication. */
    public function noterAccordDeEcole(User $acteur, SchoolMembership $mandat): void
    {
        if (! $this->confirmation_due_at?->isFuture()) {
            throw ValidationException::withMessages(['demande' => 'Le délai de 30 jours est passé : la page ne change pas. NTanova peut vous renvoyer cette demande.']);
        }
        $this->confirmed_by = $acteur->id;
        $this->membership_id = $mandat->id;
        $this->membership_revision = $mandat->revision;
        $this->function_revision = $mandat->fonction?->revision;
        $this->status = 'confirmee';
    }

    /** L'accès qui a servi à répondre, s'il vaut encore tel quel : suspendu, terminé ou modifié depuis, il ne porte plus la réponse. */
    public function mandatEncoreValable(?User $auteur): ?SchoolMembership
    {
        $actif = $auteur ? SchoolMembership::query()->disponibles($auteur)->sharedLock()->find($this->membership_id) : null;
        if ($actif?->school_function_id) {
            $actif->setRelation('fonction', SchoolFunction::query()->sharedLock()->findOrFail($actif->school_function_id));
        }

        return $actif && $actif->revision === $this->membership_revision && $actif->fonction?->revision === $this->function_revision ? $actif : null;
    }

    /** @param array<string,mixed> $champs */
    public function noterRefusDeEcole(User $acteur, array $champs): void
    {
        $this->refuser($acteur, Validator::make($champs, ['message' => 'required|string|max:500'], [
            'message.required' => 'Dites à NTanova pourquoi vous refusez.',
        ])->validate()['message']);
    }

    /** L'école avait dit oui, puis change d'avis avant la publication : NTanova lit un refus, pas un abandon. */
    public function retirerAccordDeEcole(User $acteur): void
    {
        $this->confirmed_by = null;
        $this->membership_id = null;
        $this->membership_revision = null;
        $this->function_revision = null;
        $this->refuser($acteur, null);
    }

    /** Un accord retiré n'a pas de raison écrite par l'école : il se dit avec sa date, jamais comme ses mots. */
    public function accordRetire(bool $ecole = false): ?string
    {
        if ($this->status !== 'refusee' || $this->decided_at === null || (Arr::last($this->dialogue ?? [])['geste'] ?? null) !== 'retirer_accord') {
            return null;
        }

        return ($ecole ? 'Vous avez retiré votre accord le ' : 'L’école a retiré son accord le ').Enseignement::date($this->decided_at).'.';
    }

    /** Ce que l'école a écrit en refusant, et rien d'autre. */
    public function raisonDuRefus(): ?string
    {
        $dernier = Arr::last($this->dialogue ?? []);

        return $this->status === 'refusee' && ($dernier['geste'] ?? null) === 'refuser' ? $dernier['texte'] : null;
    }

    private function refuser(User $acteur, ?string $raison): void
    {
        $this->dialogue = [...($this->dialogue ?? []), $raison === null ? ['geste' => 'retirer_accord', 'texte' => ''] : ['geste' => 'refuser', 'texte' => $raison]];
        $this->decided_by = $acteur->id;
        $this->decided_at = now();
        $this->status = 'refusee';
    }

    public function etat(bool $ecole = false): string
    {
        return match (true) {
            $this->accordRetire() !== null => $ecole ? 'Accord retiré' : 'Accord retiré par l’école',
            $this->status === 'refusee' && $this->assistee() => $ecole ? 'Refusée par votre école' : 'Refusée par l’école',
            $this->status === 'retiree' && $this->assistee() => 'Annulée par NTanova',
            default => $this->etatCommun($ecole),
        };
    }

    /** Ce que NTanova lit quand l'école vient de répondre à sa question. Une réponse ancienne n'a pas gardé son jour. */
    public function reponseDeEcole(): ?string
    {
        $dernier = Arr::last($this->dialogue ?? []);
        if (! $this->parEcole() || $this->status !== 'envoyee' || ($dernier['geste'] ?? null) !== 'repondre') {
            return null;
        }

        return 'L’école a répondu'.(isset($dernier['le']) ? ' le '.Enseignement::date($dernier['le']) : '');
    }

    /** @return list<array{geste:string,texte:string,le?:string}> L'école ne lit jamais ce que NTanova s'est dit avant de lui écrire. */
    public function echanges(bool $ecole = false): array
    {
        return array_values(array_filter($this->dialogue ?? [],
            fn (array $echange): bool => ! in_array($echange['geste'], ['retirer_accord', CampusSectionProposal::NOUVEAU_NUMERO], true) && (! $ecole || $this->parEcole() || ($this->assistee() && $echange['geste'] === 'refuser'))));
    }
}
