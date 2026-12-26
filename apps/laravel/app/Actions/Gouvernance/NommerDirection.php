<?php

namespace App\Actions\Gouvernance;

use App\Actions\Invitations\InviterDansUneEcole;
use App\Enums\CanalVerification;
use App\Enums\RoleEcole;
use App\Exceptions\InvitationImpossible;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolOwnership;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class NommerDirection
{
    public function __construct(private InviterDansUneEcole $inviter) {}

    /** @param array<string,mixed> $champs */
    public function handle(User $acteur, Institution $ecole, array $champs, ?SchoolOwnership $titre = null, bool $essai = false): SchoolInvitation
    {
        $site = isset($champs['site']) ? Campus::query()->where('institution_id', $ecole->id)->ouvert()->findOrFail($champs['site']) : null;
        $effet = isset($champs['effet']) ? Carbon::parse($champs['effet'], 'Africa/Brazzaville')->utc() : null;
        if (! ($champs['confirmation'] ?? false) || ($effet && ! $effet->isFuture())) {
            throw ValidationException::withMessages(['effet' => 'Confirmez la décision et vérifiez la date de prise de fonction.']);
        }
        try {
            return $this->inviter->handle($acteur, $champs['email'], RoleEcole::Directeur, $ecole, $site,
                CanalVerification::from($champs['canal']), $champs['date'], $champs['note'], administration: ! $titre,
                nomination: ['titre' => $titre?->id, 'sortant' => $champs['sortant'] ?? null, 'accord' => $champs['accord'] ?? null, 'effet' => $effet], essai: $essai);
        } catch (InvitationImpossible $refus) {
            throw ValidationException::withMessages(['nomination' => $refus->getMessage()]);
        }
    }
}
