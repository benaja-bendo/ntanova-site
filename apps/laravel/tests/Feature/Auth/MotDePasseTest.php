<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

test('le mot de passe oublié envoie un lien puis permet d’en choisir un nouveau', function () {
    Notification::fake();
    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHas('status');

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'nouveau-mot-de-passe',
            'password_confirmation' => 'nouveau-mot-de-passe',
        ])->assertRedirect(route('login'));

        return true;
    });

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'nouveau-mot-de-passe'])
        ->assertRedirect(route('mon-compte'));
    $this->assertAuthenticatedAs($user);
});

test('une adresse inconnue ne reçoit rien', function () {
    Notification::fake();

    $this->post(route('password.email'), ['email' => 'inconnue@example.test'])
        ->assertSessionHasErrors('email');

    Notification::assertNothingSent();
});

test('un jeton invalide est refusé', function () {
    $user = User::factory()->create();

    $this->post(route('password.update'), [
        'token' => 'jeton-invalide',
        'email' => $user->email,
        'password' => 'nouveau-mot-de-passe',
        'password_confirmation' => 'nouveau-mot-de-passe',
    ])->assertSessionHasErrors('email');
});
