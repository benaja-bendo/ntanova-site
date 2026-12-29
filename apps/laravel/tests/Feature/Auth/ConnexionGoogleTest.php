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
    config(['services.google.enabled' => true, 'services.google.client_id' => 'fictif', 'services.google.client_secret' => 'fictif']);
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

function activerEssaiGoogle(): void
{
    config([
        'espaces.demonstration' => true, 'annuaire.indexable' => false, 'mail.default' => 'array',
        'services.google.test_email' => 'pilote@exemple.test',
    ]);
}

test('la démo Google est fermée si ses protections ou ses clés manquent', function (string $cle, mixed $valeur) {
    activerEssaiGoogle();
    simulerGoogle('essai', 'pilote@exemple.test');
    config([$cle => $valeur]);
    $this->get(route('login'))->assertDontSee('Continuer avec Google')->assertSee('Mot de passe');
    $this->get(route('google.depart'))->assertNotFound();
    $this->get(route('google.retour'))->assertNotFound();
    $this->assertGuest();
})->with([
    ['services.google.client_secret', ''], ['services.google.client_id', null],
    ['services.google.test_email', ''], ['services.google.test_email', '*'],
    ['annuaire.indexable', true], ['mail.default', 'smtp'],
]);

test('l’essai autorisé reprend sa destination avec le même profil fictif sans rôle ni adresse Google', function () {
    Notification::fake();
    activerEssaiGoogle();
    $adresse = 'pilote@exemple.test';
    $ancien = User::factory()->create(['email' => $adresse]);
    simulerGoogle('google-prive', $adresse);
    $this->get(route('mon-compte.espaces'))->assertRedirect(route('login'));
    $this->get(route('login'))->assertSee('Continuer avec Google')->assertSee('Sur invitation')->assertDontSee($adresse);
    $this->get(route('google.retour'))->assertRedirect(route('mon-compte.espaces'));
    $pilote = User::whereNot('id', $ancien->id)->sole();
    $this->assertAuthenticatedAs($pilote);
    expect($pilote->email)->not->toBe($adresse)->toEndWith('@exemple.test')
        ->and($pilote->google_subject)->toStartWith('essai:')->not->toContain('google-prive')
        ->and($pilote->password)->toBeNull()->and($pilote->roles)->toHaveCount(0)
        ->and($ancien->refresh()->google_subject)->toBeNull();
    $this->get(route('mon-compte.profil'))->assertOk()->assertDontSee($adresse)->assertDontSeeText('Mot de passe oublié');
    $this->post(route('logout'));
    simulerGoogle('google-prive', 'Pilote@exemple.test');
    $this->get(route('google.retour'))->assertRedirect(route('mon-compte'));
    $this->assertAuthenticatedAs($pilote);
    $this->assertDatabaseCount('users', 2);
    Notification::assertNothingSent();
});

test('la démo refuse toute autre identité, même déjà liée, et tout e-mail non confirmé', function (string $adresse, bool $verifie) {
    activerEssaiGoogle();
    User::factory()->create(['email' => $adresse, 'google_subject' => 'sujet']);
    simulerGoogle('sujet', $adresse, $verifie);
    $this->get(route('google.retour'))->assertSessionHasErrors('google');
    $this->assertGuest();
    $this->assertDatabaseCount('users', 1);
})->with([['intrus@exemple.test', true], ['pilote@exemple.test', false]]);

test('un profil de démonstration modifié ne peut plus servir à l’essai', function () {
    activerEssaiGoogle();
    simulerGoogle('visiteur', 'pilote@exemple.test');
    $this->get(route('google.retour'))->assertRedirect(route('mon-compte'));
    $this->post(route('logout'));
    User::sole()->update(['password' => 'un-mot-de-passe-de-test']);
    $this->get(route('google.retour'))->assertSessionHasErrors('google');
    $this->assertGuest();
});

test('une nouvelle inscription Google nécessite un choix explicite et une adresse gérée par Google', function (bool $ouvert, string $adresse, bool $accepte) {
    config(['services.google.registration' => $ouvert]);
    simulerGoogle('nouveau-visiteur', $adresse);
    if ($accepte) {
        $this->get(route('register'))->assertSee('Continuer avec Google');
        $this->get(route('google.retour'))->assertRedirect(route('mon-compte'));
        $compte = User::sole();
        $this->assertAuthenticatedAs($compte);
        expect($compte->hasVerifiedEmail())->toBeTrue()
            ->and($compte->roles)->toHaveCount(0)->and($compte->password)->toBeNull();

        $this->post(route('logout'));
        $this->assertGuest();
        $this->get(route('google.retour'))->assertRedirect(route('mon-compte'));
        $this->assertAuthenticatedAs($compte);
        $this->assertDatabaseCount('users', 1);
    } else {
        $this->get(route('google.retour'))->assertSessionHasErrors('google');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }
})->with([[true, 'exemple-fictif@gmail.com', true], [false, 'exemple-fictif@gmail.com', false], [true, 'autre@exemple.test', false]]);

test('les comptes d’essai sont signalés uniquement sur le site configuré pour les tests', function () {
    foreach (['login', 'register'] as $page) {
        config(['espaces.comptes_essai' => false]);
        $this->get(route($page))->assertOk()->assertDontSeeText('Site d’essai');
        config(['espaces.comptes_essai' => true]);
        $this->get(route($page))->assertOk()->assertSeeText('Site d’essai')->assertSeeText('vous devrez vous reconnecter');
    }
});

test('l’inscription Google ne prend pas la place d’un compte classique', function () {
    config(['services.google.registration' => true]);
    $classique = User::factory()->create(['email' => 'exemple-fictif@gmail.com']);
    simulerGoogle('nouveau-visiteur', $classique->email);
    $this->get(route('google.retour'))->assertSessionHasErrors('google');
    $this->assertGuest();
    expect($classique->refresh()->google_subject)->toBeNull();
    $this->assertDatabaseCount('users', 1);
});

test('sans livraison de courrier, le serveur ouvert garde Google et refuse les comptes à confirmer', function () {
    config(['app.env' => 'production', 'mail.default' => 'array', 'espaces.demonstration' => false, 'services.google.registration' => true]);
    simulerGoogle('nouveau-visiteur', 'exemple-fictif@gmail.com');
    $this->get(route('register'))->assertOk()->assertSeeText('Continuer avec Google')
        ->assertSeeText('inscription par e-mail est indisponible')
        ->assertDontSee('name="password"', false)->assertDontSeeText('ou par e-mail');
    $this->post(route('register.store'), [
        'name' => 'Essai', 'email' => 'essai@example.test',
        'password' => 'Un mot de passe de test 42!', 'password_confirmation' => 'Un mot de passe de test 42!',
    ])->assertSessionHasErrors('email');
    $this->assertDatabaseCount('users', 0);
    $this->get(route('login'))->assertSee('name="password"', false);
    $this->get(route('google.retour'))->assertRedirect(route('mon-compte'));
    $this->assertAuthenticatedAs(User::sole());
    $this->get(route('mon-compte.profil'))->assertDontSeeText('Mot de passe oublié')->assertSeeText('Vous entrez avec Google');
    config(['mail.default' => 'smtp']);
    $this->post(route('logout'));
    $this->get(route('register'))->assertSee('name="password"', false)->assertSeeText('ou par e-mail');
});

test('un compte existant peut garder son mot de passe sans demander un changement d’adresse impossible', function () {
    config(['app.env' => 'production', 'mail.default' => 'array', 'espaces.demonstration' => false]);
    $compte = User::factory()->create();
    $this->actingAs($compte)->get(route('mon-compte.profil'))->assertDontSee('name="email"', false)->assertSeeText('Changer mon mot de passe');
    $this->put(route('user-profile-information.update'), ['email' => 'suite@example.test', 'current_password' => 'password'])
        ->assertSessionHasErrorsIn('updateProfileInformation', 'email');
});
