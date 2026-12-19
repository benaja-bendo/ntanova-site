<?php

use App\Actions\Identite\ConnexionNavigateur;
use App\Models\User;
use Illuminate\Support\Facades\DB;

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

test('les routes génériques de jetons, de consentement et de clients OAuth sont absentes', function () {
    foreach (['/oauth/authorize', '/oauth/token', '/oauth/clients', '/oauth/personal-access-tokens'] as $path) {
        $this->get('https://ntanova.test'.$path)->assertNotFound();
        $this->post('https://ntanova.test'.$path)->assertNotFound();
    }
});

test('le login crée une seule connexion serveur sans cookie persistant et la déconnexion la révoque', function () {
    $compte = User::factory()->create();
    $this->post('https://ntanova.test/login', [
        'email' => $compte->email, 'password' => 'password', 'remember' => '1',
    ])->assertRedirect()->assertSessionHas('connexion.id');
    $connexion = DB::table('browser_connections')->sole();
    expect($connexion->user_id)->toBe($compte->id);
    $this->post('https://ntanova.test/logout')->assertRedirect();
    expect(DB::table('browser_connections')->sole()->revoked_at)->not->toBeNull();
});
