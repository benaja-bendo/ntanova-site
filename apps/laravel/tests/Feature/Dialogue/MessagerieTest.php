<?php

use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;
use Dom\HTMLDocument;

beforeEach(function () {
    $this->famille = User::factory()->create();
    $this->ecrire = function (int $numero, array $champs = []): SchoolEnquiry {
        $site = Campus::query()->where('public_number', $numero)->first()
            ?? Campus::factory()->publiee()->create(['public_number' => $numero, 'public_slug' => 'ecole-'.$numero]);
        $reponse = isset($champs['answer']) ? ['answer_membership_id' => (SchoolMembership::query()->where('campus_id', $site->id)->first()
            ?? SchoolMembership::factory()->directeurDuSite($site)->create())->id, 'answered_at' => now()] : [];

        return SchoolEnquiry::factory()->pourSite($site)->create(['user_id' => $this->famille->id, ...$reponse, ...$champs]);
    };
    $this->page = fn (string $adresse) => HTMLDocument::createFromString(
        $this->actingAs($this->famille)->get($adresse)->assertOk()->getContent(), LIBXML_NOERROR);
});

test('sans message, la page le dit avec une image et un bouton vers la recherche', function () {
    $page = ($this->page)(route('dialogue.index'));

    expect($page->querySelector('.messagerie-vide h2')->textContent)->toBe('Aucun message pour le moment')
        ->and($page->querySelector('.messagerie-vide svg'))->not->toBeNull()
        ->and($page->querySelector('.messagerie-vide a.bouton')->getAttribute('href'))->toBe(route('annuaire').'/')
        ->and($page->querySelector('.conv-liste'))->toBeNull();
});

test('la liste a une ligne par école, et la conversation réunit ses motifs dans l’ordre des envois', function () {
    $this->travel(-2)->days();
    ($this->ecrire)(731001, ['topic' => 'frais', 'question' => 'Combien par mois ?']);
    $this->travelBack();
    $derniere = ($this->ecrire)(731001, ['topic' => 'horaires', 'question' => 'Et le samedi ?']);
    ($this->ecrire)(731002);

    $liste = ($this->page)(route('dialogue.index'));
    expect($liste->querySelectorAll('.conv-liste li')->length)->toBe(2);

    $conversation = ($this->page)(route('dialogue.lire', $derniere));
    expect(array_map(fn ($motif) => trim($motif->textContent), iterator_to_array($conversation->querySelectorAll('.conv-motif > strong'))))
        ->toBe(['Frais', 'Jours et horaires'])
        ->and($conversation->querySelectorAll('.conv-liste [aria-current]')->length)->toBe(1)
        ->and($conversation->querySelectorAll('.message-fil-moi')->length)->toBe(2);
});

test('« Messages » porte le nombre de conversations à lire, jusqu’à ce qu’elles soient ouvertes', function () {
    $this->travel(-1)->hours();
    $premiere = ($this->ecrire)(731003, ['answer' => 'Le lundi.']);
    ($this->ecrire)(731003, ['answer' => 'Le mardi.']);
    ($this->ecrire)(731004);
    $this->travelBack();

    $lien = fn () => ($this->page)(route('mon-compte'))->querySelector('.menu-local a[href="'.route('dialogue.index').'"]');
    expect($lien()->querySelector('.menu-nouveaux')->getAttribute('data-n'))->toBe('1')
        ->and($lien()->getAttribute('aria-label'))->toBe('Messages, 1 non lu');

    ($this->page)(route('dialogue.lire', $premiere));
    expect($lien()->querySelector('.menu-nouveaux'))->toBeNull();
});

test('le compte d’un autre n’entre ni dans la liste ni dans la pastille', function () {
    $sienne = ($this->ecrire)(731005);
    SchoolEnquiry::factory()->pourSite($sienne->campus)->create(['answer' => null]);

    expect(($this->page)(route('dialogue.lire', $sienne))->querySelectorAll('.conv-question')->length)->toBe(1);
});

test('une réponse fait remonter son école en tête de la liste', function () {
    $this->travel(-2)->days();
    $ancienne = ($this->ecrire)(731006);
    $this->travelBack();
    $this->travel(-1)->days();
    ($this->ecrire)(731007);
    $this->travelBack();
    $premiere = fn () => ($this->page)(route('dialogue.index'))->querySelector('.conv-liste a.conv')->getAttribute('href');
    expect($premiere())->not->toBe(route('dialogue.lire', $ancienne));

    $ancienne->forceFill(['answer' => 'Oui.', 'answered_at' => now(),
        'answer_membership_id' => SchoolMembership::factory()->directeurDuSite($ancienne->campus)->create()->id])->save();
    expect($premiere())->toBe(route('dialogue.lire', $ancienne));
});

test('la conversation ne propose ni clôture, ni retrait, ni renvoi vers la page', function () {
    $repondue = ($this->ecrire)(731008, ['answer' => 'Oui.']);

    $this->actingAs($this->famille)->get(route('dialogue.lire', $repondue))->assertOk()
        ->assertSee('name="precision"', false)
        ->assertDontSeeText('Retirer la question')
        ->assertDontSeeText('Clore l’échange')
        ->assertDontSee('conv-gestes', false);
    $this->get('/confidentialite/')->assertOk()->assertDontSeeText('Vous pouvez retirer la question');
});
