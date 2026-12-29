<?php

use App\Enums\Role;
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

test('un administrateur sans double vérification entre avec son mot de passe', function () {
    $admin = administrateur(avecTotp: false);

    $this->post(route('login.store'), ['email' => $admin->email, 'password' => 'password'])->assertRedirect();
    $this->get('/admin')->assertOk()->assertSee('Administration');
});

test('une activation commencée mais non confirmée ne bloque pas l’entrée', function () {
    $admin = administrateur(avecTotp: false);
    $admin->forceFill(['two_factor_secret' => encrypt('SECRET')])->save();

    $this->post(route('login.store'), ['email' => $admin->email, 'password' => 'password'])->assertRedirect();
    $this->get('/admin')->assertOk();
});

test('sans double vérification aussi, l’administration se referme après 2 heures', function () {
    $this->freezeTime();
    config(['session.lifetime' => 43200]);
    $admin = administrateur(avecTotp: false);
    $this->post(route('login.store'), ['email' => $admin->email, 'password' => 'password']);

    $this->travel(119)->minutes();
    $this->get('/admin')->assertOk();
    $this->travel(1)->minute();
    $this->get('/admin')->assertRedirect(route('login'));
    $this->assertGuest();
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
    // La commande garde toujours une personne qui gère les accès.
    agentInterne('gestionnaire_acces');
    $admin = administrateur();
    $session = preuveDeSecondFacteur($admin);

    $this->actingAs(User::findOrFail($admin->getKey()))->withSession($session)->get('/admin')->assertOk();

    $this->artisan('role:retirer', ['email' => $admin->email, 'role' => 'administrateur'])->assertSuccessful();

    $this->actingAs(User::findOrFail($admin->getKey()))->withSession($session)->get('/admin')->assertForbidden();
});
