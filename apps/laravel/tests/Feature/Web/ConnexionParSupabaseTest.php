<?php

declare(strict_types=1);

use App\Http\Middleware\AuthentifierLaPersonne;
use App\Http\Middleware\ExigerDeuxFacteurs;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\PileJetable;

/*
 * Lot 10 contre le vrai Supabase Auth de la pile éphémère locale : connexion, renouvellement, déconnexion ailleurs,
 * compte supprimé, profil absent, second facteur. Les comptes qui y sont abîmés sont jetables, créés pour l'essai.
 * À la racine : `node outils/recette/donnees-laravel.mjs --garder`, puis dans apps/laravel :
 * `NTANOVA_RECETTE_JETON=<jeton affiché> php artisan test --filter=ConnexionParSupabase`. Sans ce jeton, sautés.
 */

beforeEach(function () {
    if (! PileJetable::disponible()) {
        $this->markTestSkipped('Pile éphémère absente : node outils/recette/donnees-laravel.mjs --garder');
    }
    PileJetable::brancher();
    $this->comptes = [];
});

afterEach(function () {
    foreach ($this->comptes ?? [] as $id) {
        PileJetable::supprimerCompte($id);
    }
});

/** @return array{id: string, courriel: string, motDePasse: string} */
function compteDEssai(object $test): array
{
    $compte = PileJetable::compteJetable();
    $test->comptes[] = $compte['id'];

    return $compte;
}

it('connecte Rose avec son mot de passe et la reconnaît, sans jeton dans la page', function () {
    $this->post('/connexion', ['courriel' => 'rose@recette.invalid', 'mot_de_passe' => PileJetable::motDePasseDe('rose')])
        ->assertRedirectToRoute('compte');
    $acces = (string) session('personne.acces');

    $page = $this->get('/compte')->assertOk()->assertSee('rose@recette.invalid')->assertSee('Mot de passe');
    expect(substr_count($acces, '.'))->toBe(2)
        ->and($page->getContent())->not->toContain($acces)->not->toContain((string) session('personne.renouvellement'));
});

it('refuse un mauvais mot de passe', function () {
    $this->from(route('connexion'))
        ->post('/connexion', ['courriel' => 'rose@recette.invalid', 'mot_de_passe' => 'pas-le-bon'])
        ->assertSessionHasErrors('courriel')
        ->assertSessionMissing('personne');
});

it('renouvelle un jeton arrivé à expiration, avec un nouveau jeton de renouvellement', function () {
    $compte = compteDEssai($this);
    $this->post('/connexion', ['courriel' => $compte['courriel'], 'mot_de_passe' => $compte['motDePasse']]);
    $avant = session('personne');
    session(['personne.expire_a' => time() - 1]);

    $this->get('/compte')->assertOk();
    expect(session('personne.renouvellement'))->not->toBe($avant['renouvellement'])
        ->and(session('personne.acces'))->not->toBe($avant['acces'])
        ->and(session('personne.expire_a'))->toBeGreaterThan(time() + 3000);
});

it('voit à la requête suivante une déconnexion faite ailleurs', function () {
    $compte = compteDEssai($this);
    $this->post('/connexion', ['courriel' => $compte['courriel'], 'mot_de_passe' => $compte['motDePasse']]);
    $this->get('/compte')->assertOk();

    $ailleurs = (string) PileJetable::connexion($compte['courriel'], $compte['motDePasse'])['access_token'];
    $etat = PileJetable::etat();
    Http::withToken($ailleurs)->withHeaders(['apikey' => $etat['PUBLISHABLE_KEY']])
        ->post("{$etat['API_URL']}/auth/v1/logout?scope=global")->throw();

    $this->get('/compte')->assertRedirectToRoute('connexion')->assertSessionMissing('personne');
});

it('ferme la session d’un compte supprimé', function () {
    $compte = PileJetable::compteJetable();
    $this->post('/connexion', ['courriel' => $compte['courriel'], 'mot_de_passe' => $compte['motDePasse']]);
    $this->get('/compte')->assertOk();

    PileJetable::supprimerCompte($compte['id']);

    $this->get('/compte')->assertRedirectToRoute('connexion')->assertSessionMissing('personne');
});

it('refuse un compte dont le profil manque', function () {
    $compte = compteDEssai($this);
    $this->post('/connexion', ['courriel' => $compte['courriel'], 'mot_de_passe' => $compte['motDePasse']]);
    $this->get('/compte')->assertOk();

    PileJetable::sql("delete from public.relais where id = '{$compte['id']}'; delete from public.profiles where id = '{$compte['id']}'");

    $this->get('/compte')
        ->assertRedirectToRoute('connexion')
        ->assertSessionHas('statut', 'Ce compte n’a pas de profil NTanova.');
});

it('déconnecte chez Auth : l’ancien jeton de renouvellement ne sert plus', function () {
    $compte = compteDEssai($this);
    $this->post('/connexion', ['courriel' => $compte['courriel'], 'mot_de_passe' => $compte['motDePasse']]);
    $renouvellement = (string) session('personne.renouvellement');

    $this->post('/deconnexion')->assertRedirectToRoute('connexion');

    $etat = PileJetable::etat();
    $reponse = Http::withHeaders(['apikey' => $etat['PUBLISHABLE_KEY']])
        ->post("{$etat['API_URL']}/auth/v1/token?grant_type=refresh_token", ['refresh_token' => $renouvellement]);
    expect($reponse->status())->toBe(400);
});

it('porte la session au second facteur par le code, puis ouvre une page qui l’exige', function () {
    Route::middleware(['web', AuthentifierLaPersonne::class, ExigerDeuxFacteurs::class])
        ->get('/essai-deux-facteurs', fn () => 'administration');
    $compte = compteDEssai($this);
    $secret = PileJetable::activerUnSecondFacteur((string) PileJetable::connexion($compte['courriel'], $compte['motDePasse'])['access_token']);

    $this->post('/connexion', ['courriel' => $compte['courriel'], 'mot_de_passe' => $compte['motDePasse']]);
    $this->get('/essai-deux-facteurs')->assertRedirectToRoute('connexion.code');
    $this->post('/connexion/code', ['code' => PileJetable::codeTotp($secret, 2)])->assertSessionHasErrors('code');

    // Le même code que celui de l'activation pourrait être refusé comme déjà servi : on prend celui de la période suivante.
    sleep(30 - time() % 30 + 1);
    $this->post('/connexion/code', ['code' => PileJetable::codeTotp($secret)])->assertRedirectContains('/essai-deux-facteurs');
    $this->get('/essai-deux-facteurs')->assertOk()->assertSee('administration');
    $this->get('/compte')->assertSee('Mot de passe et code à usage unique');
});
