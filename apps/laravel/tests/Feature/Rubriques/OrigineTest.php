<?php

use App\Actions\Pages\RenseignementsPublics;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;
use App\Support\Enseignement;
use Dom\HTMLDocument;

/** Sous chaque renseignement, la page dit qui l'a donné : l'école, NTanova, ou un relais qui l'a vu. */
beforeEach(function () {
    $this->travelTo(now('Africa/Brazzaville')->setTime(10, 0));
    $this->jour = ContenuRubrique::jour();
    $this->dit = fn (string $origine): string => $origine.', le '.Enseignement::date($this->jour).'.';
    $this->site = Campus::factory()->publiee()->enRelecture()->create(['public_slug' => 'atelier', 'public_number' => 700306, 'city' => 'Ouesso']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->fondateur = agentInterne('fondateur');
    $this->mandater = fn (): SchoolMembership => $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();

    $this->ntanova = fn () => $this->actingAs($this->fondateur)->withSession(preuveDeSecondFacteur($this->fondateur));
    $this->saisies = [
        'equipements' => fn (): array => ['observed_on' => $this->jour, 'equipements' => ['bibliotheque' => ['value' => 'present']]],
        'admissions' => fn (): array => ['school_year' => '2090-2091', 'declared_on' => $this->jour, 'documents_text' => 'Acte de naissance'],
        'places_effectifs' => fn (): array => ['show_openings_public' => true, 'openings' => [['cycle' => 'primaire', 'level_label' => 'CM2', 'state' => 'peu', 'expires_on' => $this->jour]],
            'show_class_sizes_public' => true, 'class_sizes' => [['cycle' => 'primaire', 'level_label' => 'CP1', 'band' => '20_a_34']]],
    ];
    // Une école sans compte : NTanova écrit et publie seul.
    $this->parNTanova = function (string $rubrique, ?array $champs = null): CampusSectionProposal {
        ($this->ntanova)()->from(route('admin.rubriques.site', [$this->site, $rubrique]))
            ->post(route('admin.rubriques.enregistrer', [$this->site, $rubrique]), $champs ?? $this->saisies[$rubrique]())->assertSessionHasNoErrors();
        $item = CampusSectionProposal::query()->where('status', 'envoyee')->sole();
        $this->comparaison = ($this->comparer)(route('admin.rubriques.site', [$this->site, $rubrique]));
        $this->post(route('admin.rubriques.publier-fondateur', [$this->site, $item]), ['revision' => $item->revision, 'motif' => 'Appel reçu', 'confirmer' => '1'])->assertSessionHasNoErrors();

        return $item->refresh();
    };
    $this->parEcole = function (string $rubrique, ?array $champs = null): CampusSectionProposal {
        $item = app(ProposerRubrique::class)->enregistrer($this->mandat->user, $this->site->id, $rubrique, $this->mandat->id, $champs ?? $this->saisies[$rubrique]());
        ($this->ntanova)();
        $this->comparaison = ($this->comparer)(route('admin.rubriques.site', [$this->site, $rubrique]));
        $this->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => $item->revision])->assertSessionHasNoErrors();
        $autre = agentInterne();
        $this->actingAs($autre)->withSession(preuveDeSecondFacteur($autre))
            ->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => $item->refresh()->revision])->assertSessionHasNoErrors();

        return $item->refresh();
    };
    $this->comparer = fn (string $adresse): string => str(collect(HTMLDocument::createFromString($this->get($adresse)->assertOk()->getContent(), LIBXML_NOERROR)
        ->querySelectorAll('form[action*="/suivi/"]'))->map(fn ($f): string => $f->closest('article')->textContent)->implode(' '))->squish()->value();
    // Chaque renseignement de la page, avec la note qui le suit.
    $this->notes = function (?array $lignes = null): array {
        $page = HTMLDocument::createFromString($this->get($this->site->fresh()->adressePublique().'/')->assertOk()->getContent(), LIBXML_NOERROR);
        $notes = [];
        foreach ($page->querySelectorAll('main p.note') as $note) {
            $avant = $note->previousElementSibling;
            $notes[str($avant?->textContent ?? '')->squish()->value()] = str($note->textContent)->squish()->value();
        }

        return $lignes === null ? $notes : array_intersect_key($notes, array_flip($lignes));
    };
});

dataset('renseignements', [
    'un équipement' => ['equipements', ['Bibliothèque · Présent']],
    'une année d’inscription' => ['admissions', ['Acte de naissance']],
    'des places et un effectif' => ['places_effectifs', ['CM2 · Peu de places', 'CP1 · 20 à 34 élèves']],
]);

it('dit « D’après NTanova » sous ce que NTanova a saisi, dans la comparaison comme sur la page', function (string $rubrique, array $lignes) {
    ($this->parNTanova)($rubrique);

    expect($this->comparaison)->toContain('d’après NTanova')->not->toContain('d’après l’établissement')
        ->and(($this->notes)($lignes))->toBe(array_fill_keys($lignes, ($this->dit)('D’après NTanova')));
})->with('renseignements');

it('dit « D’après l’établissement » sous ce que l’école a écrit', function (string $rubrique, array $lignes) {
    ($this->mandater)();
    ($this->parEcole)($rubrique);

    expect($this->comparaison)->toContain('d’après l’établissement')->not->toContain('d’après NTanova')
        ->and(($this->notes)($lignes))->toBe(array_fill_keys($lignes, ($this->dit)('D’après l’établissement')));
})->with('renseignements');

it('garde « D’après NTanova » quand l’école confirme ce que NTanova a préparé, sans montrer la source privée', function (string $rubrique, array $lignes) {
    ($this->mandater)();
    ($this->ntanova)()->from(route('admin.rubriques.site', [$this->site, $rubrique]))->post(route('admin.rubriques.enregistrer', [$this->site, $rubrique]),
        $this->saisies[$rubrique]() + ['source_reference' => 'Appel de la directrice'])->assertSessionHasNoErrors();
    $item = CampusSectionProposal::query()->where('status', 'a_confirmer')->sole();
    $hub = route('ecole.page.hub', $this->site->public_number);
    expect(($this->comparer)(route('admin.rubriques.site', [$this->site, $rubrique])))->toContain('d’après NTanova');
    $this->actingAs($this->mandat->user)->get($hub)->assertOk()->assertSeeText('d’après NTanova')->assertDontSeeText('Appel de la directrice');
    $this->post(route('ecole.page.rubrique.agir', [$this->site->public_number, $item]), ['geste' => 'confirmer', 'revision' => $item->revision])->assertSessionHasNoErrors();
    ($this->ntanova)()->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => $item->refresh()->revision])->assertSessionHasNoErrors();

    expect(($this->notes)($lignes))->toBe(array_fill_keys($lignes, ($this->dit)('D’après NTanova')));
    $this->get($this->site->adressePublique().'/')->assertDontSeeText('Appel de la directrice');
})->with('renseignements');

it('corrige la réponse de l’école sans parler à sa place, et laisse à chacun le reste', function () {
    $fait = fn (string $cle, string $nom, string $source): array => ['key' => $cle, 'label' => $nom, 'value' => 'present', 'source' => $source, 'observed_on' => $this->jour, 'note' => null];
    $this->site->forceFill(['facts' => [$fait('eau', 'Eau', 'ecole'), $fait('cantine', 'Cantine', 'ecole'), $fait('cloture', 'Clôture', 'terrain')]])->save();

    ($this->parNTanova)('equipements', ['observed_on' => $this->jour, 'equipements' => ['cantine' => ['value' => 'absent']]]);

    expect(($this->notes)(['Eau · Présent', 'Cantine · Absent', 'Clôture · Présent']))->toBe([
        'Eau · Présent' => ($this->dit)('D’après l’établissement'),
        'Cantine · Absent' => ($this->dit)('D’après NTanova'),
        'Clôture · Présent' => ($this->dit)('Vu sur place'),
    ])->and($this->comparaison)->toContain('d’après l’établissement')->toContain('d’après NTanova');
});

it('laisse son origine à une place que personne n’a touchée', function () {
    ($this->parNTanova)('places_effectifs');
    ($this->mandater)();
    ['openings' => $places, 'class_sizes' => $effectifs] = $this->site->fresh()->only(['openings', 'class_sizes']);
    $garder = fn (array $l): array => array_diff_key($l, ['said_on' => 1, 'source' => 1]);
    ($this->parEcole)('places_effectifs', ['show_openings_public' => true, 'show_class_sizes_public' => true, 'class_sizes' => array_map($garder, $effectifs),
        'openings' => [...array_map($garder, $places), ['cycle' => 'primaire', 'level_label' => 'CE1', 'state' => 'complet', 'expires_on' => $this->jour]]]);

    expect(($this->notes)(['CM2 · Peu de places', 'CE1 · Complet', 'CP1 · 20 à 34 élèves']))->toBe([
        'CM2 · Peu de places' => ($this->dit)('D’après NTanova'),
        'CE1 · Complet' => ($this->dit)('D’après l’établissement'),
        'CP1 · 20 à 34 élèves' => ($this->dit)('D’après NTanova'),
    ]);
});

it('ne laisse pas une ancienne demande de NTanova, encore en attente, parler au nom de l’école', function () {
    ($this->ntanova)()->post(route('admin.rubriques.enregistrer', [$this->site, 'equipements']), $this->saisies['equipements']());
    $item = CampusSectionProposal::sole();
    $payload = $item->payload;
    $payload['apres']['facts'][0]['source'] = 'ecole';
    $item->forceFill(['payload' => $payload])->save();
    $this->post(route('admin.rubriques.publier-fondateur', [$this->site, $item]), ['revision' => $item->revision, 'motif' => 'Appel reçu', 'confirmer' => '1'])->assertSessionHasNoErrors();

    expect(($this->notes)()['Bibliothèque · Présent'])->toBe(($this->dit)('D’après NTanova'));
});

it('laisse les anciennes données telles qu’elles se lisaient', function () {
    $this->site->forceFill([
        'facts' => [['key' => 'eau', 'label' => 'Eau', 'value' => 'oui', 'source' => 'ecole', 'observed_on' => $this->jour],
            ['key' => 'toilettes', 'value' => 'absent', 'source' => 'terrain', 'observed_on' => $this->jour]],
        'admissions' => [['school_year' => '2090-2091', 'declared_on' => $this->jour, 'documents' => ['Acte de naissance'], 'steps' => []]],
        'contact_deadlines' => [['school_year' => '2090-2091', 'deadline' => '2090-09-30', 'declared_on' => $this->jour]],
        'show_openings_public' => true,
        'openings' => [['cycle' => 'primaire', 'level_label' => 'CM2', 'state' => 'peu', 'said_on' => $this->jour, 'expires_on' => $this->jour]],
    ])->save();

    $notes = ($this->notes)();
    expect($notes)->toMatchArray([
        'Eau · Présent' => ($this->dit)('D’après l’établissement'),
        'Acte de naissance' => ($this->dit)('D’après l’établissement'),
        'CM2 · Peu de places' => ($this->dit)('D’après l’établissement'),
    ])->and(implode(' ', array_keys($notes)))->not->toContain('Toilettes')
        // Une clé de plus ferait tomber la confirmation de chaque page déjà confirmée.
        ->and(array_keys(RenseignementsPublics::lire($this->site->fresh())['capacites'][0]))->toBe(['classe', 'etat', 'precision', 'date', 'fin', 'cycle']);
});

it('signe une actualité par celui qui l’a écrite, sans le deviner', function () {
    ($this->mandater)();
    $actualite = ['kind' => 'rentree', 'title' => 'Portes ouvertes', 'body' => 'Samedi à 9 h.', 'published_on' => $this->jour,
        'accord_qui' => 'directeur', 'accord_canal' => array_key_first(ContenuRubrique::CANAUX_ACCORD), 'accord_le' => $this->jour];
    $enregistrer = route('admin.rubriques.enregistrer', [$this->site, 'actualites']);
    ($this->ntanova)()->post($enregistrer, $actualite)->assertSessionHasErrors(['provided_by_school' => 'Il manque la signature de cette actualité : l’école ou NTanova.']);
    foreach (['0' => 'Portes ouvertes', '1' => 'Texte reçu de la direction'] as $signature => $titre) {
        ($this->ntanova)()->post($enregistrer, ['provided_by_school' => $signature, 'title' => $titre] + $actualite)->assertSessionHasNoErrors();
        $item = CampusSectionProposal::query()->where('status', 'a_confirmer')->sole();
        $this->actingAs($this->mandat->user)->post(route('ecole.page.rubrique.agir', [$this->site->public_number, $item]),
            ['geste' => 'confirmer', 'revision' => $item->revision])->assertSessionHasNoErrors();
        ($this->ntanova)()->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => $item->refresh()->revision])->assertSessionHasNoErrors();
    }
    ($this->parEcole)('actualites', ['provided_by_school' => '0', 'title' => 'Kermesse', 'accord' => '1'] + $actualite);

    $signee = fn (string $par): string => $par.' · '.Enseignement::date($this->jour);
    expect(($this->notes)(['Portes ouvertes', 'Texte reçu de la direction', 'Kermesse']))->toEqual([
        'Portes ouvertes' => $signee('NTanova'), 'Texte reçu de la direction' => $signee('Établissement'), 'Kermesse' => $signee('Établissement'),
    ]);
});
