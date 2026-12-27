<?php

namespace App\Actions\Ecoles;

use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DemanderRepresentation
{
    /** @param array<string,mixed> $champs */
    public function handle(User $acteur, array $champs): RepresentationRequest
    {
        return DB::transaction(function () use ($acteur, $champs): RepresentationRequest {
            $acteur = User::query()->lockForUpdate()->findOrFail($acteur->id);
            abort_unless($acteur->hasVerifiedEmail(), 403);
            $role = RoleEcole::from($champs['role']);
            abort_unless(in_array($role, [RoleEcole::GestionnaireDePage, RoleEcole::Directeur], true), 403);
            $declaration = isset($champs['signalement']) ? SchoolReport::query()->where('origin', 'direction')->where('author_id', $acteur->id)
                ->where('status', 'rattache')->sharedLock()->findOrFail($champs['signalement']) : null;
            $sites = Campus::query()->demandables()->lockForUpdate();
            $site = $declaration ? $sites->findOrFail($declaration->campus_id) : $sites->publiques()->where('public_number', $champs['numero'])->firstOrFail();
            if ($site->private_status !== 'ouvert') {
                throw ValidationException::withMessages(['role' => 'L’espace de cette école est fermé pour le moment : votre demande n’est pas partie.']);
            }
            if (SchoolInvitation::query()->pending()->addressedTo($acteur->email, $acteur->id)->where('role', $role)
                ->where('institution_id', $site->institution_id)->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))->exists()
                || SchoolMembership::query()->nonEchus()->covering($site)->where('user_id', $acteur->id)->where('role', $role)->exists()) {
                throw ValidationException::withMessages(['role' => 'Vérifiez vos invitations ou vos fonctions existantes dans Mon compte.']);
            }
            $demande = RepresentationRequest::query()->ouvertes()->where('campus_id', $site->id)->where('role', $role)->where('user_id', $acteur->id)->first();
            if ($demande) {
                return $demande;
            }
            $demande = new RepresentationRequest;
            $demande->user_id = $acteur->id;
            $demande->campus_id = $site->id;
            $demande->school_report_id = $declaration?->id;
            $demande->role = $role;
            $demande->dialogue = [['texte' => $champs['message'], 'auteur' => 'Demandeur', 'le' => now()->toIso8601String()]];
            $demande->save();
            $demande->tracer($acteur, 'demander');

            return $demande;
        });
    }
}
