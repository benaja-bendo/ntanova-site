<?php

namespace App\Actions\Relais;

use App\Enums\Role;
use App\Models\RelayApplication;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class GererCandidature
{
    public function postuler(User $compte): RelayApplication
    {
        return DB::transaction(function () use ($compte): RelayApplication {
            $candidat = User::query()->lockForUpdate()->findOrFail($compte->id);
            abort_unless($candidat->hasVerifiedEmail(), 403);
            $precedente = RelayApplication::query()->where('user_id', $candidat->id)->orderByDesc('id')->first();
            abort_if($candidat->estRelais() || $precedente?->status === 'suspendue', 409);
            if ($precedente?->status === 'attente') {
                return $precedente;
            }
            $demande = new RelayApplication;
            $demande->user_id = $candidat->id;
            $demande->save();
            $demande->tracer($candidat, 'postuler');

            return $demande;
        }, 3);
    }

    /** Une reprise de l'ancien système peut apporter un relais sans candidature Laravel. */
    public function suspendreExistant(User $acteur, string $compte, string $message): void
    {
        DB::transaction(function () use ($acteur, $compte, $message): void {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('acces') && $agent->id !== $compte && filled($message), 403);
            $candidat = User::query()->lockForUpdate()->findOrFail($compte);
            abort_unless($candidat->estRelais() && ! RelayApplication::query()->where('user_id', $compte)->whereIn('status', ['attente', 'acceptee'])->exists(), 409);
            $candidat->removeRole(Role::Relais);
            $item = new RelayApplication;
            $item->user_id = $compte;
            $item->status = 'suspendue';
            $item->decided_by = $agent->id;
            $item->decided_at = now();
            $item->answer = $message;
            $item->save();
            $item->tracer($agent, 'suspendre_existant');
        }, 3);
    }

    public function traiter(User $acteur, string $id, string $geste, int $revision, ?string $message = null): void
    {
        DB::transaction(function () use ($acteur, $id, $geste, $revision, $message): void {
            $auteur = User::query()->sharedLock()->findOrFail($acteur->id);
            $item = RelayApplication::query()->lockForUpdate()->findOrFail($id);
            if ($geste === 'retirer') {
                abort_unless($item->user_id === $auteur->id, 404);
            } else {
                abort_unless($item->user_id !== $auteur->id && $auteur->peutEnInterne('acces'), 403);
            }
            abort_unless($revision === $item->revision, 409);
            $candidat = User::query()->lockForUpdate()->findOrFail($item->user_id);
            abort_if(RelayApplication::query()->where('user_id', $item->user_id)->where('id', '>', $item->id)->exists(), 409);
            $actif = $candidat->estRelais();
            $suivant = match (true) {
                $item->status === 'attente' && $geste === 'retirer' => 'retiree',
                $item->status === 'attente' && $geste === 'refuser' && ! $actif && filled($message) => 'refusee',
                $item->status === 'attente' && $geste === 'accepter' && ! $actif => 'acceptee',
                $item->status === 'suspendue' && $geste === 'retablir' && ! $actif => 'acceptee',
                $item->status === 'acceptee' && $geste === 'suspendre' && $actif && filled($message) => 'suspendue',
                default => abort(409),
            };
            if ($suivant === 'acceptee') {
                abort_unless($candidat->hasVerifiedEmail(), 409);
                $candidat->assignRole(Role::Relais->preparer());
            } elseif ($suivant === 'suspendue') {
                $candidat->removeRole(Role::Relais);
            }
            if ($geste !== 'retirer') {
                $item->decided_by = $auteur->id;
                $item->decided_at = now();
                $item->answer = $message;
            }
            $item->status = $suivant;
            $item->revision++;
            $item->save();
            $item->tracer($auteur, $geste);
        }, 3);
    }
}
