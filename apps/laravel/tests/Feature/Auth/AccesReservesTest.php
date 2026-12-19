<?php

use App\Enums\Role;
use App\Http\Middleware\ExigerAdministration;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

function administrateur(bool $avecTotp = true): User
{
    $user = $avecTotp ? User::factory()->withTwoFactor()->create() : User::factory()->create();
    $user->assignRole(Role::Administrateur);

    return $user;
}

/** @return array<string, array{compte: mixed, a: int}> */
function preuveDeSecondFacteur(User $user): array
{
    return [ExigerAdministration::CLE_SESSION => ['compte' => $user->getKey(), 'a' => time()]];
}

test('un invité est renvoyé à la connexion', function (string $page) {
    $this->get($page)->assertRedirect(route('login'));
})->with(['/admin', '/relais']);

test('un compte sans rôle est refusé', function (string $page) {
    $this->actingAs(User::factory()->create())->get($page)->assertForbidden();
})->with(['/admin', '/relais']);

test('un relais entre dans son espace mais pas dans l’administration', function () {
    $relais = User::factory()->withTwoFactor()->create();
    $relais->assignRole(Role::Relais);

    $this->actingAs($relais)->get('/relais')->assertOk()->assertSee('Espace relais');
    $this->actingAs($relais)->withSession(preuveDeSecondFacteur($relais))->get('/admin')->assertForbidden();
});

test('un administrateur n’entre pas dans l’espace relais sans ce rôle', function () {
    $this->actingAs(administrateur())->get('/relais')->assertForbidden();
});

test('un administrateur sans double vérification est renvoyé vers Mon compte', function () {
    $admin = administrateur(avecTotp: false);

    $this->actingAs($admin)->get('/admin')
        ->assertRedirect(route('mon-compte'))
        ->assertSessionHas('status');
    $this->assertAuthenticatedAs($admin);
});

test('un administrateur dont le TOTP est en attente de confirmation est aussi renvoyé vers Mon compte', function () {
    $admin = administrateur(avecTotp: false);
    $admin->forceFill(['two_factor_secret' => encrypt('SECRET')])->save();

    $this->actingAs($admin)->get('/admin')->assertRedirect(route('mon-compte'));
});

test('un administrateur sans preuve du second facteur dans la session est déconnecté puis renvoyé à la connexion', function () {
    $admin = administrateur();

    $this->actingAs($admin)->get('/admin')
        ->assertRedirect(route('login'))
        ->assertSessionHas('status');
    $this->assertGuest();
});

test('la preuve d’un autre compte ne vaut pas', function () {
    $admin = administrateur();
    $autre = User::factory()->withTwoFactor()->create();

    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($autre))->get('/admin')
        ->assertRedirect(route('login'));
});

test('un administrateur avec la preuve du second facteur entre', function () {
    $admin = administrateur();

    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))->get('/admin')
        ->assertOk()
        ->assertSee('Administration');
});

test('le défi TOTP à la connexion ouvre l’administration, une fois par session', function () {
    $admin = administrateur();

    $this->get('/admin')->assertRedirect(route('login'));
    $this->post(route('login.store'), ['email' => $admin->email, 'password' => 'password']);
    $this->get('/admin')->assertRedirect(route('login'));

    $this->post(route('login.store'), ['email' => $admin->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $this->post(route('two-factor.login.store'), ['code' => app(Google2FA::class)->getCurrentOtp(decrypt($admin->two_factor_secret))])
        ->assertRedirect('/admin');
    $this->get('/admin')->assertOk();
    $this->get('/admin')->assertOk();

    $this->post(route('logout'));
    $this->assertGuest();
    $this->get('/admin')->assertRedirect(route('login'));
});

test('un code de secours prouve aussi le second facteur', function () {
    $admin = administrateur();

    $this->post(route('login.store'), ['email' => $admin->email, 'password' => 'password']);
    $this->post(route('two-factor.login.store'), ['recovery_code' => $admin->recoveryCodes()[0]]);

    $this->get('/admin')->assertOk();
});

test('une session ouverte sans le défi, comme avec une passkey, ne suffit pas', function () {
    $admin = administrateur();

    $this->actingAs($admin)->withSession(['login.id' => $admin->getKey()])->get('/admin')
        ->assertRedirect(route('login'));
});

test('le retrait du rôle vaut dès la requête suivante, même si Spatie a mis le rôle en cache', function () {
    $admin = administrateur();
    $session = preuveDeSecondFacteur($admin);

    $this->actingAs(User::findOrFail($admin->getKey()))->withSession($session)->get('/admin')->assertOk();

    // Retrait direct en base, hors Spatie : aucune invalidation de cache n’est déclenchée.
    DB::table('model_has_roles')->where('model_id', $admin->getKey())->delete();

    $this->actingAs(User::findOrFail($admin->getKey()))->withSession($session)->get('/admin')->assertForbidden();
});

test('role:retirer retire l’accès à la requête suivante', function () {
    $admin = administrateur();
    $session = preuveDeSecondFacteur($admin);

    $this->actingAs(User::findOrFail($admin->getKey()))->withSession($session)->get('/admin')->assertOk();

    $this->artisan('role:retirer', ['email' => $admin->email, 'role' => 'administrateur'])->assertSuccessful();

    $this->actingAs(User::findOrFail($admin->getKey()))->withSession($session)->get('/admin')->assertForbidden();
});
