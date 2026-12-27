<?php

namespace App\Actions\Invitations;

use App\Exceptions\InvitationImpossible;
use App\Models\SchoolInvitation;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Socle des gestes sur une invitation. Un refus qui doit aussi laisser une trace (une invitation passée à
 * « expirée » ou « annulée ») est rendu par la transaction puis levé après elle : la trace n'est pas défaite.
 */
trait GesteInvitation
{
    /**
     * @template T
     *
     * @param  Closure(): (T|InvitationImpossible)  $geste
     * @return T
     *
     * @throws InvitationImpossible
     */
    protected function enTransaction(Closure $geste): mixed
    {
        $resultat = DB::transaction($geste, 3);

        if ($resultat instanceof InvitationImpossible) {
            throw $resultat;
        }

        return $resultat;
    }

    /**
     * Le compte relu en base : seule une adresse confirmée accepte ou refuse.
     *
     * @throws InvitationImpossible
     */
    protected function destinataireConfirme(User $compte): User
    {
        // Le compte est tenu d'abord : il ne peut pas se fermer pendant qu'il répond.
        $reel = User::query()->lockForUpdate()->find($compte->getKey());

        if ($reel === null || $reel->email_verified_at === null) {
            throw InvitationImpossible::adresseNonConfirmee();
        }

        return $reel;
    }

    /**
     * L'invitation verrouillée, si elle est adressée à ce compte. Inconnue ou destinée à une autre adresse,
     * elle répond pareil : introuvable.
     *
     * @throws InvitationImpossible
     */
    protected function invitationAdressee(string $identifiant, User $compte): SchoolInvitation
    {
        if (! Str::isUuid($identifiant)) {
            throw InvitationImpossible::introuvable();
        }

        $invitation = SchoolInvitation::query()->lockForUpdate()->find($identifiant);

        if ($invitation === null || ($invitation->recipient_id !== null && $invitation->recipient_id !== $compte->id) || Str::lower($invitation->email) !== Str::lower($compte->email)) {
            throw InvitationImpossible::introuvable();
        }

        return $invitation;
    }
}
