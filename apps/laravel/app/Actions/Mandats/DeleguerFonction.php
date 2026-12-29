<?php

namespace App\Actions\Mandats;

use App\Actions\Invitations\InviterDansUneEcole;
use App\Enums\RoleEcole;
use App\Exceptions\InvitationImpossible;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\InterventionAdmin;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class DeleguerFonction
{
    public function __construct(private InviterDansUneEcole $inviter) {}

    /** @param array<string,mixed> $champs */
    public function handle(User $acteur, string $mandat, array $champs): SchoolInvitation
    {
        $direction = ($intervention = InterventionAdmin::parIdPour($acteur, $mandat))
            ? InterventionAdmin::mandatVirtuel($intervention)
            : SchoolMembership::query()->disponibles($acteur)->where('role', RoleEcole::Directeur)->findOrFail($mandat);
        $site = Campus::query()->ouvert()->where('institution_id', $direction->institution_id)
            ->when($direction->campus_id, fn ($q) => $q->whereKey($direction->campus_id))->findOrFail($champs['site']);
        $fonction = SchoolFunction::query()->pourSite($site)->findOrFail($champs['fonction']);
        abort_unless($fonction->revision === (int) $champs['version'], 409);
        $debut = isset($champs['debut']) ? Carbon::parse($champs['debut'], 'Africa/Brazzaville')->utc() : null;
        $fin = isset($champs['fin']) ? Carbon::parse($champs['fin'], 'Africa/Brazzaville')->utc() : null;
        if (($debut && $debut->lt(now()->startOfMinute())) || ($fin && $fin->lte($debut ?? now()))) {
            throw ValidationException::withMessages(['fin' => 'Vérifiez les dates de début et de fin en heure de Brazzaville.']);
        }
        try {
            $estIntervention = $direction->estIntervention();

            return $this->inviter->handle($acteur, $champs['email'], RoleEcole::Personnel, $site->institution, $site,
                mandat: $estIntervention ? null : $direction, administration: $estIntervention, fonction: $fonction, debut: $debut, fin: $fin);
        } catch (InvitationImpossible $exception) {
            throw ValidationException::withMessages(['fonction' => $exception->getMessage()]);
        }
    }
}
