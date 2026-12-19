<?php

use App\Models\User;

test('un invité est renvoyé à la connexion', function () {
    $this->get(route('mon-compte'))->assertRedirect(route('login'));
});

test('un compte non confirmé est renvoyé à l’avis de confirmation', function () {
    $this->actingAs(User::factory()->unverified()->create())
        ->get(route('mon-compte'))
        ->assertRedirect(route('verification.notice'));
});

test('un compte confirmé voit son nom et son adresse', function () {
    $user = User::factory()->create(['name' => 'Marie Okemba', 'email' => 'marie@example.test']);

    $this->actingAs($user)
        ->get(route('mon-compte'))
        ->assertOk()
        ->assertSee('Marie Okemba')
        ->assertSee('marie@example.test')
        ->assertSee('Se déconnecter');
});
