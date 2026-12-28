<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as Identite;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

function simulerGoogle(string $sujet, string $email, bool $verifie = true): void
{
    Http::preventStrayRequests();
    config(['services.google.enabled' => true]);
    Socialite::fake('google', (new Identite)->setRaw(['sub' => $sujet, 'email_verified' => $verifie])->map(['id' => $sujet, 'email' => $email]));
}

test('la connexion Google est fermée par défaut', function () {
    config(['services.google.enabled' => false]);
    $this->get(route('google.depart'))->assertNotFound();
    $this->get(route('google.retour'))->assertNotFound();
    $this->get(route('login'))->assertDontSee('Continuer avec Google');
});

test('la même personne retrouve son UUID avec Google seul après déconnexion de la source', function () {
    $source = Source::preparer();
    $adresse = 'portable@example.test';
    $id = Source::compte($source, ['encrypted_password' => null, 'email' => $adresse]);
    Source::relais($source, $id);
    $source->table('auth.identities')->insert([
        'provider_id' => 'identite-stable',
        'user_id' => $id,
        'provider' => 'google',
        'identity_data' => json_encode(['sub' => 'identite-stable', 'email' => $adresse, 'email_verified' => true]),
    ]);
    $this->artisan('reprise:supabase', ['--ecrire' => true])->assertSuccessful();
    DB::purge('source');
    config(['database.connections.source' => null]);
    simulerGoogle('identite-stable', $adresse);

    $this->post(route('login.store'), ['email' => $adresse, 'password' => 'password'])->assertSessionHasErrors('email');
    $this->get(route('google.depart'))->assertRedirect();
    $this->get(route('google.retour'))->assertRedirect(route('mon-compte'));
    $this->assertAuthenticatedAs(User::findOrFail($id));
    $this->get(route('relais'))->assertOk();
    $this->get(route('mon-compte'))->assertHeader('Cache-Control', 'no-store, private')->assertDontSee('identite-stable');
    $this->post(route('logout'));
    $this->get(route('mon-compte'))->assertRedirect(route('login'));
    $this->assertDatabaseCount('users', 1);
});

test('Google ne réunit jamais des comptes sur une adresse ou une preuve incomplète', function (string $sujet, string $adresse, bool $verifie) {
    User::factory()->create(['email' => 'lien@example.test', 'google_subject' => 'connu']);
    simulerGoogle($sujet, $adresse, $verifie);
    $this->get(route('google.retour'))->assertRedirect(route('login'))
        ->assertSessionHasErrors(['google' => 'Connexion Google impossible. Utilisez votre adresse e-mail et votre mot de passe, ou un autre compte Google.']);
    $this->assertGuest();
    $this->assertDatabaseCount('users', 1);
})->with([
    ['autre', 'lien@example.test', true],
    ['connu', 'erreur@example.test', true],
    ['connu', 'lien@example.test', false],
]);

test('Google demande aussi la double vérification', function () {
    $user = User::factory()->withTwoFactor()->create(['google_subject' => 'connu']);
    simulerGoogle('connu', $user->email);
    $this->get(route('google.retour'))->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
    $this->post(route('two-factor.login.store'), ['code' => codeActuel($user)])->assertRedirect(route('mon-compte'));
    $this->assertAuthenticatedAs($user);
});

test('Google n’ouvre pas un compte fermé : il mène à la page qui permet de le rouvrir', function () {
    $compte = User::factory()->create(['google_subject' => 'connu', 'closed_at' => now()]);
    simulerGoogle('connu', $compte->email);
    $this->get(route('google.retour'))->assertRedirect(route('mon-compte'));
    $this->get(route('mon-compte'))->assertRedirect(route('compte.ferme'));
    $this->get(route('mon-compte.profil'))->assertRedirect(route('compte.ferme'));
});

test('seul un oui franc ouvre la connexion Google', function (string $valeur, bool $ouverte) {
    $avant = $_SERVER['GOOGLE_LOGIN_ENABLED'] ?? null;
    $_SERVER['GOOGLE_LOGIN_ENABLED'] = $valeur;

    try {
        expect((require config_path('services.php'))['google']['enabled'])->toBe($ouverte);
    } finally {
        if ($avant === null) {
            unset($_SERVER['GOOGLE_LOGIN_ENABLED']);
        } else {
            $_SERVER['GOOGLE_LOGIN_ENABLED'] = $avant;
        }
    }
})->with([
    ['true', true], ['1', true], ['on', true],
    ['false', false], ['0', false], ['off', false], ['no', false], ['non', false], ['', false],
]);

test('un compte sans mot de passe apprend comment en choisir un, sans qu’un courrier lui soit promis', function () {
    Notification::fake();
    $user = User::factory()->create(['password' => null, 'google_subject' => 'connu']);

    $this->actingAs($user)->get(route('mon-compte.profil'))->assertOk()
        ->assertSee('déconnectez-vous')->assertSee('Mot de passe oublié')->assertDontSee('lien de récupération envoyé');
    Notification::assertNothingSent();
});
