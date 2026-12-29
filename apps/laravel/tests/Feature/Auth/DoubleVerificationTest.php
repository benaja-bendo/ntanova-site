<?php

use App\Models\User;
use Dom\HTMLDocument;
use PragmaRX\Google2FA\Google2FA;

test('l’activation passe par la confirmation du mot de passe puis par un code valide', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('two-factor.enable'))
        ->assertRedirect(route('password.confirm'));

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('two-factor.enable'))
        ->assertRedirect();

    $user->refresh();
    expect($user->two_factor_secret)->not->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull();

    $page = $this->actingAs($user)->get(route('mon-compte.profil'))->assertOk()->assertSeeText('Pas de caméra ?');
    $doc = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
    expect($doc->querySelector('#reglage-double[open] summary')->textContent)->toContain('À confirmer')
        ->and($doc->querySelector('#reglage-double[open] #code'))->not->toBeNull();

    $this->actingAs($user)->post(route('two-factor.confirm'), ['code' => '000000'])
        ->assertSessionHasErrors('code', errorBag: 'confirmTwoFactorAuthentication');

    $this->actingAs($user)->post(route('two-factor.confirm'), ['code' => codeActuel($user)]);

    expect($user->fresh()->two_factor_confirmed_at)->not->toBeNull();
});

test('la connexion demande ensuite le code et accepte un code valide', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $this->assertGuest();

    $this->post(route('two-factor.login.store'), ['code' => codeActuel($user)])
        ->assertRedirect(route('mon-compte'));
    $this->assertAuthenticatedAs($user);
});

test('un code invalide est refusé', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

    $this->post(route('two-factor.login.store'), ['code' => '000000'])
        ->assertSessionHasErrors('code');
    $this->assertGuest();
    // Une seule fois, près du champ.
    $page = $this->followingRedirects()->post(route('two-factor.login.store'), ['code' => '000000'])->assertOk()->getContent();
    expect(substr_count($page, 'Ce code n’est pas valable.'))->toBe(1);
});

test('un code de secours ouvre la session et ne sert qu’une fois', function () {
    $user = User::factory()->withTwoFactor()->create();
    $codeDeSecours = $user->recoveryCodes()[0];

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    $this->post(route('two-factor.login.store'), ['recovery_code' => $codeDeSecours])
        ->assertRedirect(route('mon-compte'));
    $this->assertAuthenticatedAs($user);

    expect($user->fresh()->recoveryCodes())->not->toContain($codeDeSecours);
});

test('un deuxième appareil confirmé remplace le téléphone perdu sans réutiliser un code', function () {
    $user = User::factory()->withTwoFactor()->create();
    $ancien = $user->two_factor_secret;
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('appareil.preparer'))->assertForbidden();
    $this->withSession(preuveDeSecondFacteur($user))->post(route('appareil.preparer'))->assertRedirect(route('mon-compte.profil'));
    $cle = decrypt(session('appareil.cle'));
    $code = app(Google2FA::class)->getCurrentOtp($cle);
    $this->get(route('mon-compte.profil'))->assertOk()->assertSee($cle)->assertHeader('Cache-Control', 'no-store, private');
    $this->post(route('appareil.confirmer'), ['code' => $code])->assertSessionHasNoErrors();
    $this->get(route('mon-compte.profil'))->assertDontSee($cle);
    $this->post(route('logout'));

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    $this->post(route('two-factor.login.store'), ['code' => $code, 'appareil' => 'secours'])->assertSessionHasErrors('code');
    $this->assertGuest();
    $suivant = app(Google2FA::class)->oathTotp($cle, app(Google2FA::class)->getTimestamp() + 1);
    $this->post(route('two-factor.login.store'), ['code' => $suivant, 'appareil' => 'secours'])->assertRedirect(route('mon-compte'));
    $this->assertAuthenticatedAs($user);
    $this->withSession(['auth.password_confirmed_at' => time()])->post(route('appareil.perte'))->assertRedirect(route('mon-compte.profil'));
    expect(decrypt($user->refresh()->two_factor_secret))->toBe($cle);
    expect($user->backup_two_factor_secret)->toBeNull();
    expect($user->two_factor_secret)->not->toBe($ancien);
});

test('un défi abandonné expire et un changement de mot de passe invalide le défi en cours', function (bool $attendre) {
    $this->freezeTime();
    $user = User::factory()->withTwoFactor()->create();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    if ($attendre) {
        $this->travel(6)->minutes();
    } else {
        $user->forceFill(['password' => 'mot-de-passe-different'])->save();
    }
    $this->post(route('two-factor.login.store'), ['code' => codeActuel($user)])->assertRedirect(route('login'));
    $this->assertGuest();
})->with([true, false]);

test('un appareil déjà confirmé ne peut pas être remplacé par une nouvelle activation forcée', function () {
    $user = User::factory()->withTwoFactor()->create();
    $cle = $user->two_factor_secret;
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('two-factor.enable'), ['force' => true])->assertForbidden();
    expect($user->refresh()->two_factor_secret)->toBe($cle);
});

test('les routes de connexion et de secours restent uniques et indépendantes des invitations', function () {
    $itineraires = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route) => $route->named('*google.*', '*appareil.*'));
    expect($itineraires)->toHaveCount(5)
        ->and($itineraires->contains(fn ($route) => str_contains($route->uri(), 'invitations')))->toBeFalse();
});
