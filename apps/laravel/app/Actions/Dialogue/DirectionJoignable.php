<?php

namespace App\Actions\Dialogue;

use App\Enums\PermissionEcole;
use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class DirectionJoignable
{
    /** La fiche publique ne reçoit qu'un booléen, jamais l'identité de la direction ou de l'équipe. */
    public function handle(Campus $site, ?User $auteur = null): bool
    {
        return $this->destinataires($site, $auteur)->exists();
    }

    /** À appeler dans la transaction d'envoi, après avoir verrouillé le site. */
    public function garantir(Campus $site, User $auteur): void
    {
        $this->destinataires($site, $auteur)->sharedLock()->firstOrFail(['id']);
    }

    /**
     * Retourne les comptes habilités à recevoir une alerte neutre (sans contenu sensible).
     *
     * @return Collection<int, User>
     */
    public function destinatairesActifs(Campus $site, User $auteur, bool $exigerPublic = true): Collection
    {
        $userIds = $this->destinataires($site, $auteur, $exigerPublic)
            ->distinct()->limit(5)->pluck('user_id');

        return User::query()->whereIn('id', $userIds)->whereNotNull('email_verified_at')->get();
    }

    /** @return Builder<SchoolMembership> */
    private function destinataires(Campus $site, ?User $auteur, bool $exigerPublic = true): Builder
    {
        return SchoolMembership::query()->open()->covering($site)
            ->where(function (Builder $choix): void {
                $choix->where('role', RoleEcole::Directeur)
                    ->orWhere(fn (Builder $q) => $q->whereIn('role', [RoleEcole::GestionnaireDePage, RoleEcole::ResponsableDePage])
                        ->where('can_answer_enquiries', true))
                    ->orWhere(fn (Builder $q) => $q->where('role', RoleEcole::Personnel)
                        ->whereIn('school_function_id', SchoolFunction::query()
                            ->whereColumn('school_functions.institution_id', 'school_memberships.institution_id')
                            ->where(fn (Builder $lieu) => $lieu->whereNull('school_functions.campus_id')->orWhereColumn('school_functions.campus_id', 'school_memberships.campus_id'))
                            ->whereJsonContains('permissions', PermissionEcole::RepondreQuestions->value)
                            ->select('school_functions.id')));
            })
            ->when($auteur, fn ($q) => $q->where('user_id', '!=', $auteur->id))
            ->whereHas('user', fn ($q) => $q->whereNotNull('email_verified_at'))
            ->whereExists(Campus::query()
                ->when($exigerPublic, fn ($q) => $q->publiques())
                ->whereKey($site->id)
                ->where('private_status', 'ouvert')
                ->whereColumn('campuses.institution_id', 'school_memberships.institution_id'));
    }
}
