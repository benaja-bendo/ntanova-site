<?php

namespace App\Actions\Ecoles;

use App\Actions\Invitations\ClotureInvitation;
use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\InterventionAdmin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdapterFonction
{
    public function __construct(private ClotureInvitation $cloture) {}

    /** @param array<string,mixed> $champs
     * @return array<string,mixed>
     */
    public function handle(User $acteur, string $id, array $champs): array
    {
        return DB::transaction(function () use ($acteur, $id, $champs): array {
            $direction = ($intervention = InterventionAdmin::parIdPour($acteur, $id))
                ? InterventionAdmin::mandatVirtuel($intervention)
                : SchoolMembership::query()->disponibles($acteur)->where('role', RoleEcole::Directeur)->sharedLock()->findOrFail($id);
            $siteId = $champs['site'] ?? null;
            abort_if($direction->campus_id && $direction->campus_id !== $siteId, 403);
            $site = $siteId ? Campus::query()->ouvert()->where('institution_id', $direction->institution_id)->sharedLock()->findOrFail($siteId) : null;
            $fonction = isset($champs['fonction']) ? SchoolFunction::query()->modifiables($direction)->lockForUpdate()->findOrFail($champs['fonction']) : new SchoolFunction;
            if ($fonction->exists) {
                abort_unless($fonction->revision === (int) $champs['revision'] && $fonction->template === $champs['modele'] && $fonction->campus_id === $siteId, 409);
            } else {
                abort_unless((int) $champs['revision'] === 0, 409);
                $fonction->template = $champs['modele'];
                $fonction->campus_id = $siteId;
                $fonction->institution_id = $direction->institution_id;
            }
            $droits = $champs['droits'] ?? [];
            if (! isset(SchoolFunction::MODELES[$fonction->template]) || array_diff($droits, array_keys(SchoolFunction::disponibles()))
                || (in_array('page.proposer', $droits, true) && ! in_array('page.consulter', $droits, true))) {
                throw ValidationException::withMessages(['droits' => 'Vérifiez les droits. Proposer une correction exige aussi la consultation de la page.']);
            }
            $nom = Str::squish($champs['nom']);
            if (! Str::slug($nom) || preg_match('/\b(direct(eur|rice|ion)|promot(eur|rice)|admin(istrat(eur|rice|ion))?|ntanova|proprietaire)s?\b/u', Str::slug($nom))) {
                throw ValidationException::withMessages(['nom' => 'Choisissez un nom de fonction sans titre de direction, de promoteur ou d’administration.']);
            }
            $actuels = $fonction->permissions ?? [];
            // Le formulaire ne montre pas les droits d’un essai en pause : la fonction les garde.
            $enPause = array_values(array_diff($actuels, array_keys(SchoolFunction::disponibles())));
            $droits = [...$droits, ...$enPause];
            sort($droits);
            $personnes = $fonction->exists ? $fonction->mandats()->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->with(['user:id,name', 'campus:'.Campus::COLONNES_DU_NOM])->orderBy('id')->sharedLock()->get() : collect();
            $attentes = $fonction->exists ? SchoolInvitation::query()->where('school_function_id', $fonction->id)->pending()->orderBy('id')->lockForUpdate()->get() : collect();
            // Un aperçu ne vaut que pour la même direction, la même version et les mêmes destinataires.
            $preuve = hash_hmac('sha256', json_encode([$direction->id, $acteur->id, $fonction->id, $siteId, $fonction->template, (int) $champs['revision'], $nom, $droits,
                $personnes->pluck('id'), $attentes->pluck('id')], JSON_THROW_ON_ERROR), config('app.key'));
            if ($champs['geste'] === 'apercu') {
                return compact('fonction', 'nom', 'droits', 'actuels', 'enPause', 'personnes', 'attentes', 'preuve', 'site', 'direction');
            }
            abort_unless($champs['geste'] === 'confirmer' && hash_equals($preuve, $champs['preuve'] ?? ''), 409);
            if ($fonction->exists) {
                $fonction->revision++;
            }
            $fonction->name = $nom;
            $fonction->permissions = $droits;
            $fonction->save();
            DB::table('school_function_versions')->insert([
                'school_function_id' => $fonction->id, 'actor_id' => $acteur->id, 'membership_id' => $direction->id, 'revision' => $fonction->revision,
                'name' => $nom, 'permissions' => json_encode($droits, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
            foreach ($attentes as $invitation) {
                $this->cloture->annuler($invitation, $acteur, 'Fonction modifiée depuis l’envoi.');
            }
            activity('fonctions')->performedOn($fonction)->causedBy($acteur)->event('version')
                ->withProperties(['revision' => $fonction->revision, 'ajouts' => array_values(array_diff($droits, $actuels)),
                    'retraits' => array_values(array_diff($actuels, $droits)), 'mandat' => $direction->id, 'personnes' => $personnes->count()])
                ->log('Fonction locale adaptée');

            return ['fonction' => $fonction];
        }, 3);
    }
}
