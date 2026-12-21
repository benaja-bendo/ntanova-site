<?php

use App\Actions\Identite\ConnexionNavigateur;
use App\Enums\Role;
use App\Http\Middleware\ExigerAdministration;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

test('la configuration fixe 30 jours pour Rester connecté et plafonne strictement l’administration à 2 heures', function () {
    expect(config('auth.guards.web.remember'))->toBe(43200)
        ->and(config('espaces.duree_session_longue'))->toBe(43200)
        ->and(ExigerAdministration::dureeMinutes())->toBe(120);

    config(['session.lifetime' => 43200, 'espaces.duree_admin' => 9999]);
    expect(ExigerAdministration::dureeMinutes())->toBe(120);
});

test('la page de connexion propose Rester connecté (30 jours) en mono-hôte et en multi-hôtes', function (bool $multiHotes) {
    if ($multiHotes) {
        config([
            'app.url' => 'https://ntanova.test',
            'espaces.hotes' => ['site' => 'ntanova.test', 'ecole' => 'ecole.ntanova.test', 'relais' => 'relais.ntanova.test'],
        ]);
    }

    $url = $multiHotes ? 'https://ntanova.test/login' : route('login');
    $this->get($url)->assertOk()
        ->assertSee('name="remember"', false)
        ->assertSee('Rester connecté')
        ->assertSee('30')
        ->assertSee('2');
})->with([false, true]);

test('visiteur, école et relais obtiennent un cookie Rester connecté de 30 jours révoqué à la déconnexion', function () {
    $this->freezeTime();
    $relais = User::factory()->create();
    $relais->assignRole(Role::Relais);

    $garde = Auth::guard('web');
    expect($garde)->toBeInstanceOf(SessionGuard::class);
    $nomCookie = $garde->getRecallerName();

    $reponse = $this->post(route('login.store'), [
        'email' => $relais->email,
        'password' => 'password',
        'remember' => '1',
    ])->assertRedirect(route('mon-compte'));

    $cookie = collect($reponse->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === $nomCookie);
    expect($cookie)->not->toBeNull()
        ->and($cookie->getExpiresTime())->toBeGreaterThanOrEqual(now()->addDays(29)->timestamp)
        ->and($cookie->getExpiresTime())->toBeLessThanOrEqual(now()->addDays(30)->addMinutes(2)->timestamp)
        ->and($relais->fresh()->remember_token)->not->toBeNull();

    $ancienJeton = $relais->fresh()->remember_token;

    $deconnexion = $this->withUnencryptedCookie($nomCookie, $cookie->getValue())
        ->post(route('logout'))
        ->assertRedirect();
    $cookieEfface = collect($deconnexion->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === $nomCookie);
    expect($cookieEfface)->not->toBeNull()
        ->and($cookieEfface->getExpiresTime())->toBeLessThan(now()->timestamp)
        ->and($relais->fresh()->remember_token)->not->toBe($ancienJeton);
});

test('un compte d’administration ne reçoit jamais de cookie 30 jours, même s’il coche Rester connecté', function (bool $avecTotp) {
    $admin = $avecTotp ? User::factory()->withTwoFactor()->create() : User::factory()->create();
    $admin->assignRole(Role::Administrateur);

    $garde = Auth::guard('web');
    expect($garde)->toBeInstanceOf(SessionGuard::class);
    $nomCookie = $garde->getRecallerName();

    $reponse = $this->post(route('login.store'), [
        'email' => $admin->email,
        'password' => 'password',
        'remember' => '1',
    ]);

    if ($avecTotp) {
        $reponse->assertRedirect(route('two-factor.login'));
        expect(session('login.remember'))->toBeFalse();
        $reponse = $this->post(route('two-factor.login.store'), ['code' => codeActuel($admin)])
            ->assertRedirect(route('mon-compte'));
    } else {
        $reponse->assertRedirect(route('mon-compte'));
    }

    $cookie = collect($reponse->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === $nomCookie);
    expect($cookie)->toBeNull()
        ->and($admin->fresh()->remember_token)->toBeNull();
})->with([true, false]);

test('l’administration expire strictement après 2 heures même si session.lifetime vaut 30 jours', function () {
    $this->freezeTime();
    config(['session.lifetime' => 43200]);

    $admin = agentInterne();
    $session = preuveDeSecondFacteur($admin);

    $this->actingAs($admin)->withSession($session)->get(route('admin'))->assertOk();

    $this->travel(119)->minutes();
    $this->actingAs($admin)->withSession($session)->get(route('admin'))->assertOk();

    $this->travel(1)->minute();
    $this->actingAs($admin)->withSession($session)->get(route('admin'))->assertRedirect(route('login'));
    $this->assertGuest();
});

test('un cookie Rester connecté obtenu avant une promotion admin ne permet jamais d’entrer dans /admin', function () {
    $compte = User::factory()->withTwoFactor()->create();
    $garde = Auth::guard('web');
    expect($garde)->toBeInstanceOf(SessionGuard::class);
    $nomCookie = $garde->getRecallerName();

    $this->post(route('login.store'), [
        'email' => $compte->email,
        'password' => 'password',
        'remember' => '1',
    ])->assertRedirect(route('two-factor.login'));

    $reponse = $this->post(route('two-factor.login.store'), [
        'code' => codeActuel($compte),
    ])->assertRedirect(route('mon-compte'));

    $cookie = collect($reponse->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === $nomCookie);
    expect($cookie)->not->toBeNull();

    // Promotion ultérieure au rôle administrateur puis perte de session PHP (rappel via cookie).
    $compte->assignRole(Role::Administrateur);
    $this->flushSession();
    Auth::forgetGuards();

    $this->withUnencryptedCookie($nomCookie, $cookie->getValue())
        ->get(route('admin'))
        ->assertRedirect(route('login'));
    $this->assertGuest();
    expect($compte->fresh()->remember_token)->toBeNull();
});

test('en multi-hôtes, un relais avec Rester connecté dispose de 30 jours et survit au rappel par cookie', function () {
    $this->freezeTime();
    config([
        'app.url' => 'https://ntanova.test',
        'espaces.hotes' => ['site' => 'ntanova.test', 'ecole' => 'ecole.ntanova.test', 'relais' => 'relais.ntanova.test'],
        'session.lifetime' => 120,
    ]);

    $relais = User::factory()->create();
    $relais->assignRole(Role::Relais);

    $garde = Auth::guard('web');
    expect($garde)->toBeInstanceOf(SessionGuard::class);
    $nomCookie = $garde->getRecallerName();

    $reponse = $this->post('https://ntanova.test/login', [
        'email' => $relais->email,
        'password' => 'password',
        'remember' => '1',
    ])->assertRedirect()->assertSessionHas('connexion.id');

    $connexion = DB::table('browser_connections')->sole();
    expect(Carbon::parse($connexion->expires_at)->greaterThan(now()->addDays(29)))->toBeTrue();

    // Lier la session sur relais.ntanova.test conserve le témoin collecte-ouverte pendant 30 jours.
    $service = app(ConnexionNavigateur::class);
    $requeteRelais = Request::create('https://relais.ntanova.test/');
    $requeteRelais->setLaravelSession(app('session.store'));
    $service->lier($requeteRelais, $connexion->id);

    $this->travel(5)->days();
    expect($service->valide($relais, $connexion->id))->toBeTrue();

    // Simule un retour 5 jours plus tard avec session PHP expirée mais cookie remember valide.
    $cookie = collect($reponse->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === $nomCookie);
    expect($cookie)->not->toBeNull();

    $this->flushSession();
    Auth::forgetGuards();

    $this->withUnencryptedCookie($nomCookie, $cookie->getValue())
        ->get('https://ntanova.test/mon-compte')
        ->assertOk()
        ->assertSessionHas('connexion.id');

    // L'avis de fermeture de la collecte initiale reste disponible après 5 jours.
    expect($service->avisDeFermeture($connexion->id))->not->toBeNull();
});

test('en multi-hôtes, une connexion d’administration reste plafonnée à 2 heures même avec Rester connecté', function () {
    $this->freezeTime();
    config([
        'app.url' => 'https://ntanova.test',
        'espaces.hotes' => ['site' => 'ntanova.test', 'ecole' => 'ecole.ntanova.test', 'relais' => 'relais.ntanova.test'],
        'session.lifetime' => 120,
    ]);

    $admin = agentInterne();

    $this->post('https://ntanova.test/login', [
        'email' => $admin->email,
        'password' => 'password',
        'remember' => '1',
    ])->assertRedirect(route('two-factor.login'));

    $this->post('https://ntanova.test/two-factor-challenge', [
        'code' => codeActuel($admin),
    ])->assertRedirect()->assertSessionHas('connexion.id');

    $connexion = DB::table('browser_connections')->sole();
    expect(Carbon::parse($connexion->expires_at)->lessThanOrEqualTo(now()->addMinutes(120)->addSecond()))->toBeTrue()
        ->and($admin->fresh()->remember_token)->toBeNull();
});
