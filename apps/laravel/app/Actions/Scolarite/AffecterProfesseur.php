<?php

namespace App\Actions\Scolarite;

use App\Enums\PermissionEcole;
use App\Models\AcademicGroup;
use App\Models\SchoolMembership;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Support\DatesScolaires;
use App\Support\ServicesScolaires;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AffecterProfesseur
{
    public function __construct(private PerimetreScolaire $perimetre) {}

    /** @param array<string,mixed> $champs */
    public function proposer(User $acteur, string $mandatId, string $siteId, array $champs): TeachingAssignment
    {
        ServicesScolaires::exiger('professeur');

        return DB::transaction(function () use ($acteur, $mandatId, $siteId, $champs): TeachingAssignment {
            [$mandat] = $this->perimetre->exiger($acteur, $mandatId, $siteId, PermissionEcole::AffecterProfesseur);
            $destinataire = User::query()->whereNotNull('email_verified_at')->whereRaw('lower(email)=?', [strtolower(trim($champs['email']))])->lockForUpdate()->first();
            if (! $destinataire) {
                throw ValidationException::withMessages(['email' => 'Demandez au professeur de confirmer son compte.']);
            }
            abort_if($destinataire->is($acteur), 403);
            $groupe = AcademicGroup::query()->where('campus_id', $siteId)->lockForUpdate()->findOrFail($champs['groupe']);
            $debut = DatesScolaires::aMinuit($champs['debut']);
            $fin = DatesScolaires::aMinuit($champs['fin']);
            $limite = DatesScolaires::limiteInvitation($champs['repondre_avant'], $fin, $mandat->ends_at);
            $matiere = Str::squish($champs['matiere']);
            $droits = array_values(array_intersect(array_keys(TeachingAssignment::DROITS), $champs['droits']));
            if ($debut->gte($fin) || $matiere === '' || ! $droits || count($droits) !== count($champs['droits'])) {
                throw ValidationException::withMessages(['droits' => 'Vérifiez la période, la matière et les gestes confiés.']);
            }
            // Une orthographe différente de la même matière ne crée pas une deuxième feuille.
            $cours = TeachingAssignment::query()->where('academic_group_id', $groupe->id)->whereRaw('lower(subject)=lower(?)', [$matiere]);
            $matiere = (clone $cours)->value('subject') ?? $matiere;
            $existant = $cours->where('user_id', $destinataire->id)->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNotNull('accepted_at')->orWhere('invitation_expires_at', '>', now()))
                ->where('starts_at', '<', $fin)->where('ends_at', '>', $debut)->lockForUpdate()->first();
            if ($existant) {
                if ($existant->starts_at->eq($debut) && $existant->ends_at->eq($fin) && $existant->permissions === $droits &&
                    $existant->membership_id === $mandat->id && $existant->invitation_expires_at->eq($limite)) {
                    return $existant;
                }
                throw ValidationException::withMessages(['groupe' => 'Une affectation de ce professeur existe déjà pour ce cours sur cette période. Examinez-la avant de la remplacer.']);
            }
            $affectation = new TeachingAssignment;
            $affectation->forceFill(['user_id' => $destinataire->id, 'assigned_by' => $acteur->id, 'membership_id' => $mandat->id,
                'academic_group_id' => $groupe->id, 'subject' => $matiere, 'permissions' => $droits, 'starts_at' => $debut, 'ends_at' => $fin,
                'invitation_expires_at' => $limite])->save();
            $affectation->tracer($acteur, 'proposer');

            return $affectation;
        }, 3);
    }

    public function retirer(User $acteur, string $mandatId, string $siteId, string $id, int $revision): void
    {
        ServicesScolaires::exiger('professeur');
        DB::transaction(function () use ($acteur, $mandatId, $siteId, $id, $revision): void {
            $this->perimetre->exiger($acteur, $mandatId, $siteId, PermissionEcole::AffecterProfesseur);
            $cours = TeachingAssignment::query()->whereHas('groupe', fn ($g) => $g->where('campus_id', $siteId))->lockForUpdate()->findOrFail($id);
            $this->verifier($cours, $revision);
            $cours->retirer($acteur);
        }, 3);
    }

    public function repondre(User $personne, string $id, string $geste, int $revision): void
    {
        ServicesScolaires::exiger('professeur');
        DB::transaction(function () use ($personne, $id, $geste, $revision): void {
            $compte = User::query()->whereNotNull('email_verified_at')->lockForUpdate()->findOrFail($personne->id);
            $cours = TeachingAssignment::query()->where('user_id', $compte->id)->lockForUpdate()->findOrFail($id);
            $this->verifier($cours, $revision);
            if ($geste === 'retirer') {
                $cours->retirer($compte);

                return;
            }
            abort_unless($geste === 'accepter' && ! $cours->accepted_at && $cours->invitation_expires_at->isFuture(), 409);
            $mandat = SchoolMembership::query()->where('user_id', $cours->assigned_by)->findOrFail($cours->membership_id);
            $this->perimetre->exiger($mandat->user, $mandat->id, $cours->groupe->campus_id, PermissionEcole::AffecterProfesseur);
            abort_unless($cours->invitation_expires_at->isFuture(), 409);
            $cours->accepted_at = now();
            $cours->revision++;
            $cours->save();
            $cours->tracer($compte, 'accepter');
        }, 3);
    }

    private function verifier(TeachingAssignment $cours, int $revision): void
    {
        abort_if($cours->revision !== $revision || $cours->revoked_at !== null || ! $cours->ends_at->isFuture(), 409);
    }
}
