<?php

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

test('un compte créé n’a aucun rôle et reçoit la confirmation de son adresse', function () {
    Notification::fake();

    $this->post(route('register.store'), [
        'name' => 'Personne Fictive',
        'email' => 'personne.fictive@example.test',
        'password' => 'un-mot-de-passe-solide',
        'password_confirmation' => 'un-mot-de-passe-solide',
    ])->assertRedirect(route('mon-compte'));

    $user = User::where('email', 'personne.fictive@example.test')->firstOrFail();

    expect($user->roles)->toBeEmpty()
        ->and($user->hasVerifiedEmail())->toBeFalse();
    $this->assertAuthenticatedAs($user);
    Notification::assertSentTo($user, VerifyEmail::class);
});

test('l’inscription refuse une adresse déjà utilisée', function () {
    User::factory()->create(['email' => 'personne.fictive@example.test']);

    $this->post(route('register.store'), [
        'name' => 'Autre',
        'email' => 'personne.fictive@example.test',
        'password' => 'un-mot-de-passe-solide',
        'password_confirmation' => 'un-mot-de-passe-solide',
    ])->assertSessionHasErrors('email');

    expect(User::count())->toBe(1);
});

test('le lien signé confirme l’adresse', function () {
    $user = User::factory()->unverified()->create();

    $lien = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
        'id' => $user->getKey(),
        'hash' => sha1($user->getEmailForVerification()),
    ]);

    $this->actingAs($user)->get($lien)->assertRedirect();

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});
