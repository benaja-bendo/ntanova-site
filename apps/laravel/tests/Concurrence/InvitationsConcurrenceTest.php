<?php

use App\Actions\Invitations\AccepterInvitation;
use App\Actions\Mandats\AccorderMandat;
use App\Actions\Mandats\RetirerMandat;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Enums\StatutMandat;
use App\Exceptions\InvitationImpossible;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * Une invitation en attente d'un gestionnaire de page, faite par un administrateur, et le compte à son adresse.
 *
 * @return array{invitation: SchoolInvitation, compte: User, site: Campus, invitant: User}
 */
function invitationAttendue(?User $invitant = null): array
{
    $invitant ??= compteAdministrateur();
    $site = Campus::factory()->publiee()->create();
    $invitation = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($invitant)->create();
    $compte = User::factory()->create(['email' => $invitation->email]);

    return compact('invitation', 'compte', 'site', 'invitant');
}

/**
 * L'état d'une invitation et de son mandat ne se contredit jamais : un mandat existe si et seulement si l'invitation est acceptée.
 */
function verifierInvitationEtMandatCoherents(SchoolInvitation $invitation, User $compte, string $gesteDeFermeture = 'annule'): StatutInvitation
{
    $invitation->refresh();
    $mandats = SchoolMembership::query()->where('user_id', $compte->id)->get();

    if ($invitation->status === StatutInvitation::Acceptee) {
        expect($mandats)->toHaveCount(1)
            ->and($invitation->membership_id)->toBe($mandats->first()->id)
            ->and($invitation->accepted_by)->toBe($compte->id)
            ->and($mandats->first()->status)->toBe(StatutMandat::Actif);
    } else {
        expect($mandats)->toHaveCount(0)
            ->and($invitation->membership_id)->toBeNull();
    }

    $gestes = Activity::query()->where('log_name', 'invitations')->where('subject_id', $invitation->id)->orderBy('id')->pluck('event')->all();

    expect($gestes)->toBe(match ($invitation->status) {
        StatutInvitation::Acceptee => ['accepte'],
        StatutInvitation::Annulee => [$gesteDeFermeture],
        StatutInvitation::Expiree => ['expire'],
        default => [],
    }, 'Le journal doit raconter une seule fin pour l\'invitation.');

    expect(Activity::query()->where('log_name', 'mandats')->where('event', 'accorde')->count())->toBe($mandats->count());

    return $invitation->status;
}

it('n\'ouvre qu\'un mandat quand le même compte accepte deux fois en même temps', function () {
    ['invitation' => $invitation, 'compte' => $compte] = invitationAttendue();
    $arguments = ['invitation' => $invitation->id, 'compte' => $compte->id];

    $resultats = $this->jouerEnSimultane([['accepter', $arguments], ['accepter', $arguments], ['accepter', $arguments]]);

    expect(array_column($resultats, 'ok'))->toBe([true, true, true], json_encode($resultats))
        ->and(array_unique(array_column(array_column($resultats, 'valeur'), 'mandat')))->toHaveCount(1)
        ->and(verifierInvitationEtMandatCoherents($invitation, $compte))->toBe(StatutInvitation::Acceptee);
});

it('finit acceptée avec mandat ou annulée sans mandat, jamais les deux, quand l\'acceptation croise l\'annulation', function () {
    ['invitation' => $invitation, 'compte' => $compte, 'invitant' => $invitant] = invitationAttendue();

    $resultats = $this->jouerEnSimultane([
        ['accepter', ['invitation' => $invitation->id, 'compte' => $compte->id]],
        ['annuler', ['invitation' => $invitation->id, 'auteur' => $invitant->id]],
    ]);

    $this->verifierRefusPropres($resultats);
    $statut = verifierInvitationEtMandatCoherents($invitation, $compte);

    expect($statut)->toBeIn([StatutInvitation::Acceptee, StatutInvitation::Annulee])
        ->and($resultats[0]['ok'])->toBe($statut === StatutInvitation::Acceptee)
        ->and($resultats[1]['ok'])->toBe($statut === StatutInvitation::Annulee);
});

it('finit acceptée ou refusée, jamais les deux, quand le destinataire accepte et refuse en même temps', function () {
    ['invitation' => $invitation, 'compte' => $compte] = invitationAttendue();
    $arguments = ['invitation' => $invitation->id, 'compte' => $compte->id];

    $resultats = $this->jouerEnSimultane([['accepter', $arguments], ['refuser', $arguments]]);

    $this->verifierRefusPropres($resultats);
    $statut = verifierInvitationEtMandatCoherents($invitation, $compte, gesteDeFermeture: 'refuse');

    expect($resultats[0]['ok'])->toBe($statut === StatutInvitation::Acceptee)
        ->and($resultats[1]['ok'])->toBe($statut === StatutInvitation::Annulee);
});

it('refuse ou accepte sans deadlock quand l\'acceptation croise le retrait du mandat de l\'invitant', function () {
    $site = Campus::factory()->publiee()->create();
    $directeur = User::factory()->create();
    $mandatDuDirecteur = SchoolMembership::factory()->directeurEtablissement($site->institution)->for($directeur)->create();
    $invitation = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($directeur)->create();
    $compte = User::factory()->create(['email' => $invitation->email]);

    $resultats = $this->jouerEnSimultane([
        ['accepter', ['invitation' => $invitation->id, 'compte' => $compte->id]],
        ['retirer', ['mandat' => $mandatDuDirecteur->id, 'auteur' => compteAdministrateur()->id]],
    ]);

    $this->verifierRefusPropres($resultats);
    expect($resultats[1]['ok'])->toBeTrue()
        ->and($mandatDuDirecteur->fresh()->status)->toBe(StatutMandat::Retire);

    $statut = verifierInvitationEtMandatCoherents($invitation, $compte);
    expect($statut)->toBeIn([StatutInvitation::Acceptee, StatutInvitation::Annulee]);
});

it('n\'ouvre jamais de mandat sur un site retiré, supprimé ou dont l\'établissement disparaît pendant l\'acceptation', function (string $geste) {
    ['invitation' => $invitation, 'compte' => $compte, 'site' => $site] = invitationAttendue();

    $resultats = $this->jouerEnSimultane([
        ['accepter', ['invitation' => $invitation->id, 'compte' => $compte->id]],
        [$geste, ['site' => $site->id, 'institution' => $site->institution_id]],
    ]);

    $this->verifierRefusPropres($resultats);
    expect($resultats[1]['ok'])->toBeTrue();

    $statut = verifierInvitationEtMandatCoherents($invitation, $compte);
    expect($statut)->toBeIn([StatutInvitation::Acceptee, StatutInvitation::Annulee]);

    if ($statut === StatutInvitation::Annulee) {
        expect($resultats[0]['classe'])->toBe(InvitationImpossible::class);
    }
})->with(['retirer-site', 'supprimer-site', 'supprimer-etablissement']);

it('empêche par la clé composite de changer d\'établissement un site visé par une invitation ou un mandat, même pendant l\'acceptation', function () {
    ['invitation' => $invitation, 'compte' => $compte, 'site' => $site] = invitationAttendue();
    $autre = Institution::factory()->create();

    $resultats = $this->jouerEnSimultane([
        ['accepter', ['invitation' => $invitation->id, 'compte' => $compte->id]],
        ['changer-etablissement-du-site', ['site' => $site->id, 'institution' => $autre->id]],
    ]);

    expect($resultats[0]['ok'])->toBeTrue(json_encode($resultats))
        ->and($resultats[1]['ok'])->toBeFalse()
        ->and($resultats[1]['sqlstate'])->toBe('23503');

    expect($site->fresh()->institution_id)->toBe($invitation->institution_id)
        ->and(DB::scalar('select count(*) from school_memberships m join campuses c on c.id = m.campus_id where c.institution_id <> m.institution_id'))->toBe(0)
        ->and(verifierInvitationEtMandatCoherents($invitation, $compte))->toBe(StatutInvitation::Acceptee);
});

it('ne s\'interbloque pas quand un octroi direct, une acceptation et une modification du site se croisent', function () {
    ['invitation' => $invitation, 'compte' => $compte, 'site' => $site] = invitationAttendue();

    // Cette transaction tient le verrou du compte, comme le fait la première étape d'un octroi direct.
    DB::beginTransaction();
    User::query()->lockForUpdate()->findOrFail($compte->id);

    $acceptation = $this->lancerActeur('accepter', ['invitation' => $invitation->id, 'compte' => $compte->id], parBarriere: false);
    $this->attendre(fn () => $this->attentesDeVerrouDeLigne() >= 1, 'l\'acceptation attend le verrou du compte');

    $modification = $this->lancerActeur('retirer-site', ['site' => $site->id], parBarriere: false);
    $this->attendre(fn () => $this->attentesDeVerrouDeLigne() >= 2 || ! $modification->running(), 'la modification du site attend, ou a abouti');

    // Puis l'octroi direct, le vrai, continue dans la même transaction.
    $octroi = null;

    try {
        $octroi = app(AccorderMandat::class)->handle($compte, RoleEcole::GestionnaireDePage, $site->institution, $site);
    } catch (QueryException $erreur) {
        expect($erreur->errorInfo[0])->not->toBe('40P01', 'Interblocage : '.$erreur->getMessage());
        throw $erreur;
    } catch (Throwable $refus) {
        $octroi = $refus;
    } finally {
        DB::commit();
    }

    $resultats = [$this->resultat($acceptation), $this->resultat($modification)];

    expect(array_filter(array_column($resultats, 'sqlstate')))->toBe([], json_encode($resultats))
        ->and($octroi)->not->toBeNull();
    $this->verifierRefusPropres([$resultats[0]]);
});

it('ne s\'interbloque pas quand une invitation identique, une acceptation et une modification du site se croisent', function () {
    ['invitation' => $invitation, 'compte' => $compte, 'site' => $site, 'invitant' => $invitant] = invitationAttendue();

    // Cette transaction tient le verrou de l'invitation, comme le fait la première étape d'une acceptation.
    DB::beginTransaction();
    SchoolInvitation::query()->lockForUpdate()->findOrFail($invitation->id);

    $nouvelle = $this->lancerActeur('inviter', ['invitant' => $invitant->id, 'email' => $invitation->email, 'institution' => $site->institution_id, 'site' => $site->id], parBarriere: false);
    $this->attendre(fn () => $this->attentesDeVerrouDeLigne() >= 1, 'l\'invitation identique attend le verrou de l\'invitation');

    $modification = $this->lancerActeur('retirer-site', ['site' => $site->id], parBarriere: false);
    $this->attendre(fn () => $this->attentesDeVerrouDeLigne() >= 2 || ! $modification->running(), 'la modification du site attend, ou a abouti');

    $acceptation = null;

    try {
        $acceptation = app(AccepterInvitation::class)->handle($invitation->id, $compte);
    } catch (QueryException $erreur) {
        expect($erreur->errorInfo[0])->not->toBe('40P01', 'Interblocage : '.$erreur->getMessage());
        throw $erreur;
    } catch (Throwable $refus) {
        $acceptation = $refus;
    } finally {
        DB::commit();
    }

    $resultats = [$this->resultat($nouvelle), $this->resultat($modification)];

    expect(array_filter(array_column($resultats, 'sqlstate')))->toBe([], json_encode($resultats))
        ->and($acceptation)->not->toBeNull();
    $this->verifierRefusPropres([$resultats[0]]);
});

it('ne s\'interbloque pas dans une mêlée de gestes sur la même invitation, le même compte et le même site', function () {
    ['invitation' => $invitation, 'compte' => $compte, 'site' => $site, 'invitant' => $invitant] = invitationAttendue();

    $resultats = $this->jouerEnSimultane([
        ['accepter', ['invitation' => $invitation->id, 'compte' => $compte->id]],
        ['accorder', ['compte' => $compte->id, 'role' => RoleEcole::GestionnaireDePage->value, 'institution' => $site->institution_id, 'site' => $site->id]],
        ['annuler', ['invitation' => $invitation->id, 'auteur' => $invitant->id]],
        ['inviter', ['invitant' => $invitant->id, 'email' => $invitation->email, 'institution' => $site->institution_id, 'site' => $site->id]],
        ['retirer-site', ['site' => $site->id]],
        ['renvoyer', ['invitation' => $invitation->id, 'auteur' => $invitant->id]],
    ]);

    expect(array_filter(array_column($resultats, 'sqlstate')))->toBe([], json_encode($resultats));
    $this->verifierRefusPropres(array_filter($resultats, fn (array $r, int $i) => $i !== 4, ARRAY_FILTER_USE_BOTH));

    expect(SchoolMembership::query()->where('user_id', $compte->id)->whereIn('status', ['actif', 'suspendu'])->count())->toBeLessThanOrEqual(1);
});

it('ne conclut pas sur le droit d\'un invitant dont le retrait est en cours : il attend la fin du retrait', function () {
    $site = Campus::factory()->publiee()->create();
    $directeur = User::factory()->create();
    $mandatDuDirecteur = SchoolMembership::factory()->directeurEtablissement($site->institution)->for($directeur)->create();
    $invitation = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($directeur)->create();
    $compte = User::factory()->create(['email' => $invitation->email]);

    // Le retrait est joué, pas encore validé : le droit de l'invitant est en train de disparaître.
    DB::beginTransaction();
    app(RetirerMandat::class)->handle($mandatDuDirecteur, 'Retrait de test.', compteAdministrateur());

    $acceptation = $this->lancerActeur('accepter', ['invitation' => $invitation->id, 'compte' => $compte->id], parBarriere: false);
    $this->attendre(fn () => $this->attentesDeVerrouDeLigne() >= 1 || ! $acceptation->running(), 'l\'acceptation attend le retrait, ou a conclu');
    $aAttendu = $acceptation->running();

    DB::commit();
    $resultat = $this->resultat($acceptation);

    expect($aAttendu)->toBeTrue('L\'acceptation a conclu sur un droit que le retrait en cours supprimait : '.json_encode($resultat))
        ->and($resultat['ok'])->toBeFalse()
        ->and($resultat['classe'])->toBe(InvitationImpossible::class)
        ->and(verifierInvitationEtMandatCoherents($invitation, $compte))->toBe(StatutInvitation::Annulee);
});

it('fait attendre une acceptation tant qu\'une autre transaction tient le verrou de l\'invitation', function () {
    ['invitation' => $invitation, 'compte' => $compte] = invitationAttendue();

    DB::beginTransaction();
    SchoolInvitation::query()->lockForUpdate()->findOrFail($invitation->id);

    $acceptation = $this->lancerActeur('accepter', ['invitation' => $invitation->id, 'compte' => $compte->id], parBarriere: false);
    $this->attendre(fn () => $this->attentesDeVerrouDeLigne() === 1, 'l\'acceptation attend le verrou de l\'invitation');

    expect(SchoolMembership::query()->where('user_id', $compte->id)->exists())->toBeFalse();

    DB::commit();

    expect($this->resultat($acceptation)['ok'])->toBeTrue()
        ->and(verifierInvitationEtMandatCoherents($invitation, $compte))->toBe(StatutInvitation::Acceptee);
});
