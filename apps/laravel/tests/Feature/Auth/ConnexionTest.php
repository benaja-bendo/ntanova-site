<?php

use App\Models\Campus;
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

test('l’en-tête public reste anonyme et Mon compte oriente vers la connexion au besoin', function () {
    Campus::factory()->publiee()->create(['public_number' => 615932, 'public_slug' => 'les-palmiers']);
    $pages = ['/', '/ecoles/', '/ecoles/les-palmiers-615932/'];

    foreach ($pages as $page) {
        $html[$page] = $this->get($page)->assertOk()->assertHeaderMissing('Set-Cookie')
            ->assertSee('Mon compte')->assertSee(route('mon-compte'))->getContent();
    }
    $this->get(route('mon-compte'))->assertRedirect(route('login'));

    $this->actingAs(User::factory()->create());

    foreach ($pages as $page) {
        $this->get($page)->assertOk()->assertHeaderMissing('Set-Cookie')->assertContent($html[$page]);
    }
    $this->get(route('mon-compte'))->assertOk();
});
