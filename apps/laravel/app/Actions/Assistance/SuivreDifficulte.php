<?php

namespace App\Actions\Assistance;

use App\Enums\RoleEcole;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SuivreDifficulte
{
    /** @param array<string,mixed> $champs */
    public function ouvrir(User $demandeur, array $champs): AccessCase
    {
        return DB::transaction(function () use ($demandeur, $champs): AccessCase {
            $personne = User::query()->lockForUpdate()->findOrFail($demandeur->id);
            $topic = $champs['motif'];
            $scolaire = in_array($topic, ['acces', 'depart'], true);
            abort_unless($personne->hasVerifiedEmail() || $topic === 'compte', 403);
            $mandat = $scolaire && isset($champs['mandat']) ? $personne->schoolMemberships()->findOrFail($champs['mandat']) : null;
            $invitation = $scolaire && isset($champs['invitation']) ? SchoolInvitation::query()
                ->addressedTo($personne->email, $personne->id)->findOrFail($champs['invitation']) : null;
            $site = null;
            if ($scolaire) {
                if (isset($champs['numero'])) {
                    $site = Campus::query()->publiques()->where('public_number', $champs['numero'])->first();
                    if (! $site) {
                        throw ValidationException::withMessages(['numero' => 'Vérifiez le numéro de la fiche publique ou choisissez un accès de votre compte.']);
                    }
                } else {
                    $site = $mandat->campus ?? $invitation?->campus;
                }
                if (! $site && ! $mandat && ! $invitation) {
                    throw ValidationException::withMessages(['numero' => 'Choisissez une fonction, une invitation ou le numéro public du site.']);
                }
            }
            $cles = ['user_id' => $personne->id, 'topic' => $topic, 'campus_id' => $site?->id,
                'membership_id' => $mandat?->id, 'invitation_id' => $invitation?->id];
            $ouverte = AccessCase::query()->where($cles)->whereIn('status', AccessCase::OUVERTES)->first();
            if ($ouverte) {
                return $ouverte;
            }
            $cas = new AccessCase;
            $cas->forceFill($cles)->save();
            $cas->tracer($personne, 'ouvrir');

            return $cas;
        }, 3);
    }

    /** @param array<string,mixed> $champs */
    public function agir(User $acteur, string $id, array $champs, string $file, ?string $direction = null): void
    {
        DB::transaction(function () use ($acteur, $id, $champs, $file, $direction): void {
            $personne = User::query()->sharedLock()->findOrFail($acteur->id);
            $cas = AccessCase::query()->lockForUpdate()->findOrFail($id);
            $geste = $champs['geste'];
            if ($file === 'auteur') {
                abort_unless($personne->id === $cas->user_id && $geste === 'retirer', 404);
            } else {
                abort_unless(AccessCase::query()->dansLaFile($file)->whereKey($id)->exists() && $cas->user_id !== $personne->id, 404);
                if ($file === 'direction') {
                    $mandat = SchoolMembership::query()->disponibles($personne)->where('role', RoleEcole::Directeur)->sharedLock()->findOrFail($direction);
                    abort_unless(AccessCase::query()->pourDirection($mandat)->whereKey($id)->exists(), 404);
                } else {
                    abort_unless($personne->peutEnInterne($file === 'assistance' ? 'assister' : 'acces'), 403);
                }
            }
            abort_unless(in_array($cas->status, AccessCase::OUVERTES, true) && $cas->revision === (int) $champs['revision'], 409);
            if ($geste === 'retirer' && $file === 'auteur') {
                $cas->status = 'retiree';
            } elseif ($file === 'assistance' && in_array($geste, ['acces', 'direction'], true)) {
                if ($geste === 'direction') {
                    $site = Campus::query()->ouvert()->sharedLock()->findOrFail($cas->campus_id);
                    abort_unless(in_array($cas->topic, ['acces', 'depart'], true) && SchoolMembership::query()->where('role', RoleEcole::Directeur)
                        ->open()->covering($site)->where('user_id', '!=', $cas->user_id)->exists(), 409);
                }
                $cas->queue = $geste;
                $cas->status = 'transmise';
            } elseif ($geste === 'repondre' && isset($cas->reponses()[$champs['reponse'] ?? ''])) {
                $cas->answer = $champs['reponse'];
                $cas->queue = $file;
                $cas->status = 'repondue';
            } else {
                abort(409);
            }
            $cas->revision++;
            $cas->save();
            $cas->tracer($personne, $geste);
        }, 3);
    }
}
