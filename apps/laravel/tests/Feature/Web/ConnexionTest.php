<?php

declare(strict_types=1);

use App\Http\Middleware\AuthentifierLaPersonne;
use App\Http\Middleware\ExigerDeuxFacteurs;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/*
 * Lot 10 : la connexion par Supabase Auth, côté serveur, contre un faux service d'identité. Les mêmes parcours contre
 * la vraie pile locale : ConnexionParSupabaseTest.
 */

const AUTH = 'http://127.0.0.1:56421';
const COMPTE_ROSE = 'c7000000-0000-4000-8000-0000000000a3';

/** Un jeton au format JWT (signature factice : seul Auth la vérifie, ici simulé). */
function jetonFactice(string $aal = 'aal1', string $marque = 'a'): string
{
    $partie = fn (array $donnees) => rtrim(strtr(base64_encode((string) json_encode($donnees)), '+/', '-_'), '=');

    return $partie(['alg' => 'ES256']).'.'.$partie(['sub' => COMPTE_ROSE, 'aal' => $aal, 'marque' => $marque]).'.signature-'.$marque;
}

/** @return array<string, mixed> */
function reponseDeSession(string $aal = 'aal1', string $marque = 'a', int $dans = 3600): array
{
    return [
        'access_token' => jetonFactice($aal, $marque),
        'refresh_token' => "renouvellement-{$marque}",
        'expires_at' => time() + $dans,
    ];
}

/** @param  list<array<string, string>>  $facteurs */
function fauxServiceDIdentite(int $statutUtilisateur = 200, array $profils = [['id' => COMPTE_ROSE, 'display_name' => 'Rose [Exemple]']], array $facteurs = []): void
{
    Http::fake([
        AUTH.'/auth/v1/token?grant_type=password' => fn (Request $r) => $r['password'] === 'bon-mot-de-passe'
            ? Http::response(reponseDeSession())
            : Http::response(['error_code' => 'invalid_credentials'], 400),
        AUTH.'/auth/v1/token?grant_type=refresh_token' => fn (Request $r) => $r['refresh_token'] === 'renouvellement-a'
            ? Http::response(reponseDeSession(marque: 'b'))
            : Http::response(['error_code' => 'refresh_token_not_found'], 400),
        AUTH.'/auth/v1/user' => Http::response(
            $statutUtilisateur === 200 ? ['id' => COMPTE_ROSE, 'email' => 'rose@recette.invalid', 'factors' => $facteurs] : ['error_code' => 'session_not_found'],
            $statutUtilisateur,
        ),
        AUTH.'/auth/v1/factors/facteur-1/challenge' => Http::response(['id' => 'defi-1']),
        AUTH.'/auth/v1/factors/facteur-1/verify' => fn (Request $r) => $r['code'] === '123456'
            ? Http::response(reponseDeSession('aal2', 'c'))
            : Http::response(['error_code' => 'mfa_verification_failed'], 422),
        AUTH.'/auth/v1/logout?scope=local' => Http::response(null, 204),
        AUTH.'/rest/v1/profiles*' => Http::response($profils),
    ]);
}

/** @return array<string, mixed> */
function sessionOuverte(string $aal = 'aal1', string $marque = 'a', int $dans = 3600): array
{
    $s = reponseDeSession($aal, $marque, $dans);

    return ['personne' => ['acces' => $s['access_token'], 'renouvellement' => $s['refresh_token'], 'expire_a' => $s['expires_at']]];
}

beforeEach(function () {
    config(['ntanova.donnees.url' => AUTH, 'ntanova.donnees.cle_publique' => 'cle-publique-fictive']);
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
    fauxServiceDIdentite();

    $this->post('/connexion', ['courriel' => 'rose@recette.invalid', 'mot_de_passe' => 'bon-mot-de-passe'])
        ->assertRedirectToRoute('compte')
        ->assertSessionHas('personne.renouvellement', 'renouvellement-a');

    $page = $this->get('/compte')->assertOk()->assertSee('Rose [Exemple]')->assertSee('Mot de passe');
    expect($page->getContent())->not->toContain(jetonFactice())->not->toContain('renouvellement-a');
    Http::assertSent(fn (Request $r) => $r->url() === AUTH.'/auth/v1/user' && $r->hasHeader('Authorization', 'Bearer '.jetonFactice()));
});

it('refuse un mauvais mot de passe sans le renvoyer dans le formulaire', function () {
    fauxServiceDIdentite();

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
    fauxServiceDIdentite();

    $this->withSession(sessionOuverte(dans: 30))->get('/compte')
        ->assertOk()
        ->assertSessionHas('personne.renouvellement', 'renouvellement-b')
        ->assertSessionHas('personne.acces', jetonFactice(marque: 'b'));
});

it('ferme la session quand le renouvellement est refusé (session expirée ou révoquée)', function () {
    fauxServiceDIdentite();
    $expiree = sessionOuverte(dans: -10);
    $expiree['personne']['renouvellement'] = 'renouvellement-revoque';

    $this->withSession($expiree)->get('/compte')
        ->assertRedirectToRoute('connexion')
        ->assertSessionMissing('personne');
});

it('ferme la session qu’Auth ne reconnaît plus : déconnexion ailleurs ou compte supprimé', function () {
    fauxServiceDIdentite(statutUtilisateur: 403);

    $this->withSession(sessionOuverte())->get('/compte')
        ->assertRedirectToRoute('connexion')
        ->assertSessionHas('statut', 'La session est fermée : expirée, déconnectée ailleurs ou compte supprimé.')
        ->assertSessionMissing('personne');
});

it('refuse un compte sans profil NTanova', function () {
    fauxServiceDIdentite(profils: []);

    $this->withSession(sessionOuverte())->get('/compte')
        ->assertRedirectToRoute('connexion')
        ->assertSessionHas('statut', 'Ce compte n’a pas de profil NTanova.')
        ->assertSessionMissing('personne');
});

it('demande le code quand une page exige le second facteur, puis y mène', function () {
    Route::middleware(['web', AuthentifierLaPersonne::class, ExigerDeuxFacteurs::class])
        ->get('/essai-deux-facteurs', fn () => 'administration');
    fauxServiceDIdentite(facteurs: [['id' => 'facteur-1', 'factor_type' => 'totp', 'status' => 'verified']]);

    $this->withSession(sessionOuverte())->get('/essai-deux-facteurs')->assertRedirectToRoute('connexion.code');
    $this->get('/connexion/code')->assertOk()->assertSee('autocomplete="one-time-code"', false);
    $this->post('/connexion/code', ['code' => '000000'])->assertSessionHasErrors(['code' => 'Ce code n’est pas le bon, ou il a expiré.']);
    $this->post('/connexion/code', ['code' => '123456'])
        ->assertRedirectContains('/essai-deux-facteurs')
        ->assertSessionHas('personne.acces', jetonFactice('aal2', 'c'));
});

it('refuse une page à second facteur à un compte qui n’en a pas', function () {
    Route::middleware(['web', AuthentifierLaPersonne::class, ExigerDeuxFacteurs::class])
        ->get('/essai-deux-facteurs', fn () => 'administration');
    fauxServiceDIdentite();

    $this->withSession(sessionOuverte())->get('/essai-deux-facteurs')->assertForbidden();
});

it('laisse passer une session déjà au second facteur', function () {
    Route::middleware(['web', AuthentifierLaPersonne::class, ExigerDeuxFacteurs::class])
        ->get('/essai-deux-facteurs', fn () => 'administration');
    fauxServiceDIdentite(facteurs: [['id' => 'facteur-1', 'factor_type' => 'totp', 'status' => 'verified']]);

    $this->withSession(sessionOuverte('aal2'))->get('/essai-deux-facteurs')->assertOk()->assertSee('administration');
});

it('déconnecte chez Auth et oublie la session, par un POST seulement', function () {
    fauxServiceDIdentite();

    $this->withSession(sessionOuverte())->get('/deconnexion')->assertMethodNotAllowed();
    $this->post('/deconnexion')
        ->assertRedirectToRoute('connexion')
        ->assertSessionHas('statut', 'Vous êtes déconnecté.')
        ->assertSessionMissing('personne');
    Http::assertSent(fn (Request $r) => $r->url() === AUTH.'/auth/v1/logout?scope=local');
    $this->get('/compte')->assertRedirectToRoute('connexion');
});

it('protège la connexion par CSRF et la limite à cinq essais par minute', function () {
    fauxServiceDIdentite();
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
