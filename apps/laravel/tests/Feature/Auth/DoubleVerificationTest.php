<?php

use App\Models\User;
use PragmaRX\Google2FA\Google2FA;

function codeActuel(User $user): string
{
    return app(Google2FA::class)->getCurrentOtp(decrypt($user->two_factor_secret));
}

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

    $this->actingAs($user)->get(route('mon-compte'))->assertOk()->assertSee('<svg', false);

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
