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

test('un compte confirmé voit son nom, son adresse et le même habillage public NTanova (hors indexation)', function () {
    $user = User::factory()->create(['name' => 'Personne Fictive', 'email' => 'personne.fictive@example.test']);

    $this->actingAs($user)
        ->get(route('mon-compte'))
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertSee('class="bandeau"', false)
        ->assertSee('class="pied"', false)
        ->assertSeeText('Écoles et formations')
        ->assertSeeText('S’orienter')
        ->assertSeeText('Pour les écoles')
        ->assertSee('Personne Fictive')
        ->assertSee('personne.fictive@example.test')
        ->assertSee('Se déconnecter');
});
