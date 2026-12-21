<?php

use App\Actions\Identite\ConnexionNavigateur;
use App\Actions\Identite\EchangeDeCode;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    config([
        'app.url' => 'https://ntanova.test',
        'espaces.hotes' => ['site' => 'ntanova.test', 'ecole' => 'ecole.ntanova.test', 'relais' => 'relais.ntanova.test'],
    ]);
});

test('la connexion centrale est bornée, propre au navigateur et liée aux preuves du compte', function () {
    $compte = User::factory()->create();
    $service = app(ConnexionNavigateur::class);
    $premiere = $service->ouvrir($compte);
    $seconde = $service->ouvrir($compte);
    expect($premiere)->not->toBe($seconde)
        ->and($service->valide($compte, $premiere))->toBeTrue();
    $service->fermer($premiere);
    expect($service->valide($compte, $premiere))->toBeFalse()
        ->and($service->valide($compte, $seconde))->toBeTrue()
        ->and($service->valide(User::factory()->create(), $seconde))->toBeFalse();
    $compte->forceFill(['password' => 'autre-secret-de-test'])->save();
    expect($service->valide($compte, $seconde))->toBeFalse();
    $nouvelle = $service->ouvrir($compte);
    $this->travel(config('session.lifetime') + 1)->minutes();
    expect($service->valide($compte, $nouvelle))->toBeFalse();
});

test('seule une collecte ouverte reçoit un avis temporaire lié à sa propre connexion', function () {
    $compte = User::factory()->create();
    $service = app(ConnexionNavigateur::class);
    $connexion = $service->ouvrir($compte);
    $voisine = $service->ouvrir($compte);
    $requete = Request::create('https://relais.ntanova.test/');
    $requete->setLaravelSession(app('session.store'));
    $service->lier($requete, $connexion);
    $service->fermer($connexion);
    $avis = $service->avisDeFermeture($connexion);
    expect($avis)->toBeString()->not->toBe($connexion)
        ->and($service->referenceFermee($avis))->toBe(ConnexionNavigateur::referenceCollecte($connexion))
        ->and($service->avisDeFermeture($voisine))->toBeNull()
        ->and($service->valide($compte, $voisine))->toBeTrue();
    $this->travel(3)->minutes();
    expect($service->referenceFermee($avis))->toBeNull();
});

test('les routes génériques de jetons, de consentement et de clients OAuth sont absentes', function () {
    foreach (['/oauth/authorize', '/oauth/token', '/oauth/clients', '/oauth/personal-access-tokens'] as $path) {
        $this->get('https://ntanova.test'.$path)->assertNotFound();
        $this->post('https://ntanova.test'.$path)->assertNotFound();
    }
});

test('le login crée une seule connexion serveur (30 jours avec Rester connecté) et la déconnexion la révoque', function () {
    $compte = User::factory()->create();
    $this->post('https://ntanova.test/login', [
        'email' => $compte->email, 'password' => 'password', 'remember' => '1',
    ])->assertRedirect()->assertSessionHas('connexion.id');
    $connexion = DB::table('browser_connections')->sole();
    expect($connexion->user_id)->toBe($compte->id)
        ->and(now()->diffInDays($connexion->expires_at))->toBeGreaterThanOrEqual(29);
    $this->post('https://ntanova.test/logout')->assertRedirect();
    expect(DB::table('browser_connections')->sole()->revoked_at)->not->toBeNull()
        ->and($compte->fresh()->remember_token)->not->toBeNull();
});

test('les demandes de connexion expirées ne s’accumulent pas', function () {
    // Les tests démarrent sans noms d'hôtes : déclarer les seules adresses que le départ nomme.
    Route::get('/essai/autoriser', fn () => null)->name('connexion.autoriser');
    Route::get('/essai/retour-ecole', fn () => null)->name('ecole.retour');
    Route::get('/essai/retour-relais', fn () => null)->name('relais.retour');
    Route::getRoutes()->refreshNameLookups();
    $this->artisan('espaces:clients')->assertSuccessful();
    DB::table('browser_authorizations')->insert([
        'state_hash' => str_repeat('a', 64), 'client_id' => DB::table('oauth_clients')->value('id'), 'challenge' => 'ancien', 'expires_at' => now()->subSecond(),
    ]);
    $requete = Request::create('https://ecole.ntanova.test/');
    $requete->setLaravelSession(app('session.store'));
    app(EchangeDeCode::class)->commencer($requete, 'ecole');
    expect(DB::table('browser_authorizations')->count())->toBe(1)
        ->and(DB::table('browser_authorizations')->where('challenge', 'ancien')->exists())->toBeFalse();
});
