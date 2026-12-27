<?php

namespace App\Actions\Invitations;

use App\Actions\Gouvernance\AutoriteDirection;
use App\Actions\Identite\FermerCompte;
use App\Enums\CanalVerification;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Exceptions\InvitationImpossible;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolFunction;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Notifications\InvitationEcole;
use App\Support\DatesScolaires;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class InviterDansUneEcole
{
    /** Invitations créées par heure et par invitant. */
    public const LIMITE_PAR_HEURE = 20;

    public function __construct(private DroitDInviter $droit, private ClotureInvitation $cloture, private JournaliseInvitation $journal, private AutoriteDirection $autorite) {}

    /**
     * Crée l'invitation nominative et envoie le courrier. Ne dit jamais si l'adresse a déjà un compte.
     * Un directeur ne s'invite qu'avec sa vérification auprès de l'école (canal, date, note).
     * « essai » : l'appelant défait tout ensuite, donc aucun courrier ne part et rien ne se compte.
     *
     * @throws InvitationImpossible
     */
    public function handle(
        User $invitant,
        string $email,
        RoleEcole $role,
        Institution $institution,
        ?Campus $site = null,
        ?CanalVerification $canal = null,
        DateTimeInterface|string|null $verifieLe = null,
        ?string $note = null,
        ?SchoolMembership $mandat = null,
        ?bool $administration = null,
        array $nomination = [],
        ?SchoolFunction $fonction = null,
        ?Carbon $debut = null,
        ?Carbon $fin = null,
        bool $essai = false,
    ): SchoolInvitation {
        $email = Str::lower(trim($email));
        $note = $note === null ? null : trim($note);
        $verifieLe = $verifieLe === null ? null : Carbon::parse($verifieLe)->toDateString();

        if (FermerCompte::adresseEffacee($email)) {
            throw InvitationImpossible::compteFerme();
        }

        if ($role === RoleEcole::GestionnaireDePage && $site === null) {
            throw InvitationImpossible::gestionnaireSansSite();
        }

        if ($site !== null && $site->institution_id !== $institution->getKey()) {
            throw InvitationImpossible::siteHorsEtablissement();
        }

        if ($note !== null && Str::length($note) > 300) {
            throw InvitationImpossible::verificationManquante();
        }

        if ($role === RoleEcole::Directeur && ($canal === null || $verifieLe === null || $note === null || $note === '')) {
            throw InvitationImpossible::verificationManquante();
        }

        if (Str::lower($invitant->email) === $email || ($role !== RoleEcole::Directeur && ! $this->droit->handle($invitant->getKey(), $role, $site, $mandat?->id, $administration))) {
            throw InvitationImpossible::nonAutorisee();
        }

        $cle = 'invitations:'.$invitant->getKey();

        if (RateLimiter::tooManyAttempts($cle, self::LIMITE_PAR_HEURE)) {
            throw InvitationImpossible::trop();
        }

        try {
            $invitation = DB::transaction(fn () => $this->creer($invitant, $email, $role, $institution, $site, $canal, $verifieLe, $note, $mandat, $administration, $nomination, $fonction, $debut, $fin), 3);
        } catch (UniqueConstraintViolationException) {
            throw InvitationImpossible::dejaEnAttente();
        }

        if ($essai) {
            return $invitation;
        }

        RateLimiter::hit($cle, 3600);

        InvitationEcole::envoyer($invitation);

        return $invitation;
    }

    private function creer(
        User $invitant,
        string $email,
        RoleEcole $role,
        Institution $institution,
        ?Campus $site,
        ?CanalVerification $canal,
        ?string $verifieLe,
        ?string $note,
        ?SchoolMembership $mandat,
        ?bool $administration,
        array $nomination,
        ?SchoolFunction $fonction,
        ?Carbon $debut,
        ?Carbon $fin,
    ): SchoolInvitation {
        $interne = $administration ?? ($mandat === null && $invitant->peutEnInterne('acces'));
        if ($role === RoleEcole::Directeur) {
            if ($mandat || ($interne === isset($nomination['titre']))) {
                throw InvitationImpossible::nonAutorisee();
            }
            if (! Institution::query()->lockForUpdate()->find($institution->id)) {
                throw InvitationImpossible::lieuInactif();
            }
        } elseif (! $this->droit->handle($invitant->getKey(), $role, $site, $mandat?->id, $interne)) {
            throw InvitationImpossible::nonAutorisee();
        }

        if (! Institution::query()->whereKey($institution->getKey())->sharedLock()->exists()) {
            throw InvitationImpossible::lieuInactif();
        }

        if ($site !== null && ! Campus::query()->when($role !== RoleEcole::GestionnaireDePage, fn ($q) => $q->ouvert(), fn ($q) => $q->active())->whereKey($site->getKey())->where('institution_id', $institution->getKey())->sharedLock()->exists()) {
            throw InvitationImpossible::lieuInactif();
        }

        if ($interne && $role === RoleEcole::GestionnaireDePage) {
            if (! in_array($canal, [CanalVerification::Appel, CanalVerification::SurPlace], true)
                || ! $verifieLe || $verifieLe > DatesScolaires::aujourdhui() || blank($note)) {
                throw InvitationImpossible::verificationManquante();
            }
            // La prise de fonction d'une direction obtient le verrou exclusif sur l'établissement.
            if (! $this->droit->handle($invitant->id, $role, $site, null, true)) {
                throw InvitationImpossible::nonAutorisee();
            }
        }

        if (($role === RoleEcole::Personnel) !== ($fonction !== null)) {
            throw InvitationImpossible::nonAutorisee();
        }
        $identiques = SchoolInvitation::query()
            ->where('status', StatutInvitation::EnAttente->value)
            ->where('email', $email)
            ->where('institution_id', $institution->getKey())
            ->where('campus_id', $site?->getKey())
            ->where('role', $role->value)
            ->where('school_function_id', $fonction?->id)
            ->lockForUpdate()
            ->get();

        foreach ($identiques as $existante) {
            if (! $existante->isExpired()) {
                throw InvitationImpossible::dejaEnAttente();
            }

            $this->cloture->expirer($existante);
        }

        $invitation = new SchoolInvitation([
            'email' => $email,
            'role' => $role,
            'institution_id' => $institution->getKey(),
            'campus_id' => $site?->getKey(),
            'status' => StatutInvitation::EnAttente,
            'from_administration' => $interne,
            'inviter_membership_id' => $mandat?->id,
            'invited_by' => $invitant->getKey(),
            'verification_channel' => $canal,
            'verified_on' => $verifieLe,
            'verification_note' => $note,
            'expires_at' => now()->addDays(SchoolInvitation::VALIDITE_EN_JOURS),
        ]);
        $invitation->bornerAuDepartDeLInvitant();
        // Une adresse déjà connue ne transfère pas ses invitations si elle change de titulaire.
        $invitation->recipient_id = User::query()->whereRaw('lower(email) = ?', [$email])->value('id');
        if ($role === RoleEcole::Directeur) {
            $this->autorite->preparer($invitation, $nomination);
        }
        if ($fonction) {
            $invitation->school_function_id = $fonction->id;
            $invitation->function_revision = $fonction->revision;
            $invitation->access_starts_at = $debut;
            $invitation->access_ends_at = $fin;
            if (! $site || ! $this->droit->delegation($invitation, $site)) {
                throw new InvitationImpossible('La fonction ou la durée dépasse votre mandat. Vérifiez la portée et l’échéance.');
            }
        }
        $invitation->save();

        $this->journal->handle('cree', $invitation, $invitant, null);

        return $invitation;
    }
}
