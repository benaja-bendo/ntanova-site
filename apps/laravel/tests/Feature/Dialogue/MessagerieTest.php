<?php

use App\Actions\Dialogue\TraiterQuestion;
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

    expect(($this->page)(route('dialogue.lire', $sienne))->querySelectorAll('.message-fil')->length)->toBe(1);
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

test('une seule zone de saisie, sans retrait ni renvoi vers la page', function () {
    $repondue = ($this->ecrire)(731008, ['answer' => 'Oui.']);
    ($this->ecrire)(731008);

    $page = ($this->page)(route('dialogue.lire', $repondue));
    expect($page->querySelectorAll('.conv-fil textarea')->length)->toBe(1)
        ->and($page->querySelector('.conv-fil select[name="sujet"]'))->not->toBeNull()
        ->and($page->querySelector('.conv-fil')->textContent)->not->toContain('Retirer la question')->not->toContain('sur la page actuelle');
    $this->get('/confidentialite/')->assertOk()->assertDontSeeText('Vous pouvez retirer la question');
});

test('la saisie prolonge la réponse de l’école sur le même motif, et pose une question sur un autre', function () {
    $repondue = ($this->ecrire)(731009, ['topic' => 'frais', 'answer' => 'Dix mille.']);
    $ecrire = function (string $sujet, string $texte) use ($repondue) {
        $formulaire = ($this->page)(route('dialogue.lire', $repondue));

        return $this->post(route('dialogue.message', $repondue), ['sujet' => $sujet, 'message' => $texte,
            'envoi' => $formulaire->querySelector('input[name="envoi"]')->getAttribute('value')]);
    };

    $ecrire('frais', 'Et l’inscription ?')->assertRedirect(route('dialogue.lire', $repondue));
    expect($repondue->messages()->count())->toBe(1)->and(SchoolEnquiry::query()->count())->toBe(1);

    $ecrire('horaires', 'Le samedi aussi ?')->assertRedirect();
    expect(SchoolEnquiry::query()->where('topic', 'horaires')->sole()->question)->toBe('Le samedi aussi ?');

    // Deux appuis sur « Envoyer » ne font pas deux questions.
    $ecrire('horaires', 'Le samedi aussi ?')->assertRedirect();
    expect(SchoolEnquiry::query()->count())->toBe(2);
});

test('au-delà de trois questions sans réponse, rien ne part, même après avoir clos', function () {
    $premiere = ($this->ecrire)(731010);
    SchoolMembership::factory()->directeurDuSite($premiere->campus)->create();
    ($this->ecrire)(731010);
    ($this->ecrire)(731010);
    $page = ($this->page)(route('dialogue.lire', $premiere));
    expect($page->querySelector('.conv-fil textarea'))->toBeNull()
        ->and($page->querySelector('.conv-ferme')->textContent)->toContain('3 questions attendent déjà une réponse');

    $this->post(route('dialogue.clore', $premiere))->assertRedirect();
    $envoi = ($this->page)(route('dialogue.ecrire', 731010));
    expect($envoi->querySelector('textarea[name="question"]'))->toBeNull();
    $this->post(route('dialogue.message', $premiere), ['sujet' => 'autre', 'message' => 'Encore une.',
        'envoi' => app(TraiterQuestion::class)->preparer($this->famille, $premiere->campus)])->assertStatus(429);
    expect(SchoolEnquiry::query()->count())->toBe(3);
});

test('clore la conversation clôt toutes les questions de cette école, et elles seules', function () {
    $premiere = ($this->ecrire)(731011, ['answer' => 'Oui.']);
    ($this->ecrire)(731011);
    $ailleurs = ($this->ecrire)(731012);

    $this->actingAs($this->famille)->post(route('dialogue.clore', $premiere))->assertRedirect(route('dialogue.lire', $premiere));
    expect(SchoolEnquiry::query()->where('campus_id', $premiere->campus_id)->whereNull('closed_at')->count())->toBe(0)
        ->and($ailleurs->fresh()->closed_at)->toBeNull();
    expect(($this->page)(route('dialogue.lire', $premiere))->querySelector('.conv-clore'))->toBeNull();
});

test('une conversation close se voit : la saisie se range, la liste et le fil le disent', function () {
    $question = ($this->ecrire)(731013, ['answer' => 'Oui.']);
    SchoolMembership::query()->firstOrFail();
    $this->actingAs($this->famille)->post(route('dialogue.clore', $question));

    $page = ($this->page)(route('dialogue.lire', $question));
    expect($page->querySelector('.conv-fil')->classList->contains('conv-fil-clos'))->toBeTrue()
        ->and($page->querySelector('.conv-clos')->textContent)->toContain('Conversation close')->toContain('Par vous')
        ->and($page->querySelector('.conv-rouvrir:not([open]) textarea'))->not->toBeNull()
        ->and($page->querySelector('.fil-messages')->textContent)->toContain('Vous avez clos la conversation')
        ->and($page->querySelector('.conv-liste a.conv')->classList->contains('conv-close'))->toBeTrue();
});

test('ce qui n’a pas encore été lu est signalé dans le fil, une fois', function () {
    $question = ($this->ecrire)(731014, ['answer' => 'Lundi.']);

    expect(($this->page)(route('dialogue.lire', $question))->querySelectorAll('.conv-nouveaux')->length)->toBe(1)
        ->and(($this->page)(route('dialogue.lire', $question))->querySelector('.conv-nouveaux'))->toBeNull();
});

test('les jours se disent « Aujourd’hui » et « Hier », et les gestes rares sont dans un menu', function () {
    $this->travelTo(now()->setTime(12, 0));
    $this->travel(-1)->days();
    $question = ($this->ecrire)(731015);
    $this->travel(1)->days();
    ($this->ecrire)(731015);

    $page = ($this->page)(route('dialogue.lire', $question));
    expect(array_map(fn ($jour) => trim($jour->textContent), iterator_to_array($page->querySelectorAll('.conv-jour'))))
        ->toBe(['Hier', 'Aujourd’hui'])
        ->and($page->querySelector('.conv-menu')->textContent)->toContain('Voir la page de l’école')->toContain('Signaler un problème')->toContain('Clore la conversation')
        ->and($page->querySelector('.conv-menu a[href*="/contact/fiche/731015"]'))->not->toBeNull();
});
