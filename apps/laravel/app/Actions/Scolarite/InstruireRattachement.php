<?php

namespace App\Actions\Scolarite;

use App\Enums\PermissionEcole;
use App\Models\AcademicLink;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\SchoolMembership;
use App\Models\StudentRecord;
use App\Models\User;
use App\Support\DatesScolaires;
use App\Support\ServicesScolaires;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InstruireRattachement
{
    public function __construct(private PerimetreScolaire $perimetre, private LienFamilial $famille) {}

    /** @param array<string,mixed> $champs */
    public function demander(User $personne, array $champs, string $role = 'etudiant'): AcademicLink
    {
        $this->verifierService($role);

        return DB::transaction(function () use ($personne, $champs, $role): AcademicLink {
            $compte = User::query()->whereNotNull('email_verified_at')->lockForUpdate()->findOrFail($personne->id);
            $site = Campus::query()->ouvert()->publiques()->sharedLock()->findOrFail($champs['site']);
            GererInscription::verifierAnnee($champs['annee']);
            $demande = $this->dossier($compte, $site, $champs['annee'], $champs['reference'], $role);
            if (! $demande->exists) {
                $demande->save();
                $demande->tracer($compte, 'demander');
            }

            return $demande;
        }, 3);
    }

    /** @param array<string,mixed> $champs */
    public function repondre(User $personne, string $id, array $champs, string $role = 'etudiant'): void
    {
        $this->verifierService($role);
        DB::transaction(function () use ($personne, $id, $champs, $role): void {
            $compte = User::query()->whereNotNull('email_verified_at')->lockForUpdate()->findOrFail($personne->id);
            $item = AcademicLink::query()->where('user_id', $compte->id)->where('kind', $role)->lockForUpdate()->findOrFail($id);
            $this->controlerVersion($item, $champs);
            if ($champs['geste'] === 'retirer') {
                // Après la fin de l'inscription, il n'y a plus d'accès courant à rendre : les archives restent possibles.
                $item->retirer($compte, $item->accepted_at && $item->inscription->terminee() ? 'termine' : 'retire');

                return;
            }
            if ($champs['geste'] === 'accepter' && $item->status === 'invitation') {
                abort_if($item->verified_by === $compte->id, 403);
                abort_if($item->invitationEchue(), 409);
                $mandat = SchoolMembership::query()->findOrFail($item->membership_id);
                $this->perimetre->exiger($mandat->user, $mandat->id, $item->campus_id, PermissionEcole::DeciderLien);
                $inscription = $this->inscription($item, $item->enrollment_id);
                $this->verifierBeneficiaire($item, $inscription);
                $this->famille->verifierIndependance($mandat->user, $inscription);
                if ($role === 'famille') {
                    $decision = $item->autorisationFamiliale()->firstOrFail();
                    abort_if($decision->aReexaminer(), 409);
                }
                $item->status = 'actif';
                $item->accepted_at = now();
            } elseif ($champs['geste'] === 'repondre' && $item->status === 'precision' && filled($champs['message'] ?? null)) {
                $item->dialogue = [...$item->dialogue, ['texte' => $champs['message'], 'auteur' => 'Vous']];
                $item->status = 'demande';
            } else {
                abort(409);
            }
            $item->revision++;
            $item->save();
            $item->tracer($compte, $champs['geste']);
        }, 3);
    }

    /** @param array<string,mixed> $champs */
    public function inviter(User $acteur, string $mandatId, string $siteId, string $id, array $champs, string $role = 'etudiant'): AcademicLink
    {
        $this->verifierService($role);

        return DB::transaction(function () use ($acteur, $mandatId, $siteId, $id, $champs, $role): AcademicLink {
            [$mandat,$site] = $this->perimetre->exiger($acteur, $mandatId, $siteId, PermissionEcole::DeciderLien);
            $compte = User::query()->whereNotNull('email_verified_at')->whereRaw('lower(email)=?', [strtolower(trim($champs['email']))])->lockForUpdate()->first();
            if (! $compte) {
                throw ValidationException::withMessages(['email' => 'Demandez à la personne de confirmer son compte et de présenter sa demande.']);
            }
            abort_if($compte->id === $acteur->id, 403);
            $inscription = Enrollment::query()->where('campus_id', $siteId)->lockForUpdate()->findOrFail($id);
            abort_if($inscription->terminee(), 409);
            $item = $this->dossier($compte, $site, $inscription->school_year, $inscription->dossier->reference, $role);
            $ouvert = $item->exists && $item->enrollment_id === $id && in_array($item->status, ['actif', 'invitation'], true);
            // Une invitation dont l'auteur ne peut plus agir n'est plus acceptable : elle se refait au nom de la personne qui invite.
            $orpheline = $ouvert && $item->status === 'invitation'
                && ! SchoolMembership::query()->autorise($item->mandat->user, PermissionEcole::DeciderLien, $item->mandat)->covering($site)->exists();
            if ($ouvert && ! $orpheline) {
                if ($role === 'famille') {
                    $this->famille->exigerMemePerimetre($item, $champs);
                }

                return $item;
            }
            abort_if($item->exists && ! $orpheline && ! in_array($item->status, ['demande', 'precision'], true), 409);
            $this->lier($acteur, $mandat, $item, $inscription, $champs, true);

            return $item;
        }, 3);
    }

    /** @param array<string,mixed> $champs */
    public function traiter(User $acteur, string $mandatId, string $siteId, string $id, array $champs, string $role = 'etudiant'): void
    {
        $this->verifierService($role);
        DB::transaction(function () use ($acteur, $mandatId, $siteId, $id, $champs, $role): void {
            [$mandat,$site] = $this->perimetre->exiger($acteur, $mandatId, $siteId, PermissionEcole::DeciderLien);
            $item = AcademicLink::query()->where('campus_id', $siteId)->where('kind', $role)->lockForUpdate()->findOrFail($id);
            abort_if($item->user_id === $acteur->id, 403);
            $this->controlerVersion($item, $champs);
            // Une demande pas encore rattachée vise déjà un dossier par sa référence.
            $concernee = $item->inscription ?? Enrollment::query()->where('institution_id', $site->institution_id)
                ->whereHas('dossier', fn (Builder $q) => $q->where('reference', $item->reference))->first();
            if ($concernee) {
                $this->famille->verifierIndependance($acteur, $concernee);
            }
            if ($role === 'famille' && $champs['geste'] === 'suspendre') {
                abort_unless($item->status === 'actif', 409);
                $item->status = 'suspendu';
                $item->revision++;
                $item->save();
                $item->tracer($acteur, 'contestation');

                return;
            }
            if ($role === 'famille' && $champs['geste'] === 'accepter' && in_array($item->status, ['actif', 'suspendu'], true)) {
                abort_unless($item->enrollment_id === $champs['inscription'], 404);
                $this->lier($acteur, $mandat, $item, $this->inscription($item, $champs['inscription']), $champs, false);

                return;
            }
            if ($champs['geste'] === 'retirer') {
                $item->retirer($acteur);

                return;
            }
            abort_unless(in_array($item->status, ['demande', 'precision'], true), 409);
            if ($champs['geste'] === 'accepter' && $item->status === 'demande' && isset($champs['inscription'])) {
                $this->lier($acteur, $mandat, $item, $this->inscription($item, $champs['inscription']), $champs, false);

                return;
            }
            abort_unless(filled($champs['message'] ?? null), 422);
            $item->status = match ($champs['geste']) {
                'preciser' => 'precision',
                'refuser' => 'refuse',
                default => abort(409),
            };
            $item->dialogue = [...$item->dialogue, ['texte' => $champs['message'], 'auteur' => 'École']];
            $item->revision++;
            $item->save();
            $item->tracer($acteur, $champs['geste']);
        }, 3);
    }

    private function dossier(User $compte, Campus $site, string $annee, string $reference, string $role): AcademicLink
    {
        $cles = ['user_id' => $compte->id, 'campus_id' => $site->id, 'kind' => $role, 'school_year' => $annee, 'request_key' => AcademicLink::cle($reference)];
        $existant = AcademicLink::query()->where($cles)->whereIn('status', AcademicLink::OUVERTS)->lockForUpdate()->first();
        if ($existant?->invitationEchue()) {
            $existant->retirer(null);
        } elseif ($existant?->status === 'actif' && $existant->inscription->terminee()) {
            $existant->retirer(null, 'termine');
        } elseif ($existant) {
            return $existant;
        }

        return (new AcademicLink)->forceFill([...$cles, 'reference' => strtoupper(trim($reference)), 'dialogue' => []]);
    }

    private function inscription(AcademicLink $item, string $id): Enrollment
    {
        $inscription = Enrollment::query()->where('campus_id', $item->campus_id)->where('school_year', $item->school_year)
            ->whereHas('dossier', fn (Builder $q) => $q->where('reference', $item->reference))->lockForUpdate()->findOrFail($id);
        abort_if($inscription->terminee(), 409);

        return $inscription;
    }

    private function verifierBeneficiaire(AcademicLink $item, Enrollment $inscription): void
    {
        $dossier = StudentRecord::query()->lockForUpdate()->findOrFail($inscription->student_record_id);
        if (AcademicLink::query()->where('user_id', $item->user_id)->where('kind', '!=', $item->kind)
            ->whereHas('inscription', fn (Builder $q) => $q->where('student_record_id', $dossier->id))
            ->where(fn ($q) => $q->whereNotNull('accepted_at')->orWhere(fn ($q) => $q->where('status', 'invitation')->where('invitation_expires_at', '>', now())))->exists()) {
            throw ValidationException::withMessages(['inscription' => 'Faites vérifier l’identité. Le même compte ne peut pas représenter son propre dossier.']);
        }
        if ($item->kind === 'etudiant') {
            $echues = AcademicLink::query()->where('kind', 'etudiant')->where('status', 'invitation')->where('invitation_expires_at', '<=', now())
                ->whereHas('inscription', fn (Builder $q) => $q->where('student_record_id', $dossier->id))->orderBy('id')->lockForUpdate()->get();
            foreach ($echues as $echue) {
                $echue->retirer(null);
            }
        }
        if ($item->kind === 'etudiant' && AcademicLink::query()->where('kind', 'etudiant')->where('user_id', '!=', $item->user_id)
            ->whereHas('inscription', fn (Builder $q) => $q->where('student_record_id', $dossier->id))
            ->where(fn ($q) => $q->whereNotNull('accepted_at')->orWhere('status', 'invitation'))->exists()) {
            throw ValidationException::withMessages(['inscription' => 'Ce dossier est déjà lié à un autre compte. Faites vérifier l’identité.']);
        }
    }

    /** @param array<string,mixed> $champs */
    private function lier(User $acteur, SchoolMembership $mandat, AcademicLink $item, Enrollment $inscription, array $champs, bool $invitation): void
    {
        if (! isset(AcademicLink::METHODES[$champs['methode'] ?? '']) || ! in_array($champs['verification'] ?? null, [true, 1, '1', 'on'], true)) {
            throw ValidationException::withMessages(['verification' => 'Vérifiez le lien auprès de l’école en plus de la référence du dossier.']);
        }
        abort_unless(User::query()->whereKey($item->user_id)->whereNotNull('email_verified_at')->sharedLock()->exists(), 409);
        $this->verifierBeneficiaire($item, $inscription);
        $this->famille->verifierIndependance($acteur, $inscription);
        $item->verified_by = $acteur->id;
        $item->membership_id = $mandat->id;
        $item->method = $champs['methode'];
        $item->verified_at = now();
        $item->enrollment_id = $inscription->id;
        $item->invitation_expires_at = $invitation ? DatesScolaires::limiteInvitation($champs['repondre_avant'], $inscription->ends_at, $mandat->ends_at) : null;
        $item->status = $invitation ? 'invitation' : 'actif';
        $item->accepted_at = $invitation ? null : ($item->accepted_at ?? now());
        if ($item->exists) {
            $item->revision++;
        }
        $item->save();
        if ($item->kind === 'famille') {
            $this->famille->decider($item, $inscription, $champs);
        }
        $item->tracer($acteur, $invitation ? 'inviter' : 'accepter');
    }

    /** @param array<string,mixed> $champs */
    private function controlerVersion(AcademicLink $item, array $champs): void
    {
        abort_unless(in_array($item->status, AcademicLink::OUVERTS, true) && $item->revision === (int) $champs['revision'], 409);
    }

    private function verifierService(string $role): void
    {
        abort_unless(in_array($role, ['etudiant', 'famille'], true), 404);
        ServicesScolaires::exiger($role);
    }
}
