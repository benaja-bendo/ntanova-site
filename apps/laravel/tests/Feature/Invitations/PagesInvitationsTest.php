<?php

use App\Actions\Mandats\AccorderMandat;
use App\Enums\Role;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Notifications\InvitationEcole;
use App\Support\AdressesEcole;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

beforeEach(fn () => $this->seed(RoleSeeder::class));

/**
 * Deux écoles aux sites nommés, un directeur pour chacune.
 *
 * @return array{a: Institution, a1: Campus, a2: Campus, b: Institution, b1: Campus, directeurA: User, directeurB: User}
 */
function deuxEcoles(): array
{
    $a = Institution::factory()->create(['name' => 'Complexe Les Palmiers']);
    $b = Institution::factory()->create(['name' => 'Collège Les Flamboyants']);
    $a1 = Campus::factory()->publiee()->for($a)->create(['label' => 'Palmiers Centre']);
    $a2 = Campus::factory()->publiee()->for($a)->create(['label' => 'Palmiers Nord']);
    $b1 = Campus::factory()->publiee()->for($b)->create(['label' => 'Flamboyants Sud']);
    $directeurA = User::factory()->create();
    $directeurB = User::factory()->create();
    SchoolMembership::factory()->directeurEtablissement($a)->for($directeurA)->create();
    SchoolMembership::factory()->directeurEtablissement($b)->for($directeurB)->create();

    return compact('a', 'a1', 'a2', 'b', 'b1', 'directeurA', 'directeurB');
}

function enAdministrateur(): User
{
    $administrateur = User::factory()->withTwoFactor()->create();
    $administrateur->assignRole(Role::Administrateur);

    return $administrateur;
}

function parAdministrateur(): TestCase
{
    $administrateur = enAdministrateur();

    return test()->actingAs($administrateur)->withSession(preuveDeSecondFacteur($administrateur));
}

// --- /admin/invitations

it('réserve /admin/invitations à l\'administration, comme /admin', function () {
    ['directeurA' => $directeur] = deuxEcoles();

    $this->get('/admin/invitations')->assertRedirect(route('login'));
    $this->actingAs($directeur)->get('/admin/invitations')->assertForbidden();
    $this->actingAs($directeur)->post('/admin/invitations', [])->assertForbidden();

    // Une session posée sans connexion réelle ne vaut pas.
    $sansConnexion = compteAdministrateur();
    $this->actingAs($sansConnexion)->get('/admin/invitations')->assertRedirect(route('login'));
});

it('montre à l\'administrateur le formulaire, les sites de chaque école et les invitations, adresse comprise', function () {
    ['a1' => $a1] = deuxEcoles();
    SchoolInvitation::factory()->gestionnaire($a1)->create(['email' => 'marie@example.test']);

    parAdministrateur()->get('/admin/invitations')
        ->assertOk()
        ->assertSee('Palmiers Centre')
        ->assertSee('Flamboyants Sud')
        ->assertSee('Directeur')
        ->assertSee('Gestionnaire de page')
        ->assertSee('marie@example.test')
        ->assertSee('En attente');
});

it('invite un directeur depuis l\'administration, avec sa vérification', function () {
    Notification::fake();
    $a = Institution::factory()->create();

    parAdministrateur();
    relireEtConfirmer('/admin/invitations', [
        'email' => '  Directrice@Example.TEST ',
        'institution_id' => $a->id,
        'role' => 'directeur',
        'verification_channel' => 'appel',
        'verified_on' => today()->toDateString(),
        'verification_note' => 'Appel au secrétariat de l’école.',
    ])->assertRedirect(route('admin.invitations.index'))->assertSessionHas('status');

    $invitation = SchoolInvitation::query()->where('email', 'directrice@example.test')->sole();
    expect($invitation->role)->toBe(RoleEcole::Directeur)->and($invitation->campus_id)->toBeNull();
    Notification::assertSentOnDemand(InvitationEcole::class);
});

it('accepte à minuit et demi au Congo une vérification datée du jour, et refuse celle du lendemain', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23 23:30:00', 'UTC'));
    $ecole = Institution::factory()->create();
    $envoyer = function (string $jour) use ($ecole) {
        parAdministrateur();

        return relireEtConfirmer('/admin/invitations', [
            'email' => 'directrice@example.test', 'institution_id' => $ecole->id, 'role' => 'directeur',
            'verification_channel' => 'appel', 'verified_on' => $jour, 'verification_note' => 'Appel au secrétariat de l’école.',
        ]);
    };

    parAdministrateur()->get('/admin/invitations')->assertSee('name="verified_on" max="2026-12-24"', false);
    $envoyer('2026-12-25')->assertSessionHasErrors(['verified_on' => 'La date de vérification ne peut pas être dans le futur.']);
    $envoyer('2026-12-24')->assertSessionHasNoErrors();
    expect(SchoolInvitation::query()->sole()->verified_on->toDateString())->toBe('2026-12-24');
});

it('refuse depuis l\'administration un directeur sans vérification, un gestionnaire sans site et un site d\'une autre école', function (array $donnees, array $champsEnErreur) {
    Notification::fake();
    ['a' => $a, 'a1' => $a1, 'b1' => $b1] = deuxEcoles();
    $donnees = array_map(fn ($valeur) => match ($valeur) {
        '{a}' => $a->id,
        '{a1}' => $a1->id,
        '{b1}' => $b1->id,
        default => $valeur,
    }, $donnees);

    parAdministrateur()->from('/admin/invitations')->post('/admin/invitations', ['email' => 'nouveau@example.test', 'institution_id' => $a->id, ...$donnees])
        ->assertRedirect('/admin/invitations')->assertSessionHasErrors($champsEnErreur);

    expect(SchoolInvitation::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'directeur sans rien' => [['role' => 'directeur'], ['verification_channel', 'verified_on', 'verification_note']],
    'directeur avec une date future' => [['role' => 'directeur', 'verification_channel' => 'ecrit', 'verified_on' => '2999-01-01', 'verification_note' => 'Écrit reçu.'], ['verified_on']],
    'directeur avec une note trop longue' => [['role' => 'directeur', 'verification_channel' => 'ecrit', 'verified_on' => '2026-12-01', 'verification_note' => str_repeat('x', 301)], ['verification_note']],
    'gestionnaire sans site' => [['role' => 'gestionnaire_de_page'], ['campus_id']],
    'gestionnaire sur le site d\'une autre école' => [['role' => 'gestionnaire_de_page', 'campus_id' => '{b1}'], ['campus_id']],
    'rôle inconnu' => [['role' => 'administrateur'], ['role']],
    'adresse invalide' => [['role' => 'gestionnaire_de_page', 'campus_id' => '{a1}', 'email' => 'pas-une-adresse'], ['email']],
]);

it('ne trahit pas l\'existence d\'un compte : même réponse pour une adresse connue et inconnue', function () {
    Notification::fake();
    $a1 = Campus::factory()->publiee()->create();
    $a = $a1->institution;
    User::factory()->create(['email' => 'connu@example.test']);
    $reponses = [];

    foreach (['connu@example.test', 'inconnu@example.test'] as $adresse) {
        parAdministrateur();
        $reponse = relireEtConfirmer('/admin/invitations', ['email' => $adresse, 'institution_id' => $a->id, 'campus_id' => $a1->id, 'role' => 'gestionnaire_de_page', 'verification_channel' => 'appel', 'verified_on' => today()->toDateString(), 'verification_note' => 'Contact indépendant']);
        $reponses[] = [$reponse->status(), session('status'), session()->get('errors')?->all()];
    }

    expect($reponses[0])->toBe($reponses[1])->and(SchoolInvitation::query()->count())->toBe(2);
});

it('annule et renvoie depuis l\'administration, motif exigé', function () {
    Notification::fake();
    ['a1' => $a1] = deuxEcoles();
    $invitation = SchoolInvitation::factory()->gestionnaire($a1)->create();

    parAdministrateur()->from('/admin/invitations')->post(route('admin.invitations.annuler', $invitation), ['motif' => ''])->assertSessionHasErrors('motif');
    expect($invitation->fresh()->status)->toBe(StatutInvitation::EnAttente);

    parAdministrateur()->post(route('admin.invitations.renvoyer', $invitation), ['prolonger' => '1'])->assertRedirect(route('admin.invitations.index'));
    Notification::assertSentOnDemandTimes(InvitationEcole::class, 1);

    parAdministrateur();
    relireEtConfirmer(route('admin.invitations.annuler', $invitation), ['motif' => 'Mauvaise adresse'])->assertRedirect(route('admin.invitations.index'));
    expect($invitation->fresh()->status)->toBe(StatutInvitation::Annulee);

    parAdministrateur()->post(route('admin.invitations.annuler', '00000000-0000-4000-8000-000000000000'), ['motif' => 'Inconnue'])->assertNotFound();
});

it('n\'écrit qu\'une fois le refus d\'une invitation', function () {
    ['a' => $a, 'a1' => $a1] = deuxEcoles();

    $page = parAdministrateur()->from('/admin/invitations')->followingRedirects()->post('/admin/invitations', [
        'email' => 'nouveau@example.test', 'institution_id' => $a->id, 'campus_id' => $a1->id, 'role' => 'gestionnaire_de_page',
        'verification_channel' => 'appel', 'verified_on' => today()->toDateString(), 'verification_note' => 'Contact indépendant',
    ])->assertOk();

    expect(substr_count($page->getContent(), 'role="alert"'))->toBe(1);
});

// --- /mon-ecole/invitations

it('réserve /mon-ecole/invitations aux directeurs confirmés', function () {
    ['a1' => $a1, 'directeurA' => $directeur] = deuxEcoles();
    $gestionnaire = User::factory()->create();
    app(AccorderMandat::class)->handle($gestionnaire, RoleEcole::GestionnaireDePage, $a1->institution, $a1);

    $this->get('/mon-ecole/invitations')->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())->get('/mon-ecole/invitations')->assertRedirect(route('verification.notice'));
    $this->actingAs(User::factory()->create())->get('/mon-ecole/invitations')->assertForbidden();
    $this->actingAs($gestionnaire)->get('/mon-ecole/invitations')->assertForbidden();
    $this->actingAs(compteAdministrateur())->get('/mon-ecole/invitations')->assertForbidden();
    $this->actingAs($directeur)->get('/mon-ecole/invitations')->assertOk();
});

it('ne montre à un directeur que les sites et les invitations de son périmètre', function () {
    ['a1' => $a1, 'b1' => $b1, 'directeurA' => $directeur] = deuxEcoles();
    SchoolInvitation::factory()->gestionnaire($a1)->create(['email' => 'chez-nous@example.test']);
    SchoolInvitation::factory()->gestionnaire($b1)->create(['email' => 'chez-les-autres@example.test']);
    SchoolInvitation::factory()->directeurEtablissement($a1->institution)->create(['email' => 'directeur-a@example.test']);

    $this->actingAs($directeur)->get('/mon-ecole/invitations')
        ->assertOk()
        ->assertSee('Palmiers Centre')
        ->assertSee('Palmiers Nord')
        ->assertSee('chez-nous@example.test')
        ->assertDontSee('Flamboyants Sud')
        ->assertDontSee('Les Flamboyants')
        ->assertDontSee('chez-les-autres@example.test')
        ->assertDontSee('directeur-a@example.test');
});

it('laisse un directeur inviter un gestionnaire sur un site de son périmètre', function () {
    Notification::fake();
    ['a2' => $a2, 'directeurA' => $directeur] = deuxEcoles();

    $this->actingAs($directeur)->post('/mon-ecole/invitations', ['modele' => 'page', 'email' => 'Gestionnaire@Example.test', 'campus_id' => $a2->id])
        ->assertRedirect(route('ecole.invitations.index'));

    $invitation = SchoolInvitation::query()->sole();
    expect($invitation->email)->toBe('gestionnaire@example.test')
        ->and($invitation->role)->toBe(RoleEcole::GestionnaireDePage)
        ->and($invitation->campus_id)->toBe($a2->id)
        ->and($invitation->invited_by)->toBe($directeur->id);
});

it('refuse à un directeur un site d\'une autre école, un site inconnu et un champ rôle glissé dans la requête', function () {
    Notification::fake();
    ['b1' => $b1, 'a1' => $a1, 'directeurA' => $directeur] = deuxEcoles();

    $this->actingAs($directeur)->post('/mon-ecole/invitations', ['modele' => 'page', 'email' => 'x@example.test', 'campus_id' => $b1->id])->assertForbidden();
    $this->actingAs($directeur)->post('/mon-ecole/invitations', ['modele' => 'page', 'email' => 'x@example.test', 'campus_id' => '00000000-0000-4000-8000-000000000000'])->assertForbidden();
    $this->actingAs($directeur)->post('/mon-ecole/invitations', ['modele' => 'page', 'email' => 'x@example.test', 'campus_id' => $a1->id, 'role' => 'directeur', 'institution_id' => $b1->institution_id])->assertRedirect();

    $invitation = SchoolInvitation::query()->sole();
    expect($invitation->role)->toBe(RoleEcole::GestionnaireDePage)->and($invitation->institution_id)->toBe($a1->institution_id);
});

it('valide l\'adresse et le site d\'un directeur', function () {
    ['directeurA' => $directeur] = deuxEcoles();

    $this->actingAs($directeur)->from('/mon-ecole/invitations')->post('/mon-ecole/invitations', ['modele' => 'page', 'email' => 'pas-une-adresse'])
        ->assertSessionHasErrors(['email', 'campus_id']);
});

it('laisse un directeur annuler et renvoyer les invitations de son périmètre, et rien d\'autre', function () {
    Notification::fake();
    ['a1' => $a1, 'b1' => $b1, 'a' => $a, 'directeurA' => $directeur] = deuxEcoles();
    $chezNous = SchoolInvitation::factory()->gestionnaire($a1)->parUnDirecteur($directeur)->create();
    $chezLesAutres = SchoolInvitation::factory()->gestionnaire($b1)->create();
    $directeurDeA = SchoolInvitation::factory()->directeurEtablissement($a)->create();

    $this->actingAs($directeur)->post(route('ecole.invitations.renvoyer', $chezNous))->assertRedirect(route('ecole.invitations.index'));
    Notification::assertSentOnDemandTimes(InvitationEcole::class, 1);

    foreach ([$chezLesAutres, $directeurDeA, '00000000-0000-4000-8000-000000000000'] as $cible) {
        $this->actingAs($directeur)->post(route('ecole.invitations.annuler', $cible), ['motif' => 'Essai'])->assertNotFound();
        $this->actingAs($directeur)->post(route('ecole.invitations.renvoyer', $cible))->assertNotFound();
    }

    expect($chezLesAutres->fresh()->status)->toBe(StatutInvitation::EnAttente)
        ->and($directeurDeA->fresh()->status)->toBe(StatutInvitation::EnAttente);

    $this->actingAs($directeur)->from('/mon-ecole/invitations')->post(route('ecole.invitations.annuler', $chezNous), ['motif' => ''])->assertSessionHasErrors('motif');
    $this->actingAs($directeur)->post(route('ecole.invitations.annuler', $chezNous), ['motif' => 'Mauvaise personne'])->assertRedirect(route('ecole.invitations.index'));

    expect($chezNous->fresh()->status)->toBe(StatutInvitation::Annulee)
        ->and($chezNous->fresh()->cancelled_by)->toBe($directeur->id);
});

it('ne laisse pas un directeur prolonger l\'échéance en forçant le champ', function () {
    Notification::fake();
    ['a1' => $a1, 'directeurA' => $directeur] = deuxEcoles();
    $invitation = SchoolInvitation::factory()->gestionnaire($a1)->parUnDirecteur($directeur)->create(['expires_at' => now()->addDay()]);
    $echeance = $invitation->expires_at->copy();

    $this->actingAs($directeur)->post(route('ecole.invitations.renvoyer', $invitation), ['prolonger' => '1']);

    expect($invitation->fresh()->expires_at->equalTo($echeance))->toBeTrue();
});

// --- /mon-compte

it('montre à une personne ses seules invitations en attente et valables, sur un lieu actif', function () {
    ['a1' => $a1, 'b1' => $b1] = deuxEcoles();
    $compte = User::factory()->create(['email' => 'marie@example.test']);
    SchoolInvitation::factory()->gestionnaire($a1)->create(['email' => 'marie@example.test']);
    SchoolInvitation::factory()->gestionnaire($b1)->annulee()->create(['email' => 'marie@example.test']);
    SchoolInvitation::factory()->gestionnaire(Campus::factory()->publiee()->for($a1->institution)->create(['label' => 'Site échu']))->echue()->create(['email' => 'marie@example.test']);
    SchoolInvitation::factory()->gestionnaire(Campus::factory()->retiree()->for($a1->institution)->create(['label' => 'Site retiré']))->create(['email' => 'marie@example.test']);
    SchoolInvitation::factory()->gestionnaire(Campus::factory()->publiee()->create(['label' => 'Site d\'une autre']))->create(['email' => 'autre@example.test']);

    $this->actingAs($compte)->get('/mon-compte')
        ->assertOk()
        ->assertSee('Une invitation à examiner')
        ->assertSee('Palmiers Centre')
        ->assertSee('proposer des changements sur la page')
        ->assertDontSee('Gestionnaire de page')
        ->assertSee('Vous pouvez répondre jusqu’au')
        ->assertSee('Accepter')
        ->assertSee('Refuser')
        ->assertDontSee('Flamboyants Sud')
        ->assertDontSee('Site échu')
        ->assertDontSee('Site retiré')
        ->assertDontSee('Site d\'une autre');
});

it('dit « aucune invitation » à une personne sans invitation, et renvoie un compte non confirmé à la confirmation', function () {
    $this->actingAs(User::factory()->create())->get('/mon-compte')->assertOk()->assertSee('Aucune invitation en attente');
    $this->actingAs(User::factory()->unverified()->create())->get('/mon-compte')->assertRedirect(route('verification.notice'));
});

it('accepte une invitation depuis Mon compte : le mandat s\'ouvre et la liste se vide', function () {
    ['a1' => $a1,'directeurA' => $directeur] = deuxEcoles();
    $invitation = SchoolInvitation::factory()->gestionnaire($a1)->parUnDirecteur($directeur)->create();
    $compte = User::factory()->create(['email' => $invitation->email]);

    $this->actingAs($compte)->post(route('mon-compte.invitations.accepter', $invitation))
        ->assertRedirect(AdressesEcole::bienvenue(SchoolMembership::query()->where('user_id', $compte->id)->sole()));

    expect($compte->can('propose', $a1))->toBeTrue()
        ->and(SchoolMembership::query()->where('user_id', $compte->id)->count())->toBe(1);
    $this->actingAs($compte)->get('/mon-compte')->assertSee('Aucune invitation en attente');
});

it('refuse une invitation depuis Mon compte, sans ouvrir de mandat', function () {
    ['a1' => $a1] = deuxEcoles();
    $invitation = SchoolInvitation::factory()->gestionnaire($a1)->create();
    $compte = User::factory()->create(['email' => $invitation->email]);

    $this->actingAs($compte)->post(route('mon-compte.invitations.refuser', $invitation))->assertRedirect(route('mon-compte'));

    expect($invitation->fresh()->status)->toBe(StatutInvitation::Annulee)
        ->and(SchoolMembership::query()->where('user_id', $compte->id)->exists())->toBeFalse();
});

it('répond 404 pareillement à qui accepte ou refuse l\'invitation d\'un autre ou une invitation inconnue', function () {
    ['a1' => $a1] = deuxEcoles();
    $invitation = SchoolInvitation::factory()->gestionnaire($a1)->create();
    $intrus = User::factory()->create();
    $inconnue = '00000000-0000-4000-8000-000000000000';
    $mandatsAvant = SchoolMembership::query()->count();
    $corps = [];

    foreach ([$invitation->id, $inconnue] as $cible) {
        foreach (['accepter', 'refuser'] as $geste) {
            $reponse = $this->actingAs($intrus)->post(route("mon-compte.invitations.$geste", $cible));
            $reponse->assertNotFound();
            $corps[] = $reponse->getContent();
        }
    }

    expect(array_unique($corps))->toHaveCount(1)
        ->and($invitation->fresh()->status)->toBe(StatutInvitation::EnAttente)
        ->and(SchoolMembership::query()->count())->toBe($mandatsAvant);
    $this->actingAs($intrus)->post('/mon-compte/invitations/pas-un-uuid/accepter')->assertNotFound();
});

it('refuse d\'accepter à qui n\'est pas connecté ou n\'a pas confirmé son adresse', function () {
    ['a1' => $a1] = deuxEcoles();
    $invitation = SchoolInvitation::factory()->gestionnaire($a1)->create();
    User::factory()->unverified()->create(['email' => $invitation->email]);

    $this->post(route('mon-compte.invitations.accepter', $invitation))->assertRedirect(route('login'));
    $this->actingAs(User::query()->where('email', $invitation->email)->sole())->post(route('mon-compte.invitations.accepter', $invitation))
        ->assertRedirect(route('verification.notice'));

    expect($invitation->fresh()->status)->toBe(StatutInvitation::EnAttente);
});

it('montre dans Mon compte le refus d\'une invitation échue, et la passe à expirée', function () {
    ['a1' => $a1] = deuxEcoles();
    $invitation = SchoolInvitation::factory()->gestionnaire($a1)->create();
    $compte = User::factory()->create(['email' => $invitation->email]);
    $this->travel(15)->days();

    $this->actingAs($compte)->from('/mon-compte')->post(route('mon-compte.invitations.accepter', $invitation))
        ->assertRedirect('/mon-compte')->assertSessionHasErrors(['invitation' => 'Cette invitation a expiré.']);

    expect($invitation->fresh()->status)->toBe(StatutInvitation::Expiree);
});

it('n\'écrit une date limite et des gestes que pour une invitation encore en attente', function () {
    ['a1' => $a1] = deuxEcoles();
    $annulee = SchoolInvitation::factory()->gestionnaire($a1)->annulee()->create();
    $enAttente = SchoolInvitation::factory()->gestionnaire($a1)->create();
    $echue = SchoolInvitation::factory()->gestionnaire($a1)->echue()->create();

    foreach ([$annulee, $echue] as $close) {
        $this->blade('<x-invitation :invitation="$invitation" annuler="/a" renvoyer="/r" />', ['invitation' => $close->load(['institution', 'campus'])])
            ->assertDontSee('jusqu’au')
            ->assertDontSee('Annuler l’invitation');
    }

    $this->blade('<x-invitation :invitation="$invitation" annuler="/a" renvoyer="/r" />', ['invitation' => $enAttente->load(['institution', 'campus'])])
        ->assertSee('En attente, jusqu’au')
        ->assertSee('Annuler l’invitation');
});

it('ne promet pas un accès actif au rejeu d’une invitation après la fin du mandat', function (string $etat) {
    ['a1' => $site,'directeurA' => $directeur] = deuxEcoles();
    $invitation = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($directeur)->create();
    $compte = User::factory()->create(['email' => $invitation->email]);
    $url = route('mon-compte.invitations.accepter', $invitation);
    $this->actingAs($compte)->post($url)->assertRedirect(AdressesEcole::bienvenue($compte->schoolMemberships()->sole()));
    $mandat = $compte->schoolMemberships()->sole();
    $mandat->update(['status' => $etat, 'revoked_at' => $etat === 'retire' ? now() : null]);

    $this->post($url)->assertSessionHas('status', 'Cette invitation a déjà été acceptée. Cet accès est inactif.');
    expect($mandat->refresh()->status->value)->toBe($etat);
    expect($compte->schoolMemberships()->count())->toBe(1);
})->with(['suspendu', 'retire']);

it('interdit à la personne qui vérifie une direction de se nommer elle-même', function () {
    ['a' => $ecole] = deuxEcoles();
    $admin = enAdministrateur();
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))->post(route('admin.invitations.store'), [
        'email' => strtoupper($admin->email), 'institution_id' => $ecole->id, 'role' => 'directeur',
        'verified_on' => now()->toDateString(), 'verification_channel' => 'ecrit', 'verification_note' => 'Preuve fictive',
    ])->assertSessionHasErrors('invitation');
    $this->assertDatabaseCount('school_invitations', 0);
});

it('réserve la gestion de l’équipe à sa direction, même si une invitation NTanova précède sa prise de fonction', function () {
    Notification::fake();
    $site = Campus::factory()->publiee()->create();
    $cible = User::factory()->create();
    $donnees = ['email' => $cible->email, 'institution_id' => $site->institution_id, 'campus_id' => $site->id, 'role' => 'gestionnaire_de_page'];
    parAdministrateur()->post('/admin/invitations', $donnees)->assertSessionHasErrors(['verification_channel', 'verified_on', 'verification_note']);
    $donnees += ['verification_channel' => 'appel', 'verified_on' => today()->toDateString(), 'verification_note' => 'Appel indépendant.'];
    parAdministrateur();
    relireEtConfirmer('/admin/invitations', $donnees)->assertSessionHasNoErrors();
    $invitation = SchoolInvitation::sole();
    SchoolMembership::factory()->directeurEtablissement($site->institution)->create();
    parAdministrateur()->post('/admin/invitations', [...$donnees, 'email' => 'autre@example.test'])->assertSessionHasErrors('invitation');
    $this->actingAs($cible)->post(route('mon-compte.invitations.accepter', $invitation))->assertSessionHasErrors();
    expect($invitation->fresh()->status)->toBe(StatutInvitation::Annulee)
        ->and($cible->schoolMemberships()->exists())->toBeFalse();
});

it('ne promet pas un accès actif au rejeu quand le site est suspendu ou l’école supprimée', function (string $cas) {
    ['a' => $ecole, 'a1' => $site, 'directeurA' => $directeur] = deuxEcoles();
    $invitation = SchoolInvitation::factory()->gestionnaire($site)->parUnDirecteur($directeur)->create();
    $compte = User::factory()->create(['email' => $invitation->email]);
    $url = route('mon-compte.invitations.accepter', $invitation);
    $this->actingAs($compte)->post($url)->assertRedirect(AdressesEcole::bienvenue($compte->schoolMemberships()->sole()));
    $cas === 'site' ? $site->forceFill(['private_status' => 'suspendu'])->save() : $ecole->delete();

    $this->post($url)->assertSessionHas('status', 'Cette invitation a déjà été acceptée. Cet accès est inactif.');
    expect($compte->schoolMemberships()->count())->toBe(1);
})->with(['site', 'école']);

it('invite la direction d’un site dont la fiche est retirée, jamais un gestionnaire de page', function () {
    Notification::fake();
    ['a' => $ecole, 'a1' => $site] = deuxEcoles();
    $site->update(['publication' => 'retiree', 'retired_at' => now()]);
    $champs = ['email' => 'direction@example.test', 'institution_id' => $ecole->id, 'campus_id' => $site->id,
        'verification_channel' => 'appel', 'verified_on' => today()->toDateString(), 'verification_note' => 'Appel fictif'];
    SchoolMembership::query()->where('institution_id', $ecole->id)->delete();

    parAdministrateur()->get('/admin/invitations')->assertOk()->assertSee('Palmiers Centre');
    $this->post('/admin/invitations', ['role' => 'gestionnaire_de_page'] + $champs)->assertSessionHasErrors('campus_id');
    $this->assertDatabaseCount('school_invitations', 0);
    relireEtConfirmer('/admin/invitations', ['role' => 'directeur'] + $champs)->assertSessionHasNoErrors();
    expect(SchoolInvitation::sole()->campus_id)->toBe($site->id);
});
