<?php

use App\Actions\Dialogue\TraiterQuestion;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolEnquiry;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Dom\HTMLDocument;

/*
 * Une famille ouvre son compte pour une raison : l'école lui a répondu. Elle doit le voir avant tout le reste.
 */

beforeEach(function () {
    $this->maman = User::factory()->create(['name' => 'Maman Fictive', 'email' => 'maman@exemple.test']);
    $this->ecole = fn (string $nom) => Campus::factory()->publiee()->for(Institution::factory()->create(['name' => $nom]))
        ->create(['public_number' => fake()->unique()->numberBetween(720000, 729999), 'public_slug' => 'ecole-'.fake()->unique()->numberBetween(1, 99999)]);
    $this->question = function (string $nom, array $champs = []): SchoolEnquiry {
        $site = ($this->ecole)($nom);
        $reponse = isset($champs['answer']) ? ['answer_membership_id' => SchoolMembership::factory()->directeurDuSite($site)->create()->id] : [];

        return SchoolEnquiry::factory()->pourSite($site)->create(['user_id' => $this->maman->id, ...$reponse, ...$champs]);
    };
    $this->titres = fn () => array_map(fn ($titre) => trim($titre->textContent), iterator_to_array(
        HTMLDocument::createFromString($this->actingAs($this->maman)->get(route('mon-compte'))->assertOk()->getContent(), LIBXML_NOERROR)->querySelectorAll('main h2')));
});

test('la réponse de l’école passe en premier, avec son nom, le début du texte et le chemin de la conversation', function () {
    $longue = 'Bonjour, les cours du soir ont lieu le mardi et le jeudi. '.str_repeat('Voici tous les détails. ', 20).'Fin lointaine';
    $fil = ($this->question)('Les Palmiers fictifs', ['answer' => $longue, 'answered_at' => now()]);
    ($this->question)('Les Flamboyants fictifs');
    SchoolInvitation::factory()->gestionnaire(($this->ecole)('Les Cocotiers fictifs'))->create(['email' => 'maman@exemple.test']);

    expect(($this->titres)()[0])->toBe('À suivre');
    $this->get(route('mon-compte'))->assertSeeTextInOrder(['Nouvelle réponse · Les Palmiers fictifs', 'les cours du soir ont lieu le mardi', 'Une invitation à examiner', 'Les Cocotiers fictifs', 'Mes invitations'])
        ->assertSeeText('maman@exemple.test')
        ->assertSee('href="'.route('dialogue.lire', $fil).'"', false)->assertDontSeeText('Fin lointaine');

    // Elle l'ouvre : la réponse reste là, sans se dire nouvelle. Elle écrit : c'est à l'école de répondre.
    $this->get(route('dialogue.lire', $fil))->assertOk();
    $this->get(route('mon-compte'))->assertSeeText('Réponse · Les Palmiers fictifs')->assertDontSeeText('Nouvelle réponse');
    $this->post(route('dialogue.suivre', $fil), ['precision' => 'Et le samedi ?'])->assertRedirect();
    $this->get(route('mon-compte'))->assertDontSeeText('Réponse · Les Palmiers fictifs');

    // Dans une conversation suivie, c'est la dernière réponse qui se lit ici, pas la première.
    $this->travel(1)->minutes();
    $direction = SchoolMembership::query()->findOrFail($fil->answer_membership_id);
    app(TraiterQuestion::class)->repondre($direction->user, $direction->id, $fil->id, 'Le samedi aussi, de 9 h à 12 h.');
    $this->get(route('mon-compte'))->assertSeeText('Le samedi aussi')->assertDontSeeText('les cours du soir ont lieu')->assertSeeText('Nouvelle réponse');
});

test('plusieurs réponses se rangent, les non lues d’abord, et une conversation retirée ou close n’y est plus', function () {
    ($this->question)('École déjà lue', ['answer' => 'Lue', 'answered_at' => now(), 'visitor_read_at' => now()->addSecond()]);
    ($this->question)('École non lue', ['answer' => 'Pas encore lue', 'answered_at' => now()->subDay()]);
    ($this->question)('École retirée', ['answer' => 'Retirée', 'answered_at' => now(), 'withdrawn_at' => now()]);
    ($this->question)('École close', ['answer' => 'Close', 'answered_at' => now(), 'closed_at' => now()]);
    ($this->question)('École d’une autre', ['user_id' => User::factory()->create()->id, 'answer' => 'Pour une autre', 'answered_at' => now()]);

    expect(($this->titres)()[0])->toBe('À suivre');
    $this->get(route('mon-compte'))->assertSeeTextInOrder(['École non lue', 'École déjà lue'])
        ->assertDontSeeText('École retirée')->assertDontSeeText('École close')->assertDontSeeText('Pour une autre');
});

test('une famille qui n’a rien commencé est invitée à chercher une école, sans un mot d’administration', function () {
    expect(($this->titres)()[0])->toBe("Une question pour une école\u{00A0}?");
    $page = $this->get(route('mon-compte'))->assertSee('href="'.route('annuaire').'/"', false);
    foreach (['Mes écoles', 'Espace relais', 'Administration', 'mandat', 'Aucun accès', 'établissement', 'Mes accès'] as $mot) {
        $page->assertDontSeeText($mot);
    }
    // Elle attend une réponse : on ne lui propose plus de commencer.
    ($this->question)('Les Palmiers fictifs');
    expect(($this->titres)())->not->toContain("Une question pour une école\u{00A0}?");
    $this->get(route('mon-compte'))->assertSeeText('1 question en attente');
});

test('les espaces disponibles passent avant les raccourcis sans activité', function () {
    $this->seed(RoleSeeder::class);
    $fondateur = User::factory()->withTwoFactor()->create();
    $fondateur->assignRole(Role::Administrateur);
    $this->maman = $fondateur;
    expect(array_slice(($this->titres)(), 0, 2))->toBe(['Mes espaces', 'Raccourcis'])->and(($this->titres)())->not->toContain('Mes écoles');
});
