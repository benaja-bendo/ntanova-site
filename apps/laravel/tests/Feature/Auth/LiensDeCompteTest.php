<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;

test('le courrier de récupération n’expose pas l’adresse dans le lien', function () {
    $personne = User::factory()->create();
    $url = (new ResetPassword('exemple'))->toMail($personne)->actionUrl;
    expect($url)->toBe(route('password.reset', ['token' => 'exemple']));
});

test('la confirmation est opaque, signée, limitée au compte et à son adresse actuelle', function () {
    $personne = User::factory()->unverified()->create();
    $url = (new VerifyEmail)->toMail($personne)->actionUrl;
    expect($url)->not->toContain($personne->id)->not->toContain($personne->email)->not->toContain(sha1($personne->email));
    $this->actingAs(User::factory()->unverified()->create())->get($url)->assertForbidden();
    $this->actingAs($personne)->get($url.'a')->assertForbidden();
    $personne->update(['email' => 'changement@exemple.test']);
    $this->get($url)->assertForbidden();
    $autre = (new VerifyEmail)->toMail($personne)->actionUrl;
    $this->travel(61)->minutes();
    $this->get($autre)->assertForbidden();
    $this->assertFalse($personne->fresh()->hasVerifiedEmail());
});

test('le courrier local est inaccessible en dehors du pilote', function () {
    $this->get('/simulation/courrier')->assertNotFound();
});

test('un second appui sur le lien de confirmation ramène au compte au lieu d’une page interdite', function () {
    $personne = User::factory()->unverified()->create();
    $url = (new VerifyEmail)->toMail($personne)->actionUrl;
    $this->actingAs($personne)->get($url)->assertRedirect();
    expect($personne->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->get($url)->assertRedirect();
});
