<?php

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\ProgramProposal;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use App\Support\Enseignement;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;

/* Un groupe se dit comme on parle : ses jours, puis une heure de début et de fin. */

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->create(['public_number' => 700650, 'public_slug' => 'groupes']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'autre_formation']);
    $this->formation = CampusProgram::factory()->for($this->site)->create(['title' => 'Anglais', 'cycle' => 'autre_formation']);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->adresse = AdressesEcole::formationsPreparer($this->site, 'ajouter_groupe', $this->formation, null, $this->direction);
    $this->page = fn (TestResponse $reponse): Element => HTMLDocument::createFromString($reponse->getContent(), LIBXML_NOERROR)->documentElement;
    $this->texte = fn (?Element $element): string => trim(preg_replace('/\s+/u', ' ', (string) $element?->textContent));
    $this->envoyer = function (array $plages, string $geste = 'apercu', array $champs = []): TestResponse {
        $preuve = preuveDeFormation($this->actingAs($this->direction->user)->get($this->adresse)->assertOk());

        return $this->post($this->adresse, $champs + ['preuve' => $preuve, 'geste' => $geste, 'groupe' => 'Débutants du soir', 'etat' => 'inconnu', 'date' => now('Africa/Brazzaville')->toDateString(), 'plages' => $plages]);
    };
});

test('mardi et jeudi de 18 h à 20 h : des boutons, deux heures, et le résumé dit exactement cela', function () {
    $page = ($this->page)($this->actingAs($this->direction->user)->get($this->adresse)->assertOk());
    expect(array_map($this->texte, iterator_to_array($page->querySelectorAll('.jours label'))))->toBe(array_values(Enseignement::JOURS))
        ->and($page->querySelectorAll('input[type=time]')->length)->toBe(2);

    $reponse = ($this->envoyer)([['jours' => ['2', '4'], 'debut' => '18:00', 'fin' => '20:00']])->assertOk();
    $page = ($this->page)($reponse);
    expect(($this->texte)($page->querySelector('.resume-groupe')))->toContain('Mardi et jeudi de 18 h à 20 h');
    $this->post($this->adresse, ['preuve' => $page->querySelector('input[name=preuve]')->getAttribute('value'), 'accord' => '1', 'geste' => 'envoyer'])->assertSessionHasNoErrors();
    expect(collect(ProgramProposal::query()->sole()->payload['apres']['sessions'])->last()['slots'])->toEqual([['day' => 2, 'start' => '18:00', 'end' => '20:00'], ['day' => 4, 'start' => '18:00', 'end' => '20:00']]);
});

test('une heure qui ne va pas se dit à côté du champ, et rien ne s’efface', function (array $plage, string $phrase) {
    $page = ($this->page)(($this->envoyer)([$plage], champs: ['debut' => '2030-01-10'])->assertStatus(422));
    $bloc = $page->querySelector('.plage');
    expect(($this->texte)($bloc->querySelector('.erreur')))->toBe($phrase)->and($page->querySelectorAll('.erreur')->length)->toBe(1)
        ->and($page->querySelector('#groupe')->getAttribute('value'))->toBe('Débutants du soir')
        ->and($page->querySelector('[name=debut]')->getAttribute('value'))->toBe('2030-01-10')
        ->and(array_map(fn (Element $c): string => $c->getAttribute('value'), iterator_to_array($bloc->querySelectorAll('.jours [checked]'))))->toBe($plage['jours'] ?? [])
        ->and($bloc->querySelector('[name="plages[0][debut]"]')->getAttribute('value'))->toBe($plage['debut'] ?? '');
})->with([
    'fin avant le début' => [['jours' => ['2'], 'debut' => '20:00', 'fin' => '18:00'], 'La fin (18 h) doit venir après le début (20 h).'],
    'pas d’heure' => [['jours' => ['2', '4']], 'Il manque l’heure de début et l’heure de fin.'],
    'pas de jour' => [['debut' => '18:00', 'fin' => '20:00'], 'Il manque au moins un jour.'],
]);

test('d’autres heures certains jours s’ajoutent sans perdre les premières, et un groupe se rouvre comme il a été dit', function () {
    $page = ($this->page)(($this->envoyer)([['jours' => ['2', '4'], 'debut' => '18:00', 'fin' => '20:00']], 'creneau')->assertOk());
    expect($page->querySelectorAll('.plage')->length)->toBe(2)->and($page->querySelectorAll('.plage:first-of-type .jours [checked]')->length)->toBe(2);

    $this->formation->forceFill(['sessions' => [['code' => 'soir', 'title' => 'Soir', 'full' => false, 'starts_on' => null, 'ends_on' => null, 'checked_on' => '2026-12-01',
        'slots' => [['day' => 2, 'start' => '18:00', 'end' => '20:00'], ['day' => 4, 'start' => '18:00', 'end' => '20:00'], ['day' => 6, 'start' => '09:00', 'end' => '10:30']]]]])->save();
    $page = ($this->page)($this->get(AdressesEcole::formationsPreparer($this->site, 'modifier_groupe', $this->formation, 'soir', $this->direction))->assertOk());
    expect($page->querySelectorAll('.plage')->length)->toBe(2)
        ->and(str_replace("\u{A0}", ' ', Enseignement::semaine($this->formation->sessions[0]['slots'])))->toBe(['Mardi et jeudi de 18 h à 20 h', 'Samedi de 9 h à 10 h 30']);
});

test('deux cours qui se chevauchent restent refusées', function () {
    $page = ($this->page)(($this->envoyer)([['jours' => ['2'], 'debut' => '18:00', 'fin' => '20:00'], ['jours' => ['2'], 'debut' => '19:00', 'fin' => '21:00']])->assertStatus(422));
    expect(($this->texte)($page->querySelector('#seances')))->toContain('Deux cours se chevauchent le même jour.');
});

test('ajouter une formation demande l’essentiel ; le reste est replié, facultatif, et garde ce qui y est écrit', function () {
    $adresse = AdressesEcole::formationsPreparer($this->site, 'creer', null, null, $this->direction);
    $reponse = $this->actingAs($this->direction->user)->get($adresse)->assertOk();
    $page = ($this->page)($reponse);
    $visibles = fn (Element $page): array => array_map(fn (Element $c): string => $c->getAttribute('name'), array_values(array_filter(iterator_to_array($page->querySelectorAll('#modifier :is(input, select):not([type=hidden])')), fn (Element $c): bool => ! $c->closest('details'))));
    $reste = $page->querySelector('#modifier details:has([name=diplome])');
    // Un seul niveau dans ce lieu : la question ne se pose pas, mais la réponse part avec la demande.
    expect($visibles($page))->toBe(['titre', 'duree', 'unite'])
        ->and($page->querySelector('#modifier input[type=hidden][name=cycle]')?->getAttribute('value'))->toBe('autre_formation')
        ->and($reste->hasAttribute('open'))->toBeFalse()->and(($this->texte)($reste->querySelector('summary')))->toContain('facultatif')
        ->and(($this->texte)($page->querySelector('main')))->not->toContain('grille', 'version', 'séance');

    $saisie = ['titre' => 'Lingala', 'cycle' => 'autre_formation', 'duree' => '3', 'unite' => 'mois', 'date' => now('Africa/Brazzaville')->toDateString(), 'geste' => 'apercu', 'preuve' => preuveDeFormation($reponse)];
    $page = ($this->page)($this->post($adresse, $saisie + ['rythmes' => ['soir']])->assertOk());
    expect(($this->texte)($page->querySelector('main')))->toContain('Vérifiez votre demande', 'Lingala', '3 mois')
        ->and($page->querySelector('details:has(> summary) details:has([name=diplome])')->hasAttribute('open'))->toBeTrue();

    $page = ($this->page)($this->post($adresse, ['titre' => ''] + $saisie)->assertStatus(422));
    expect($page->querySelectorAll('main .erreur')->length)->toBe(1);

    // Dès deux niveaux, la personne choisit, sans réponse mise à sa place.
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'lycee']);
    $page = ($this->page)($this->get($adresse)->assertOk());
    expect($visibles($page))->toBe(['titre', 'cycle', 'duree', 'unite'])
        ->and(($this->texte)($page->querySelector('label[for=cycle]')))->toBe('Niveau de la formation (obligatoire)')
        ->and($page->querySelector('#cycle option[selected]'))->toBeNull();
});
