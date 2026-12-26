<?php

use App\Actions\Invitations\AnnulerInvitation;
use App\Actions\Invitations\InviterDansUneEcole;
use App\Actions\Invitations\RenvoyerInvitation;
use App\Enums\CanalVerification;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Exceptions\InvitationImpossible;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Models\User;
use App\Notifications\InvitationEcole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Tests\Fixtures\JeuEcoles;

/**
 * Un site publié d'un établissement nommé, et un administrateur qui invite.
 *
 * @return array{site: Campus, administrateur: User}
 */
function ecoleEtAdministrateur(): array
{
    $site = Campus::factory()->publiee()->create(['label' => 'Site de Poto-Poto']);
    $site->institution->update(['name' => 'Complexe scolaire Les Palmiers']);

    return ['site' => $site, 'administrateur' => compteAdministrateur()];
}

function inviterGestionnaire(User $invitant, Campus $site, string $email = 'Marie@Example.test'): SchoolInvitation
{
    return app(InviterDansUneEcole::class)->handle($invitant, $email, RoleEcole::GestionnaireDePage, $site->institution, $site, CanalVerification::Appel, today(), 'Contact indépendant.');
}

it('crée l\'invitation en attente, adresse en minuscules, valable quatorze jours', function () {
    $this->freezeSecond();
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();

    $invitation = inviterGestionnaire($administrateur, $site, '  Marie@Example.TEST ')->refresh();

    expect(Str::isUuid($invitation->id))->toBeTrue()
        ->and($invitation->email)->toBe('marie@example.test')
        ->and($invitation->status)->toBe(StatutInvitation::EnAttente)
        ->and($invitation->expires_at->equalTo(now()->addDays(14)))->toBeTrue()
        ->and($invitation->invitedBy->is($administrateur))->toBeTrue()
        ->and($invitation->campus->is($site))->toBeTrue()
        ->and($invitation->institution->is($site->institution))->toBeTrue()
        ->and($invitation->isPending())->toBeTrue();
});

it('envoie un courrier à l\'adresse invitée qui nomme l\'école, le site, le rôle et la date limite, sans jeton ni lien d\'acceptation', function () {
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    $invitation = inviterGestionnaire($administrateur, $site);

    Notification::assertSentOnDemandTimes(InvitationEcole::class, 1);
    Notification::assertSentOnDemand(InvitationEcole::class, fn (InvitationEcole $courrier, array $canaux, object $destinataire) => $destinataire->routes['mail'] === 'marie@example.test' && $canaux === ['mail']);

    $courrier = (new InvitationEcole($invitation))->toMail(new stdClass);
    $texte = collect([...$courrier->introLines, ...$courrier->outroLines])->implode("\n");
    $liens = Str::of($texte.' '.$courrier->actionUrl)->matchAll('#https?://\S+#')->all();

    expect($texte)->toContain('Complexe scolaire Les Palmiers')
        ->toContain('Site de Poto-Poto')
        ->toContain('Ce que l’école vous confie : proposer des changements sur la page.')
        ->toContain($invitation->expires_at->copy()->timezone('Africa/Brazzaville')->locale('fr')->isoFormat('Do MMMM YYYY'))
        ->and($courrier->actionUrl)->toBe(route('mon-compte'))
        ->and($liens)->toBe([route('mon-compte')])
        ->and($courrier->actionUrl)->not->toContain($invitation->id)
        ->and(Schema::getColumnListing('school_invitations'))->not->toContain('token');
});

it('n\'envoie plus un courrier d\'une invitation annulée, acceptée ou échue avant l\'envoi', function () {
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    $invitation = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($administrateur)->create();
    $courrier = new InvitationEcole($invitation);

    expect($courrier->shouldSend(new stdClass, 'mail'))->toBeTrue();

    $this->travel(15)->days();
    expect($courrier->shouldSend(new stdClass, 'mail'))->toBeFalse();
    $this->travelBack();

    app(AnnulerInvitation::class)->handle($invitation, 'Erreur d’adresse', $administrateur);
    expect($courrier->shouldSend(new stdClass, 'mail'))->toBeFalse();
});

it('refuse une seconde invitation en attente pour la même adresse, le même site et le même rôle, quelle que soit la casse', function () {
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    inviterGestionnaire($administrateur, $site, 'marie@example.test');

    expect(fn () => inviterGestionnaire($administrateur, $site, 'MARIE@example.test'))
        ->toThrow(InvitationImpossible::class, InvitationImpossible::dejaEnAttente()->getMessage());

    $autreSite = Campus::factory()->publiee()->for($site->institution)->create();
    inviterGestionnaire($administrateur, $autreSite, 'marie@example.test');

    expect(SchoolInvitation::query()->count())->toBe(2);
});

it('laisse réinviter après une annulation, et passe à « expirée » l\'ancienne invitation échue qu\'une nouvelle remplace', function () {
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    $annulee = inviterGestionnaire($administrateur, $site);
    app(AnnulerInvitation::class)->handle($annulee, 'Mauvaise personne', $administrateur);
    $echue = inviterGestionnaire($administrateur, $site);

    $this->travel(15)->days();
    $nouvelle = inviterGestionnaire($administrateur, $site);

    expect($annulee->fresh()->status)->toBe(StatutInvitation::Annulee)
        ->and($echue->fresh()->status)->toBe(StatutInvitation::Expiree)
        ->and($nouvelle->status)->toBe(StatutInvitation::EnAttente);
});

it('ne laisse aucune trace de l\'existence d\'un compte à l\'adresse invitée', function () {
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    User::factory()->create(['email' => 'connu@example.test']);

    $avecCompte = inviterGestionnaire($administrateur, $site, 'connu@example.test');
    $sansCompte = inviterGestionnaire($administrateur, $site, 'inconnu@example.test');

    expect($avecCompte->only(['role', 'status', 'institution_id', 'campus_id', 'invited_by']))
        ->toBe($sansCompte->only(['role', 'status', 'institution_id', 'campus_id', 'invited_by']))
        ->and($avecCompte->accepted_by)->toBeNull();
    Notification::assertSentOnDemandTimes(InvitationEcole::class, 2);
});

it('renvoie le courrier sans prolonger l\'échéance, sauf geste explicite de l\'administrateur', function () {
    $this->freezeSecond();
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    $invitation = inviterGestionnaire($administrateur, $site);
    $echeance = $invitation->expires_at->copy();

    $this->travel(5)->days();
    app(RenvoyerInvitation::class)->handle($invitation, $administrateur);

    expect($invitation->fresh()->expires_at->equalTo($echeance))->toBeTrue();
    Notification::assertSentOnDemandTimes(InvitationEcole::class, 2);

    app(RenvoyerInvitation::class)->handle($invitation, $administrateur, true);

    expect($invitation->fresh()->expires_at->equalTo(now()->addDays(14)))->toBeTrue();
    Notification::assertSentOnDemandTimes(InvitationEcole::class, 3);
});

it('ne laisse prolonger une échéance qu\'à un administrateur', function () {
    Notification::fake();
    $jeu = JeuEcoles::creer();
    $invitation = SchoolInvitation::factory()->gestionnaire($jeu->sites['A1'])->parUnDirecteur($jeu->comptes['directeur de A'])->create();
    $echeance = $invitation->expires_at->copy();

    expect(fn () => app(RenvoyerInvitation::class)->handle($invitation, $jeu->comptes['directeur de A'], true))
        ->toThrow(InvitationImpossible::class, InvitationImpossible::nonAutorisee()->getMessage())
        ->and($invitation->fresh()->expires_at->equalTo($echeance))->toBeTrue();
    Notification::assertNothingSent();
});

it('ne renvoie pas le courrier d\'une invitation qui n\'est plus en attente', function (string $etat, string $message) {
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    $invitation = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($administrateur)->{$etat}()->create();

    expect(fn () => app(RenvoyerInvitation::class)->handle($invitation, $administrateur))->toThrow(InvitationImpossible::class, $message);
    Notification::assertNothingSent();
})->with([
    'annulée' => ['annulee', 'annulée'],
    'expirée' => ['expiree', 'expiré'],
    'échue sans avoir été marquée' => ['echue', 'expiré'],
]);

it('marque « expirée » l\'invitation échue qu\'on tente de renvoyer, et la trace reste', function () {
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    $invitation = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($administrateur)->echue()->create();

    expect(fn () => app(RenvoyerInvitation::class)->handle($invitation, $administrateur))->toThrow(InvitationImpossible::class);

    expect($invitation->fresh()->status)->toBe(StatutInvitation::Expiree)
        ->and(Activity::query()->where('log_name', 'invitations')->where('event', 'expire')->count())->toBe(1);
});

it('annule avec un motif obligatoire, enregistre l\'auteur et la date, et rejouer ne change rien', function () {
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    $invitation = inviterGestionnaire($administrateur, $site);

    foreach (['', '  ', 'ab', str_repeat('a', 501)] as $motif) {
        expect(fn () => app(AnnulerInvitation::class)->handle($invitation, $motif, $administrateur))
            ->toThrow(InvitationImpossible::class, InvitationImpossible::motifManquant()->getMessage());
    }

    expect($invitation->fresh()->status)->toBe(StatutInvitation::EnAttente);

    app(AnnulerInvitation::class)->handle($invitation, 'Mauvaise adresse', $administrateur);
    $annulee = $invitation->fresh();
    app(AnnulerInvitation::class)->handle($invitation, 'Mauvaise adresse', $administrateur);

    expect($annulee->status)->toBe(StatutInvitation::Annulee)
        ->and($annulee->cancelled_by)->toBe($administrateur->id)
        ->and($annulee->cancelled_at)->not->toBeNull()
        ->and($invitation->fresh()->cancelled_at->equalTo($annulee->cancelled_at))->toBeTrue()
        ->and(Activity::query()->where('log_name', 'invitations')->where('event', 'annule')->count())->toBe(1);
});

it('n\'annule ni une invitation acceptée ni une invitation échue', function () {
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    $acceptee = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($administrateur)->acceptee()->create();
    $echue = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($administrateur)->echue()->create();

    expect(fn () => app(AnnulerInvitation::class)->handle($acceptee, 'Trop tard', $administrateur))
        ->toThrow(InvitationImpossible::class, InvitationImpossible::dejaAcceptee()->getMessage())
        ->and(fn () => app(AnnulerInvitation::class)->handle($echue, 'Trop tard', $administrateur))
        ->toThrow(InvitationImpossible::class, InvitationImpossible::expiree()->getMessage());

    expect($acceptee->fresh()->status)->toBe(StatutInvitation::Acceptee)
        ->and($echue->fresh()->status)->toBe(StatutInvitation::Expiree);
});

it('traite une invitation échue comme expirée partout, avant que la commande ne la marque', function () {
    ['site' => $site] = ecoleEtAdministrateur();
    $echue = SchoolInvitation::factory()->gestionnaire($site)->echue()->create();
    $valable = SchoolInvitation::factory()->gestionnaire($site)->create();

    expect($echue->status)->toBe(StatutInvitation::EnAttente)
        ->and($echue->isExpired())->toBeTrue()
        ->and($echue->isPending())->toBeFalse()
        ->and($echue->effectiveStatus())->toBe(StatutInvitation::Expiree)
        ->and(SchoolInvitation::query()->pending()->pluck('id')->all())->toBe([$valable->id])
        ->and(SchoolInvitation::query()->overdue()->pluck('id')->all())->toBe([$echue->id]);
});

it('expire par la commande les seules invitations en attente dont la date est dépassée, une fois chacune', function () {
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    $echue = inviterGestionnaire($administrateur, $site, 'echue@example.test');
    $acceptee = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($administrateur)->acceptee()->create(['expires_at' => now()->subDay()]);
    $annulee = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($administrateur)->annulee()->create(['expires_at' => now()->subDay()]);

    $this->travel(10)->days();
    $recente = inviterGestionnaire($administrateur, $site, 'recente@example.test');
    $this->travel(5)->days();

    $this->artisan('invitations:expirer')->expectsOutput('1 invitation(s) marquée(s) comme expirée(s).')->assertSuccessful();
    $this->artisan('invitations:expirer')->expectsOutput('0 invitation(s) marquée(s) comme expirée(s).')->assertSuccessful();

    expect($echue->fresh()->status)->toBe(StatutInvitation::Expiree)
        ->and($recente->fresh()->status)->toBe(StatutInvitation::EnAttente)
        ->and($acceptee->fresh()->status)->toBe(StatutInvitation::Acceptee)
        ->and($annulee->fresh()->status)->toBe(StatutInvitation::Annulee)
        ->and(Activity::query()->where('log_name', 'invitations')->where('event', 'expire')->count())->toBe(1);
});

it('planifie la commande d\'expiration chaque jour', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('invitations:expirer')->assertSuccessful();
});

it('limite à vingt invitations par heure et par invitant', function () {
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    $autre = compteAdministrateur();

    foreach (range(1, 20) as $numero) {
        inviterGestionnaire($administrateur, $site, "personne$numero@example.test");
    }

    expect(fn () => inviterGestionnaire($administrateur, $site, 'personne21@example.test'))
        ->toThrow(InvitationImpossible::class, InvitationImpossible::trop()->getMessage())
        ->and(SchoolInvitation::query()->count())->toBe(20);

    inviterGestionnaire($autre, $site, 'personne21@example.test');
    $this->travel(61)->minutes();
    inviterGestionnaire($administrateur, $site, 'personne22@example.test');

    expect(SchoolInvitation::query()->count())->toBe(22);
});

it('ne compte pas dans la limite une invitation refusée', function () {
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    inviterGestionnaire($administrateur, $site, 'une@example.test');

    foreach (range(1, 25) as $unused) {
        expect(fn () => inviterGestionnaire($administrateur, $site, 'une@example.test'))->toThrow(InvitationImpossible::class);
    }

    inviterGestionnaire($administrateur, Campus::factory()->publiee()->create(), 'deux@example.test');
    expect(SchoolInvitation::query()->count())->toBe(2);
});

it('refuse d\'inviter sur un site retiré, supprimé ou d\'un autre établissement', function () {
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    $retire = Campus::factory()->retiree()->for($site->institution)->create();
    $supprime = Campus::factory()->publiee()->supprimee()->for($site->institution)->create();
    $etrangere = Campus::factory()->publiee()->create();

    foreach ([$retire, $supprime] as $inactif) {
        expect(fn () => inviterGestionnaire($administrateur, $inactif))->toThrow(InvitationImpossible::class, InvitationImpossible::lieuInactif()->getMessage());
    }

    expect(fn () => app(InviterDansUneEcole::class)->handle($administrateur, 'a@example.test', RoleEcole::GestionnaireDePage, $site->institution, $etrangere))
        ->toThrow(InvitationImpossible::class, InvitationImpossible::siteHorsEtablissement()->getMessage())
        ->and(fn () => app(InviterDansUneEcole::class)->handle($administrateur, 'a@example.test', RoleEcole::GestionnaireDePage, $site->institution))
        ->toThrow(InvitationImpossible::class, InvitationImpossible::gestionnaireSansSite()->getMessage());

    $site->institution->delete();
    expect(fn () => inviterGestionnaire($administrateur, $site))->toThrow(InvitationImpossible::class, InvitationImpossible::lieuInactif()->getMessage());
});

it('journalise chaque geste dans « invitations », avec son auteur, son rôle et son lieu, sans adresse ni note', function () {
    Notification::fake();
    ['site' => $site, 'administrateur' => $administrateur] = ecoleEtAdministrateur();
    $directeur = app(InviterDansUneEcole::class)->handle($administrateur, 'Directrice@Example.test', RoleEcole::Directeur, $site->institution, $site, CanalVerification::SurPlace, '2026-12-01', 'Visite de Mme Directrice, secrétariat.');
    $gestionnaire = inviterGestionnaire($administrateur, $site, 'gestionnaire@example.test');
    app(RenvoyerInvitation::class)->handle($gestionnaire, $administrateur);
    app(AnnulerInvitation::class)->handle($gestionnaire, 'Erreur de personne', $administrateur);

    $entrees = Activity::query()->where('log_name', 'invitations')->orderBy('id')->get();

    expect($entrees->pluck('event')->all())->toBe(['cree', 'cree', 'renvoye', 'annule'])
        ->and($entrees->every(fn (Activity $entree) => $entree->causer_id === $administrateur->id))->toBeTrue()
        ->and($entrees->first()->subject_id)->toBe($directeur->id)
        ->and($entrees->first()->properties->only(['par', 'invitant', 'role', 'etablissement', 'site', 'canal', 'nouveau_statut'])->all())->toBe([
            'par' => 'compte',
            'invitant' => $administrateur->id,
            'role' => 'directeur',
            'etablissement' => $site->institution_id,
            'site' => $site->id,
            'canal' => 'sur_place',
            'nouveau_statut' => 'en_attente',
        ])
        ->and($entrees->last()->properties['motif'])->toBe('Erreur de personne')
        ->and($entrees->last()->properties['ancien_statut'])->toBe('en_attente')
        ->and($entrees->last()->properties['nouveau_statut'])->toBe('annulee')
        ->and($entrees->toJson())->not->toContain('example.test')->not->toContain('Directrice')->not->toContain('secrétariat');
});

it('écrit la date limite à l\'heure de Brazzaville', function () {
    Carbon::setTestNow('2026-12-01 23:30:00');
    ['site' => $site] = ecoleEtAdministrateur();
    $invitation = SchoolInvitation::factory()->gestionnaire($site)->create(['expires_at' => '2026-12-15 23:30:00']);

    $texte = collect((new InvitationEcole($invitation))->toMail(new stdClass)->introLines)->implode(' ');

    expect($texte)->toContain('16 décembre 2026');
});
