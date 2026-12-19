<?php

use App\Models\User;

test('la connexion réussie mène à Mon compte', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('mon-compte'));

    $this->assertAuthenticatedAs($user);
});

test('un mauvais mot de passe est refusé', function () {
    $user = User::factory()->create();

    $this->from(route('login'))->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'mauvais',
    ])->assertRedirect(route('login'))->assertSessionHasErrors('email');

    $this->assertGuest();
});

test('les tentatives de connexion sont limitées', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $essai) {
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'mauvais']);
    }

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertTooManyRequests();

    $this->assertGuest();
});

test('la déconnexion ferme la session', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('logout'))
        ->assertRedirect();

    $this->assertGuest();
});
