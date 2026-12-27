<?php

use App\Actions\Identite\FermerCompte;
use App\Actions\Invitations\AccepterInvitation;
use App\Actions\Invitations\InviterDansUneEcole;
use App\Actions\Mandats\RetirerMandat;
use App\Actions\Mandats\SuspendreMandat;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolFunction;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Notifications\InvitationEcole;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

/*
 * Une direction confie une partie de son travail : elle dit quoi, la personne comprend, et le droit s'arrête net quand il est retiré.
 */

beforeEach(function () {
    Notification::fake();
    $this->site = Campus::factory()->publiee()->create(['public_number' => 610310, 'public_slug' => 'les-palmiers']);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->page = route('ecole.page.invitations.index', 610310);
    $this->inviter = fn (string $modele, string $email = 'aide@exemple.test', array $champs = []) => $this->actingAs($this->direction->user)
        ->post(route('ecole.page.invitations.store', 610310), ['modele' => $modele, 'email' => $email, 'campus_id' => $this->site->id, ...$champs]);
    $this->accepter = fn (SchoolInvitation $invitation): SchoolMembership => app(AccepterInvitation::class)
        ->handle($invitation->id, User::factory()->create(['email' => $invitation->email]));
    $this->principal = fn (string $html): string => trim(preg_replace('/\s+/u', ' ', HTMLDocument::createFromString(str_replace('<', ' <', $html), LIBXML_NOERROR)->querySelector('main')->textContent));
});

test('la direction choisit ce qu’elle confie, sans rien de choisi d’avance ni de mot de métier', function () {
    $html = $this->actingAs($this->direction->user)->get($this->page)->assertOk()
        ->assertSeeText('Tenir la page')->assertSeeText('Répondre aux parents')->getContent();
    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    expect($document->querySelectorAll('input[name="modele"]')->length)->toBe(3)
        ->and($document->querySelector('main input[checked]'))->toBeNull();
    foreach ([$html, $this->get(route('ecole.page.equipe.index', 610310))->assertOk()->getContent()] as $page) {
        expect(($this->principal)($page))->not->toMatch('/\b(mandats?|permissions?|rôles?|fonctions?|attributions?|gestionnaires?)\b/iu');
    }
    ($this->inviter)('', champs: ['modele' => null])->assertSessionHasErrors('modele');
    ($this->inviter)('directeur')->assertSessionHasErrors('modele');
    expect(SchoolInvitation::count())->toBe(0);
});

test('chaque modèle ouvre ce qu’il annonce et rien de plus', function (string $modele, bool $page, bool $questions) {
    ($this->inviter)($modele)->assertRedirect()->assertSessionHasNoErrors();
    $acces = ($this->accepter)(SchoolInvitation::sole());
    $question = SchoolEnquiry::factory()->pourSite($this->site)->create();

    $this->actingAs($acces->user);
    expect($acces->user->can('propose', [$this->site, $acces]))->toBe($page);
    $this->get(route('ecole.page.questions.lire', [610310, $question]))->assertStatus($questions ? 200 : 404);
    $this->post(route('ecole.page.questions.repondre', [610310, $question]), ['reponse' => 'Oui, le samedi.'])->assertStatus($questions ? 302 : 404);
    foreach (['ecole.page.equipe.index', 'ecole.page.invitations.index', 'ecole.page.fonctions.index', 'ecole.page.difficultes.index'] as $reserve) {
        $this->get(route($reserve, 610310))->assertNotFound();
    }
    $this->get(route('ecole.page.accords.index', [610310, 'frais']))->assertNotFound();
    $equipe = ($this->principal)($this->actingAs($this->direction->user)->get(route('ecole.page.equipe.index', 610310))->getContent());
    expect(str_contains($equipe, 'proposer des changements sur la page'))->toBe($page)
        ->and(str_contains($equipe, 'lire les questions des parents et y répondre'))->toBe($questions);
})->with([
    'tenir la page' => ['page', true, false], 'répondre aux parents' => ['questions', false, true], 'les deux' => ['page_questions', true, true],
]);

test('le même modèle réutilise la même fonction, sauf si l’école l’a changée depuis', function () {
    ($this->inviter)('questions', 'une@exemple.test')->assertSessionHasNoErrors();
    ($this->inviter)('questions', 'deux@exemple.test')->assertSessionHasNoErrors();
    $fonction = SchoolFunction::sole();
    expect($fonction->permissions)->toBe(['questions.repondre'])->and($fonction->campus_id)->toBe($this->site->id);

    $fonction->forceFill(['permissions' => ['page.consulter', 'page.proposer', 'questions.repondre'], 'revision' => 2])->save();
    ($this->inviter)('questions', 'trois@exemple.test')->assertSessionHasNoErrors();
    expect(SchoolInvitation::query()->where('email', 'trois@exemple.test')->sole()->fonction->permissions)->toBe(['questions.repondre']);
    // Une invitation refusée ne laisse pas derrière elle la fonction préparée pour elle.
    ($this->inviter)('page_questions', $this->direction->user->email)->assertSessionHasErrors();
    expect(SchoolFunction::count())->toBe(2);
});

test('un accès composé par l’école se confie au même endroit, dans la version que la direction a lue', function () {
    $fonction = SchoolFunction::factory()->create(['institution_id' => $this->site->institution_id, 'campus_id' => $this->site->id, 'template' => 'secretariat', 'name' => 'Accueil du soir', 'permissions' => ['questions.repondre']]);
    $this->actingAs($this->direction->user)->get($this->page)->assertSeeText('Accueil du soir')->assertSee('value="'.$fonction->id.'.1"', false);
    ($this->inviter)($fonction->id.'.2')->assertSessionHasErrors('modele');
    ($this->inviter)(SchoolFunction::factory()->create()->id.'.1')->assertSessionHasErrors('modele');
    ($this->inviter)($fonction->id.'.1')->assertSessionHasNoErrors();
    expect(SchoolInvitation::sole()->school_function_id)->toBe($fonction->id);
});

test('« Tenir la page » pour un temps s’arrête à la date dite', function () {
    $jour = fn ($date) => $date->timezone('Africa/Brazzaville')->format('Y-m-d\TH:i');
    ($this->inviter)('page', champs: ['fin' => $jour(now()->subDay())])->assertSessionHasErrors('fin');
    ($this->inviter)('page', champs: ['fin' => $jour(now()->addDays(3))])->assertSessionHasNoErrors();
    $acces = ($this->accepter)(SchoolInvitation::sole());
    expect($acces->role)->toBe(RoleEcole::Personnel)->and($acces->user->can('propose', [$this->site, $acces]))->toBeTrue();
    $this->travel(4)->days();
    expect($acces->user->can('propose', [$this->site, $acces]))->toBeFalse();
});

test('un lieu d’une autre école ne se confie avec aucun modèle', function (string $modele) {
    $ailleurs = Campus::factory()->publiee()->create();
    ($this->inviter)($modele, champs: ['campus_id' => $ailleurs->id])->assertForbidden();
    expect(SchoolInvitation::count() + SchoolFunction::count())->toBe(0);
})->with(['page', 'questions', 'page_questions']);

test('« Renvoyer » garde une seule invitation valable, avec les limites d’un premier envoi', function (string $modele) {
    ($this->inviter)($modele)->assertSessionHasNoErrors();
    $premiere = SchoolInvitation::sole();
    $renvoyer = fn (SchoolInvitation $i) => $this->actingAs($this->direction->user)->post(route('ecole.page.invitations.renvoyer', [610310, $i]));
    $renvoyer($premiere)->assertSessionHasNoErrors();
    expect(SchoolInvitation::count())->toBe(1);
    Notification::assertSentOnDemandTimes(InvitationEcole::class, 2);

    $this->travel(15)->days();
    $this->get($this->page)->assertSeeText('Expirée')->assertSeeText('Renvoyer');
    $renvoyer($premiere)->assertSessionHasNoErrors();
    $seconde = SchoolInvitation::query()->pending()->sole();
    expect($seconde->id)->not->toBe($premiere->id)->and($seconde->email)->toBe($premiere->email)->and($seconde->role)->toBe($premiere->role)
        ->and($seconde->school_function_id)->toBe($premiere->school_function_id)->and($premiere->refresh()->status)->toBe(StatutInvitation::Expiree);
    // L'ancienne ne peut pas en ouvrir une troisième, et son bouton a disparu.
    $renvoyer($premiere)->assertSessionHasErrors('invitation');
    expect(SchoolInvitation::query()->pending()->count())->toBe(1);
    expect(substr_count($this->get($this->page)->getContent(), '/renvoyer'))->toBe(1);

    $acces = ($this->accepter)($seconde);
    $this->actingAs($this->direction->user)->get($this->page)->assertSeeText('Acceptée')->assertDontSee('/renvoyer');
    $renvoyer($seconde)->assertSessionHasErrors('invitation');
    expect($acces->user->schoolMemberships()->count())->toBe(1);
})->with(['page', 'questions']);

test('une invitation à un compte effacé dit « Compte fermé », sans adresse technique, et ne repart pas même par une adresse directe', function (string $modele) {
    ($this->inviter)($modele)->assertSessionHasNoErrors();
    $invitation = SchoolInvitation::sole();
    // Restée sans réponse jusqu'à sa date limite : la fermeture ne l'annule plus, elle garde « Renvoyer ».
    $this->travel(15)->days();
    $partant = User::factory()->create(['email' => $invitation->email]);
    expect(app(FermerCompte::class)->fermer($partant))->toBeTrue();
    $this->travel(FermerCompte::JOURS)->days();
    $this->artisan('donnees:purger')->assertSuccessful();
    expect($invitation->refresh()->email)->toBe($partant->refresh()->email)->toEndWith('@compte-ferme.invalid')->and($invitation->status)->toBe(StatutInvitation::Expiree);

    $envois = count(Notification::sentNotifications(), COUNT_RECURSIVE);
    $this->actingAs($this->direction->user)->get($this->page)->assertOk()->assertSeeText('Compte fermé')->assertDontSee('compte-ferme.invalid', false)->assertDontSee('/renvoyer', false);
    $this->from($this->page)->followingRedirects()->post(route('ecole.page.invitations.renvoyer', [610310, $invitation]))->assertOk()
        ->assertSeeText('Cette personne a fermé son compte')->assertDontSee('compte-ferme.invalid', false);
    ($this->inviter)($modele, $invitation->email)->assertRedirect()->assertSessionHasErrors();
    expect(SchoolInvitation::count())->toBe(1)->and(count(Notification::sentNotifications(), COUNT_RECURSIVE))->toBe($envois);
})->with(['page', 'questions']);

test('renvoyer compte dans la limite d’invitations par heure', function () {
    ($this->inviter)('page')->assertSessionHasNoErrors();
    RateLimiter::increment('invitations:'.$this->direction->user_id, 3600, InviterDansUneEcole::LIMITE_PAR_HEURE);
    $this->post(route('ecole.page.invitations.renvoyer', [610310, SchoolInvitation::sole()]))->assertSessionHasErrors('invitation');
    Notification::assertSentOnDemandTimes(InvitationEcole::class, 1);
});

test('renvoyer une invitation que personne ne pourrait plus accepter l’annule et le dit', function () {
    ($this->inviter)('questions')->assertSessionHasNoErrors();
    $invitation = SchoolInvitation::sole();
    $invitation->fonction->forceFill(['revision' => 2])->save();
    $this->post(route('ecole.page.invitations.renvoyer', [610310, $invitation]))->assertSessionHasErrors('invitation');
    expect($invitation->refresh()->status)->toBe(StatutInvitation::Annulee);
    Notification::assertSentOnDemandTimes(InvitationEcole::class, 1);
});

test('la personne invitée lit ce qu’elle pourra faire, puis arrive dans la bonne école', function () {
    ($this->inviter)('page_questions')->assertSessionHasNoErrors();
    $invitation = SchoolInvitation::sole();
    $courrier = implode(' ', (new InvitationEcole($invitation))->toMail(new stdClass)->introLines);
    expect($courrier)->toContain('proposer des changements sur la page et lire les questions des parents et y répondre')->not->toContain('Rôle');

    $personne = User::factory()->create(['email' => $invitation->email]);
    $this->actingAs($personne)->get(route('mon-compte'))->assertSeeText($this->site->institution->name)->assertSeeText('proposer des changements sur la page');
    $this->post(route('mon-compte.invitations.accepter', $invitation))->assertRedirect(route('ecole.page.espace', [610310, 'bienvenue' => 1]));
    $this->get(route('ecole.page.espace', [610310, 'bienvenue' => 1]))->assertOk()->assertSeeText('Invitation acceptée. Ici, vous pouvez proposer des changements sur la page');
    $this->get(route('ecole.page.espace', 610310))->assertOk()->assertDontSeeText('Invitation acceptée');
});

test('un accès arrêté pendant la visite ferme tout, le dit à la personne, et à elle seule', function (string $geste, string $phrase) {
    ($this->inviter)('page_questions')->assertSessionHasNoErrors();
    $acces = ($this->accepter)(SchoolInvitation::sole());
    $question = SchoolEnquiry::factory()->pourSite($this->site)->create();
    $lire = route('ecole.page.questions.lire', [610310, $question]);
    $this->actingAs($acces->user)->get($lire)->assertOk();
    $geste === 'retirer' ? app(RetirerMandat::class)->handle($acces, 'Fin de mission', $this->direction->user) : app(SuspendreMandat::class)->handle($acces, 'Fin de mission', $this->direction->user);

    foreach ([$lire, route('ecole.page.questions.index', 610310), route('ecole.page.espace', 610310), route('ecole.page.hub', 610310)] as $url) {
        $this->actingAs($acces->user)->get($url)->assertNotFound()->assertSeeText($phrase)->assertDontSeeText('Fin de mission')
            ->assertDontSeeText($this->site->institution->name)->assertDontSeeText($question->question);
        $this->getJson($url)->assertNotFound();
    }
    $liste = $this->actingAs($this->direction->user)->get($this->page)->assertSeeText('Acceptée');
    $geste === 'retirer' ? $liste->assertSeeText('Accès retiré depuis') : $liste->assertDontSeeText('Accès retiré depuis');
    $this->actingAs($acces->user);
    $this->post(route('ecole.page.questions.repondre', [610310, $question]), ['reponse' => 'Réponse tardive'])->assertNotFound()
        ->assertSeeText('n’a pas été pris en compte');
    expect($question->refresh()->answered_at)->toBeNull();
    $this->actingAs(User::factory()->create())->get($lire)->assertNotFound()->assertDontSeeText($phrase);
})->with(['retirer' => ['retirer', 'Votre accès à cette école a pris fin'], 'suspendre' => ['suspendre', 'Votre accès à cette école est en pause']]);

test('ne plus confier les questions laisse la page et explique pourquoi elles ne s’ouvrent plus', function () {
    $acces = SchoolMembership::factory()->gestionnaire($this->site)->create(['can_answer_enquiries' => true]);
    $questions = route('ecole.page.questions.index', 610310);
    $this->actingAs($acces->user)->get($questions)->assertOk();
    $this->actingAs($this->direction->user)->post(route('ecole.page.equipe.questions', [610310, $acces]), ['autoriser' => '0'])->assertRedirect();
    $this->actingAs($acces->user)->get($questions)->assertNotFound()->assertSeeText('Les questions des parents ne vous sont pas confiées');
    $this->get(route('ecole.page.hub', 610310))->assertOk();
});

test('un envoi depuis un écran resté ouvert dit que l’accès a pris fin, en page comme en JavaScript', function () {
    ($this->inviter)('page')->assertSessionHasNoErrors();
    $acces = ($this->accepter)(SchoolInvitation::sole());
    $photos = route('ecole.page.rubrique.enregistrer', [610310, 'photos-et-logo']);
    $this->actingAs($acces->user)->get(route('ecole.page.rubrique', [610310, 'photos-et-logo']))->assertOk();
    app(RetirerMandat::class)->handle($acces, 'Fin de mission', $this->direction->user);
    $phrase = 'Votre accès à cette école a pris fin. Vous ne pouvez plus rien y lire ni y envoyer.';

    $this->postJson($photos, ['kind' => 'gallery'])->assertNotFound()->assertJson(['acces' => 'arrete', 'message' => $phrase]);
    foreach ([$photos, route('ecole.page.rubrique.enregistrer', [610310, 'admissions']), route('ecole.page.formations.agir', [610310, $this->site->id]), route('ecole.page.retrait-urgent', 610310)] as $url) {
        $this->post($url, ['kind' => 'logo'])->assertNotFound()->assertSeeText($phrase)->assertSeeText('n’a pas été pris en compte');
    }
    // Une autre personne ne reçoit rien de plus qu'une adresse introuvable.
    $this->actingAs(User::factory()->create())->postJson($photos)->assertNotFound()->assertJsonMissingPath('acces');
});

test('« Accès sur mesure » ne montre que ce que la direction a composé, sans numéro de version', function () {
    ($this->inviter)('questions')->assertSessionHasNoErrors();
    $url = route('ecole.page.fonctions.index', 610310);
    $this->actingAs($this->direction->user)->get($url)->assertOk()->assertDontSeeText('Accès déjà composés')->assertDontSeeText('version');
    $compose = SchoolFunction::factory()->create(['institution_id' => $this->site->institution_id, 'campus_id' => $this->site->id, 'name' => 'Accueil du matin', 'permissions' => ['page.consulter']]);
    $this->get($url)->assertSeeText('Accès déjà composés')->assertSeeText('Accueil du matin')->assertDontSeeText('version');
    $this->get(route('ecole.page.fonctions.index', [610310, 'fonction' => $compose->id]))->assertOk()->assertSeeText('Modifier « Accueil du matin »')->assertDontSeeText('version');
});

test('les mots de l’accueil valent pour la personne invitée', function () {
    ($this->inviter)('questions')->assertSessionHasNoErrors();
    $secretaire = ($this->accepter)(SchoolInvitation::sole());
    $this->actingAs($secretaire->user)->get(route('ecole.page.espace', 610310))->assertOk()
        ->assertSeeText('La page de l’école ne vous est pas confiée.')->assertDontSeeText('cette fonction');
});
