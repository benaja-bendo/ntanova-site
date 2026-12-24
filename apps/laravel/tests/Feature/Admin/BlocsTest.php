<?php

use App\Models\User;
use App\Support\Demandes\MotsDEtat;
use Illuminate\Support\Facades\DB;

test('la page des blocs montre chaque bloc et chaque mot d’état, avec des exemples inventés', function () {
    $agent = agentInterne('relecteur');
    $requetes = [];
    DB::listen(function ($requete) use (&$requetes) {
        $requetes[] = $requete->sql;
    });
    $page = ouvrirEnInterne($agent, route('admin.blocs'))->assertOk()->assertSee('École inventée des Exemples')
        ->assertSee('Écris un repère plus précis.')->assertSee('aria-invalid="true"', false);
    foreach (MotsDEtat::MOTS as $mots) {
        foreach ($mots as $mot) {
            $page->assertSee($mot);
        }
    }
    // La faute d'exemple reste sous son champ : en haut, elle passerait pour une vraie.
    expect(substr_count($page->getContent(), 'Écris un repère plus précis.'))->toBe(1);
    // Aucun formulaire dans la page, hors du menu : rien ne peut partir d'ici.
    expect(preg_match('#<main.*?</main>#s', $page->getContent(), $corps))->toBe(1)
        ->and(substr_count($corps[0], '<article'))->toBe(5)->and($corps[0])->not->toContain('method="post"')
        ->and(array_filter($requetes, fn (string $sql): bool => str_contains($sql, 'campuses') || str_contains($sql, 'proposals')))->toBe([]);
});

test('la page des blocs est réservée à l’administration, et « Plus » y mène sans qu’elle soit au menu', function () {
    $this->get(route('admin.blocs'))->assertRedirect();
    $this->actingAs(User::factory()->create())->get(route('admin.blocs'))->assertForbidden();
    $agent = agentInterne('relecteur');
    ouvrirEnInterne($agent, route('admin.groupe', 'plus'))->assertOk()->assertSee(route('admin.blocs'));
    ouvrirEnInterne($agent, route('admin'))->assertOk()->assertDontSee(route('admin.blocs'));
});
