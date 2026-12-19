<?php

namespace App\Actions\Mandats;

use App\Actions\Gouvernance\PasserDirection;
use App\Actions\Invitations\ClotureInvitation;
use App\Actions\Scolarite\AccesScolaires;
use App\Enums\RoleEcole;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolOwnership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class QuitterEcole
{
    public function __construct(private RetirerMandat $retirer, private ClotureInvitation $cloture, private PasserDirection $direction, private AccesScolaires $scolarite) {}

    /** @return array<string,mixed> */
    public function handle(User $personne, string $ecoleId, ?string $seul, ?string $confirmation = null): array
    {
        return DB::transaction(function () use ($personne, $ecoleId, $seul, $confirmation): array {
            $compte = User::query()->lockForUpdate()->findOrFail($personne->id);
            $ecole = Institution::query()->lockForUpdate()->findOrFail($ecoleId);
            $mandats = $compte->schoolMemberships()->where('institution_id', $ecoleId)->whereNull('revoked_at')
                ->when($seul, fn ($q) => $q->whereKey($seul))->with(['campus', 'fonction'])->orderBy('id')->lockForUpdate()->get();
            if ($seul && $mandats->isEmpty()) {
                abort(404);
            }
            $titres = $seul ? collect() : SchoolOwnership::query()->where('user_id', $compte->id)->where('institution_id', $ecoleId)
                ->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->get();
            $invitations = SchoolInvitation::query()->pending()->addressedTo($compte->email, $compte->id)->where('institution_id', $ecoleId)
                ->when($seul, fn ($q) => $q->where('role', $mandats->sole()->role)->where('campus_id', $mandats->sole()->campus_id)
                    ->where('school_function_id', $mandats->sole()->school_function_id))->orderBy('id')->lockForUpdate()->get();
            $envoyees = SchoolInvitation::query()->pending()->whereIn('inviter_membership_id', $mandats->modelKeys())->orderBy('id')->lockForUpdate()->get();
            $demandes = $seul ? collect() : RepresentationRequest::query()->ouvertes()->where('user_id', $compte->id)
                ->whereHas('campus', fn ($q) => $q->where('institution_id', $ecoleId))->orderBy('id')->lockForUpdate()->get();
            $liens = $seul ? collect() : $this->scolarite->aRetirer($compte, $ecoleId);
            abort_if($liens->isEmpty() && $mandats->isEmpty() && $titres->isEmpty() && $invitations->isEmpty() && $demandes->isEmpty(), 404);
            $preuve = hash_hmac('sha256', json_encode([$compte->id, $ecoleId, $seul, $mandats->pluck('revision', 'id'), $titres->pluck('id'),
                $invitations->modelKeys(), $envoyees->modelKeys(), $demandes->pluck('revision', 'id'), $liens->map(fn ($l) => [$l->getTable(), $l->id, $l->revision])], JSON_THROW_ON_ERROR), config('app.key'));
            if ($confirmation === null) {
                $directeur = $mandats->contains(fn ($m) => $m->role === RoleEcole::Directeur);
                $visibles = $this->scolarite->visibles($liens);

                return [...compact('ecole', 'seul', 'mandats', 'titres', 'invitations', 'envoyees', 'demandes', 'preuve', 'directeur'),
                    'liens' => $visibles, 'accesEnPause' => $visibles->count() < $liens->count()];
            }
            abort_unless(hash_equals($preuve, $confirmation), 409);
            $this->scolarite->fermer($compte, $liens);
            foreach ($invitations as $invitation) {
                $this->cloture->annuler($invitation, $compte, 'Départ de la personne invitée.', 'refuse');
            }
            foreach ($mandats as $mandat) {
                $this->retirer->handle($mandat, 'Restitution volontaire.', $compte);
            }
            foreach ($demandes as $demande) {
                $demande->status = 'retiree';
                $demande->revision++;
                $demande->save();
                $demande->tracer($compte, 'retirer');
            }
            foreach ($titres as $titre) {
                $this->direction->geler($ecoleId, $titre->campus_id, $compte);
                $titre->revoked_at = now();
                $titre->revoked_by = $compte->id;
                $titre->revocation_reason = 'Renonciation aux accès. Le titre juridique reste à examiner.';
                $titre->save();
                if (! GovernanceCase::query()->where('institution_id', $ecoleId)->where('campus_id', $titre->campus_id)->whereNull('closed_at')->exists()) {
                    $cas = new GovernanceCase;
                    $cas->institution_id = $ecoleId;
                    $cas->campus_id = $titre->campus_id;
                    $cas->opened_by = $compte->id;
                    $cas->reason = 'Départ du compte promoteur. Vérifier la représentation avant toute nomination.';
                    $cas->save();
                }
            }
            activity('acces')->performedOn($ecole)->causedBy($compte)->event($seul ? 'rendre' : 'quitter')
                ->withProperties(['mandats' => $mandats->count(), 'invitations' => $invitations->count(), 'titres' => $titres->count()])->log('Départ volontaire');

            return [];
        }, 3);
    }
}
