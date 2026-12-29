<?php

namespace App\Support;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Http\Middleware\ExigerAdministration;
use App\Models\AdminIntervention;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Gère la session d'intervention temporaire d'un administrateur dans l'espace d'une école.
 * L'administrateur reste toujours connecté sous son propre compte (aucune usurpation d'identité).
 */
final class InterventionAdmin
{
    public const CLE_SESSION = 'admin_intervention_id';

    public static function ouvrir(Request $request, User $admin, Campus $site, ?string $motif = null): AdminIntervention
    {
        abort_unless($admin->peutEnInterne('decider') && ExigerAdministration::estProuvee($request, $admin), 403);

        AdminIntervention::query()
            ->where('admin_user_id', $admin->id)
            ->whereNull('ended_at')
            ->update(['ended_at' => now()]);

        $aUnGarant = app(VerifierRepresentationSite::class)->aUnCompte($site);
        $motifPropre = $motif !== null && trim($motif) !== '' ? trim($motif) : null;

        $intervention = AdminIntervention::create([
            'admin_user_id' => $admin->id,
            'institution_id' => $site->institution_id,
            'campus_id' => $site->id,
            'mode' => $aUnGarant ? AdminIntervention::MODE_SUPPORT : AdminIntervention::MODE_GESTION,
            'scope' => AdminIntervention::SCOPE_TOUT,
            'reason' => $motifPropre,
            'started_at' => now(),
            'expires_at' => now()->addMinutes(AdminIntervention::DUREE_MINUTES),
        ]);

        $request->session()->put(self::CLE_SESSION, $intervention->id);

        activity('intervention_admin')
            ->causedBy($admin)
            ->performedOn($site)
            ->event('ouvrir')
            ->withProperties([
                'intervention' => $intervention->id,
                'mode' => $intervention->mode,
                'scope' => $intervention->scope,
                'motif' => $motifPropre,
            ])
            ->log('Ouverture d’une session d’intervention dans l’espace école');

        return $intervention->load(['institution', 'campus', 'admin']);
    }

    public static function quitter(Request $request, ?User $admin = null): ?AdminIntervention
    {
        $id = $request->session()->pull(self::CLE_SESSION);
        if (! is_string($id) || $id === '') {
            return null;
        }

        $intervention = AdminIntervention::query()->find($id);
        if ($intervention === null) {
            return null;
        }

        if ($intervention->ended_at === null) {
            $intervention->ended_at = now();
            $intervention->save();

            $acteur = $admin ?? $request->user();
            if ($acteur instanceof User) {
                activity('intervention_admin')
                    ->causedBy($acteur)
                    ->performedOn($intervention->campus ?? $intervention->institution)
                    ->event('fermer')
                    ->withProperties(['intervention' => $intervention->id, 'mode' => $intervention->mode])
                    ->log('Fermeture de la session d’intervention');
            }
        }

        return $intervention;
    }

    /** Retourne l'intervention active et valide pour l'utilisateur connecté, ou null. */
    public static function active(?Request $request = null, ?User $acteur = null): ?AdminIntervention
    {
        $requete = $request ?? request();
        if (! $requete->hasSession()) {
            return null;
        }

        $id = $requete->session()->get(self::CLE_SESSION);
        if (! is_string($id) || $id === '') {
            return null;
        }

        $compte = $acteur ?? $requete->user();
        if (! $compte instanceof User || ! $compte->hasVerifiedEmail() || $compte->closed_at !== null) {
            return null;
        }

        if (! $compte->peutEnInterne('entrer') || ! ExigerAdministration::estProuvee($requete, $compte)) {
            $requete->session()->forget(self::CLE_SESSION);

            return null;
        }

        $intervention = AdminIntervention::query()
            ->whereKey($id)
            ->where('admin_user_id', $compte->id)
            ->actives()
            ->with(['institution', 'campus'])
            ->first();

        if ($intervention === null) {
            $requete->session()->forget(self::CLE_SESSION);

            return null;
        }

        return $intervention;
    }

    public static function pourInstitution(User $acteur, string $institutionId, ?Request $request = null): ?AdminIntervention
    {
        $active = self::active($request, $acteur);

        return $active !== null && $active->institution_id === $institutionId ? $active : null;
    }

    public static function parIdPour(User $acteur, string $interventionId, ?Request $request = null): ?AdminIntervention
    {
        $active = self::active($request, $acteur);

        return $active !== null && $active->id === $interventionId ? $active : null;
    }

    /** Construit un mandat virtuel de direction générale (non persisté en base) pour naviguer dans l'espace école. */
    public static function mandatVirtuel(AdminIntervention $intervention): SchoolMembership
    {
        $institution = $intervention->relationLoaded('institution') && $intervention->institution
            ? $intervention->institution
            : Institution::query()->findOrFail($intervention->institution_id);

        $mandat = new SchoolMembership;
        $mandat->exists = false;
        $mandat->forceFill([
            'id' => $intervention->id,
            'user_id' => $intervention->admin_user_id,
            'institution_id' => $intervention->institution_id,
            'campus_id' => null,
            'role' => RoleEcole::Directeur,
            'status' => StatutMandat::Actif,
            'can_authorize_public_phone' => true,
            'can_answer_enquiries' => true,
            'revision' => 1,
        ]);
        $mandat->setRelation('institution', $institution);
        $mandat->setRelation('campus', null);
        $mandat->setRelation('fonction', null);
        $mandat->intervention = $intervention;

        return $mandat;
    }
}
