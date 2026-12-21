<?php

namespace App\Actions\Dialogue;

use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class DirectionJoignable
{
    /** La fiche publique ne reçoit qu'un booléen, jamais l'identité de la direction. */
    public function handle(Campus $site, ?User $auteur = null): bool
    {
        return $this->destinataires($site, $auteur)->exists();
    }

    /** À appeler dans la transaction d'envoi, après avoir verrouillé le site. */
    public function garantir(Campus $site, User $auteur): void
    {
        $this->destinataires($site, $auteur)->sharedLock()->firstOrFail(['id']);
    }

    /** @return Builder<SchoolMembership> */
    private function destinataires(Campus $site, ?User $auteur): Builder
    {
        return SchoolMembership::query()->open()->covering($site)
            ->where('role', RoleEcole::Directeur)
            ->when($auteur, fn ($q) => $q->where('user_id', '!=', $auteur->id))
            ->whereHas('user', fn ($q) => $q->whereNotNull('email_verified_at'))
            ->whereExists(Campus::query()->publiques()->whereKey($site->id)
                ->where('private_status', 'ouvert')
                ->whereColumn('campuses.institution_id', 'school_memberships.institution_id'));
    }
}
