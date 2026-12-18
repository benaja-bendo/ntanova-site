<?php

declare(strict_types=1);

use App\Http\Middleware\ExigerDeuxFacteurs;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\FauxServiceDIdentite as Faux;

/*
 * Lot 10 : la connexion par Supabase Auth, côté serveur, contre un faux service d'identité. Les mêmes parcours contre
 * la vraie pile locale : ConnexionParSupabaseTest. L'intégration à l'authentification native : AuthentificationNativeTest.
 */

beforeEach(function () {
    config(['ntanova.donnees.url' => Faux::AUTH, 'ntanova.donnees.cle_publique' => 'cle-publique-fictive']);
});

it('renvoie le visiteur vers la connexion, sans rien demander au service d’identité', function () {
    Http::fake();

    $this->get('/compte')->assertRedirectToRoute('connexion');
    Http::assertNothingSent();
});

it('sert un formulaire de connexion protégé, privé et non indexé', function () {
    $reponse = $this->get('/connexion')->assertOk();

    $reponse->assertSee('name="_token"', false)
        ->assertSee('noindex,nofollow', false)
        ->assertSee('autocomplete="current-password"', false);
    expect($reponse->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

it('ouvre la session avec le bon mot de passe et ne montre jamais les jetons', function () {
    Faux::installer();

    $this->post('/connexion', ['courriel' => 'rose@recette.invalid', 'mot_de_passe' => 'bon-mot-de-passe'])
        ->assertRedirectToRoute('compte')
        ->assertSessionHas('personne.renouvellement', 'renouvellement-a');

    $page = $this->get('/compte')->assertOk()->assertSee('Rose [Exemple]')->assertSee('Mot de passe');
    expect($page->getContent())->not->toContain(Faux::jeton())->not->toContain('renouvellement-a');
    Http::assertSent(fn (Request $r) => $r->url() === Faux::AUTH.'/auth/v1/user' && $r->hasHeader('Authorization', 'Bearer '.Faux::jeton()));
});

it('refuse un mauvais mot de passe sans le renvoyer dans le formulaire', function () {
    Faux::installer();

    $this->from(route('connexion'))
        ->post('/connexion', ['courriel' => 'rose@recette.invalid', 'mot_de_passe' => 'mauvais'])
        ->assertRedirectToRoute('connexion')
        ->assertSessionHasErrors(['courriel' => 'L’adresse ou le mot de passe ne correspond à aucun compte.'])
        ->assertSessionHasInput('courriel', 'rose@recette.invalid')
        ->assertSessionMissing('personne');
    expect(session()->getOldInput('mot_de_passe'))->toBeNull();
});

it('valide le formulaire avant d’appeler le service d’identité', function () {
    Http::fake();

    $this->post('/connexion', ['courriel' => 'pas-une-adresse', 'mot_de_passe' => ''])
        ->assertSessionHasErrors(['courriel', 'mot_de_passe']);
    Http::assertNothingSent();
});

it('renouvelle en silence un jeton qui expire dans la minute', function () {
    Faux::installer();

    $this->withSession(Faux::sessionOuverte(dans: 30))->get('/compte')
        ->assertOk()
        ->assertSessionHas('personne.renouvellement', 'renouvellement-b')
        ->assertSessionHas('personne.acces', Faux::jeton(marque: 'b'));
});

it('ferme la session quand le renouvellement est refusé (session expirée ou révoquée)', function () {
    Faux::installer();
    $expiree = Faux::sessionOuverte(dans: -10);
    $expiree['personne']['renouvellement'] = 'renouvellement-revoque';

    $this->withSession($expiree)->get('/compte')
        ->assertRedirectToRoute('connexion')
        ->assertSessionMissing('personne');
});

it('ferme la session qu’Auth ne reconnaît plus : déconnexion ailleurs ou compte supprimé', function () {
    Faux::installer(statutUtilisateur: 403);

    $this->withSession(Faux::sessionOuverte())->get('/compte')
        ->assertRedirectToRoute('connexion')
        ->assertSessionHas('statut', 'La session est fermée : expirée, déconnectée ailleurs ou compte supprimé.')
        ->assertSessionMissing('personne');
});

it('refuse un compte sans profil NTanova', function () {
    Faux::installer(profils: []);

    $this->withSession(Faux::sessionOuverte())->get('/compte')
        ->assertRedirectToRoute('connexion')
        ->assertSessionHas('statut', 'Ce compte n’a pas de profil NTanova.')
        ->assertSessionMissing('personne');
});

it('demande le code quand une page exige le second facteur, puis y mène', function () {
    Route::middleware(['web', 'auth', ExigerDeuxFacteurs::class])
        ->get('/essai-deux-facteurs', fn () => 'administration');
    Faux::installer(facteurs: [['id' => 'facteur-1', 'factor_type' => 'totp', 'status' => 'verified']]);

    $this->withSession(Faux::sessionOuverte())->get('/essai-deux-facteurs')->assertRedirectToRoute('connexion.code');
    $this->get('/connexion/code')->assertOk()->assertSee('autocomplete="one-time-code"', false);
    $this->post('/connexion/code', ['code' => '000000'])->assertSessionHasErrors(['code' => 'Ce code n’est pas le bon, ou il a expiré.']);
    $this->post('/connexion/code', ['code' => '123456'])
        ->assertRedirectContains('/essai-deux-facteurs')
        ->assertSessionHas('personne.acces', Faux::jeton('aal2', 'c'));
});

it('refuse une page à second facteur à un compte qui n’en a pas', function () {
    Route::middleware(['web', 'auth', ExigerDeuxFacteurs::class])
        ->get('/essai-deux-facteurs', fn () => 'administration');
    Faux::installer();

    $this->withSession(Faux::sessionOuverte())->get('/essai-deux-facteurs')->assertForbidden();
});

it('laisse passer une session déjà au second facteur', function () {
    Route::middleware(['web', 'auth', ExigerDeuxFacteurs::class])
        ->get('/essai-deux-facteurs', fn () => 'administration');
    Faux::installer(facteurs: [['id' => 'facteur-1', 'factor_type' => 'totp', 'status' => 'verified']]);

    $this->withSession(Faux::sessionOuverte('aal2'))->get('/essai-deux-facteurs')->assertOk()->assertSee('administration');
});

it('déconnecte chez Auth et oublie la session, par un POST seulement', function () {
    Faux::installer();

    $this->withSession(Faux::sessionOuverte())->get('/deconnexion')->assertMethodNotAllowed();
    $this->post('/deconnexion')
        ->assertRedirectToRoute('connexion')
        ->assertSessionHas('statut', 'Vous êtes déconnecté.')
        ->assertSessionMissing('personne');
    Http::assertSent(fn (Request $r) => $r->url() === Faux::AUTH.'/auth/v1/logout?scope=local');
    $this->get('/compte')->assertRedirectToRoute('connexion');
});

it('protège la connexion par CSRF et la limite à cinq essais par minute', function () {
    Faux::installer();
    $route = Route::getRoutes()->getByName('connexion.store');

    expect($route?->gatherMiddleware())->toContain('web');
    foreach (range(1, 5) as $essai) {
        $this->post('/connexion', ['courriel' => 'rose@recette.invalid', 'mot_de_passe' => 'mauvais'])->assertRedirect();
    }
    $this->post('/connexion', ['courriel' => 'rose@recette.invalid', 'mot_de_passe' => 'mauvais'])->assertTooManyRequests();
});

it('garde les pages publiques sans session ni cookie', function () {
    $this->get('/mentions-legales/')->assertOk()->assertCookieMissing(config()->string('session.cookie'));
});
