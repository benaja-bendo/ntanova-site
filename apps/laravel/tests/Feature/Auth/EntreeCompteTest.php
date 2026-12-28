<?php

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

const AVIS_DEMONSTRATION = 'Démonstration · Utilisez uniquement des informations fictives';

test('les pages publiques gardent le même en-tête avant et après un passage par la connexion', function () {
    foreach (['/', '/orienter/', '/pour-les-ecoles/'] as $page) {
        $neuf = $this->get($page)->assertOk()->assertHeaderMissing('Set-Cookie')->assertSeeText('Mon compte')->getContent();
        $revenu = $this->withUnencryptedCookie(config('session.cookie'), 'visite-sans-identite')->get($page)->assertOk()->getContent();
        expect($revenu)->toBe($neuf);
    }
});

test('chaque écran d’accès garde le cadre du site, un titre et des champs reconnus par un gestionnaire de mots de passe', function (string $adresse, array $champs) {
    config(['mail.default' => 'smtp']);
    $reponse = $this->get($adresse)->assertOk()->assertSee('class="vitrine acces"', false)->assertSee('class="pied-accueil"', false)
        ->assertSee('<meta name="robots" content="noindex">', false)->assertDontSee('rel="canonical"', false);
    expect(substr_count($reponse->getContent(), '<h1'))->toBe(1);
    foreach ($champs as $nom => $usage) {
        expect($reponse->getContent())->toMatch('/<input id="'.$nom.'"[^>]*autocomplete="'.$usage.'"/');
    }
})->with([
    'connexion' => ['/login', ['email' => 'username', 'password' => 'current-password']],
    'inscription' => ['/register', ['name' => 'name', 'email' => 'username', 'password' => 'new-password', 'password_confirmation' => 'new-password']],
    'oubli' => ['/forgot-password', ['email' => 'username']],
    'nouveau mot de passe' => ['/reset-password/jeton-fictif', ['email' => 'username', 'password' => 'new-password']],
]);

test('un refus se lit près du champ, relié à lui', function () {
    $this->from('/login')->followingRedirects()->post(route('login.store'), ['email' => 'inconnue@exemple.test', 'password' => 'faux'])
        ->assertSee('aria-describedby="erreur-email"', false)->assertSee('id="erreur-email"', false)
        ->assertSee('value="inconnue@exemple.test"', false);
});

test('l’avis de démonstration suit son réglage, jamais la seule absence d’indexation', function () {
    config(['annuaire.indexable' => false, 'espaces.demonstration' => false]);
    $this->get('/login')->assertDontSeeText(AVIS_DEMONSTRATION);
    $this->get('/')->assertDontSeeText('Démonstration · Données fictives');

    config(['espaces.demonstration' => true]);
    foreach (['/login', '/register'] as $page) {
        $this->get($page)->assertSeeText(AVIS_DEMONSTRATION)->assertDontSeeText('Démonstration locale')->assertDontSee('Simuler la connexion Google');
    }
    $this->get('/')->assertSeeText('Démonstration · Données fictives');
    $this->get('/simulation/courrier')->assertNotFound();
});

test('un site de démonstration ne garde aucune adresse réelle à l’inscription', function () {
    Mail::fake();
    config(['espaces.demonstration' => true]);
    $envoi = ['name' => 'Nom inventé', 'password' => 'un-mot-de-passe-solide', 'password_confirmation' => 'un-mot-de-passe-solide'];
    $this->post(route('register.store'), $envoi + ['email' => 'quelqu-un@fournisseur.example'])->assertSessionHasErrors('email');
    $this->assertDatabaseCount('users', 0);
    $this->post(route('register.store'), $envoi + ['email' => 'inventee@exemple.test'])->assertSessionHasNoErrors();
    $this->assertDatabaseCount('users', 1);
});

test('aucun écran ne promet un e-mail que le serveur n’envoie pas', function () {
    config(['mail.default' => 'array']);
    $this->get('/forgot-password')->assertOk()->assertSeeText('Ce site n’envoie aucun e-mail')->assertDontSee('name="email"', false);
    $attente = User::factory()->unverified()->create();
    $this->actingAs($attente)->get(route('verification.notice'))->assertOk()
        ->assertSeeText('Ce site n’envoie aucun e-mail')->assertDontSeeText('vous a été envoyé')->assertDontSeeText('Renvoyer l’e-mail')
        ->assertSeeText('Se déconnecter');

    config(['mail.default' => 'smtp']);
    $this->get(route('verification.notice'))->assertSeeText(['vous a été envoyé', 'Renvoyer l’e-mail']);
});

test('les formulaires ouverts à tous sont limités par adresse réseau, pas leur lecture', function () {
    foreach (range(1, 12) as $essai) {
        $this->post(route('register.store'), ['email' => "essai{$essai}@exemple.test"])->assertSessionHasErrors('name');
    }
    $this->post(route('register.store'), ['email' => 'essai13@exemple.test'])->assertTooManyRequests();
    $this->post(route('password.email'), ['email' => 'essai@exemple.test'])->assertTooManyRequests();
    $this->get('/register')->assertOk();
    // Se connecter garde sa propre limite.
    $this->post(route('login.store'), ['email' => 'essai@exemple.test', 'password' => 'faux'])->assertSessionHasErrors('email');
});

test('une connexion Google annulée ramène à l’e-mail sans appel ni perte de la page demandée', function () {
    Http::preventStrayRequests();
    config(['services.google' => ['enabled' => true, 'client_id' => 'fictif', 'client_secret' => 'fictif', 'redirect' => '/connexion/google/retour']]);
    $this->get(route('mon-compte.espaces'))->assertRedirect(route('login'));
    $this->get(route('login'))->assertSeeText(['Continuer avec Google', 'ou par e-mail'])->assertDontSeeText('Simul');
    $depart = $this->get(route('google.depart'))->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url((string) $depart, PHP_URL_QUERY), $demande);

    expect($demande['scope'])->toBe('openid email')
        ->and($demande['code_challenge_method'])->toBe('S256')
        ->and($demande['code_challenge'])->not->toBeEmpty();
    $this->get(route('google.retour', ['error' => 'access_denied', 'state' => $demande['state']]))->assertRedirect(route('login'))
        ->assertSessionMissing('state')->assertSessionMissing('code_verifier')
        ->assertSessionHasErrors(['google' => 'Connexion Google annulée. Vous pouvez réessayer ou utiliser votre adresse e-mail.'])
        ->assertSessionHas('url.intended', route('mon-compte.espaces'));
    $this->get(route('google.retour', ['code' => 'rejeu', 'state' => $demande['state']]))->assertSessionHasErrors('google');
    $this->assertGuest();

    $compte = User::factory()->create();
    $this->post(route('login.store'), ['email' => $compte->email, 'password' => 'password'])->assertRedirect(route('mon-compte.espaces'));
});

test('le rappel sur la durée de l’administration ne se montre qu’à ses comptes', function (bool $interne) {
    $compte = $interne ? agentInterne() : User::factory()->withTwoFactor()->create();
    $this->get('/login')->assertDontSeeText('administration');
    $this->post(route('login.store'), ['email' => $compte->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));
    $page = $this->get(route('two-factor.login'))->assertOk()->assertSee('autocomplete="one-time-code"', false);
    $interne ? $page->assertSeeText('L’administration demande une nouvelle connexion') : $page->assertDontSeeText('L’administration');
})->with([true, false]);

test('« Je représente cette école » rappelle le site choisi et y revient, avec ou sans double vérification', function (bool $double) {
    $ecole = Institution::factory()->create(['name' => 'Institut fictif des Passerelles']);
    foreach ([812371 => 'Bacongo', 812372 => 'Tié-Tié'] as $numero => $label) {
        Campus::factory()->publiee()->for($ecole)->create(['public_number' => $numero, 'public_slug' => 'passerelles', 'label' => $label, 'city' => 'Ville fictive']);
    }
    $adresse = route('representation.index', ['numero' => 812372]);
    $this->get($adresse)->assertRedirect(route('login'));
    foreach (['/login', '/register'] as $page) {
        $this->get($page)->assertSeeText('Demande d’accès pour Institut fictif des Passerelles · Tié-Tié · Ville fictive')->assertDontSeeText('Bacongo');
    }
    $compte = $double ? User::factory()->withTwoFactor()->create() : User::factory()->create();
    $entree = $this->post(route('login.store'), ['email' => $compte->email, 'password' => 'password']);
    if ($double) {
        $entree->assertRedirect(route('two-factor.login'));
        $entree = $this->post(route('two-factor.login.store'), ['code' => codeActuel($compte)]);
    }
    $entree->assertRedirect($adresse);
    $this->get($adresse)->assertOk()->assertSeeText('Tié-Tié')->assertDontSeeText('Bacongo');
})->with(['mot de passe seul' => false, 'double vérification' => true]);

test('la question choisie sur la fiche survit à la double vérification et l’annulation ramène au même choix', function () {
    $ecole = Institution::factory()->create();
    $site = Campus::factory()->for($ecole)->publiee()->create(['public_number' => 523490, 'public_slug' => 'les-palmiers', 'label' => null]);
    CampusCycle::factory()->for($site)->create(['cycle' => 'autre_formation']);
    CampusProgram::factory()->for($site)->create(['cycle' => 'autre_formation', 'title' => 'Anglais', 'public_code' => 'anglais',
        'sessions' => [['code' => 'soir', 'title' => 'Débutants du soir', 'days' => [2], 'starts_at' => '18:30', 'ends_at' => '20:00']]]);
    SchoolMembership::factory()->directeurEtablissement($ecole)->create();
    $choix = ['formation' => 'anglais', 'groupe' => 'soir'];
    $question = route('dialogue.ecrire', [523490, ...$choix, 'sujet' => 'formation']);
    $compte = User::factory()->withTwoFactor()->create();

    $this->get($question)->assertRedirect(route('login'));
    foreach (['/login', '/register'] as $page) {
        $this->get($page)->assertSee('href="'.e($site->adressePublique().'/?'.http_build_query($choix)).'"', false);
    }
    $this->post(route('login.store'), ['email' => $compte->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));
    $this->post(route('two-factor.login.store'), ['code' => codeActuel($compte)])->assertRedirect($question);
    $this->get($question)->assertOk()->assertSeeText('Débutants du soir');
    $this->assertDatabaseCount('school_enquiries', 0);
});
