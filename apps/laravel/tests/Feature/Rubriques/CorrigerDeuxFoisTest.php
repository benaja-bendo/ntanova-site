<?php

use App\Actions\Pages\PublierBrouillon;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;
use Dom\HTMLDocument;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;

/*
 * NTanova réécrit une rubrique qui n'a qu'une valeur sur la page : sa demande précédente laisse sa place, avec sa trace.
 * Rien de ce qu'elle portait ne se perd en silence, et une demande écrite par l'école n'est jamais remplacée.
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(now('Africa/Brazzaville')->setTime(10, 0));
    $this->jour = ContenuRubrique::jour();
    $this->site = Campus::factory()->enRelecture()->create(['city' => 'Brazzaville', 'district' => 'Moungali', 'neighbourhood' => null, 'landmark' => 'Portail gris']);
    $this->site->institution->update(['name' => 'École fictive du Fleuve', 'kind' => 'privee']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->fondateur = agentInterne('fondateur');
    $this->ntanova = fn () => $this->actingAs($this->fondateur)->withSession(preuveDeSecondFacteur($this->fondateur));
    $this->ecran = fn (string $rubrique = 'localisation'): TestResponse => ($this->ntanova)()->get(route('admin.rubriques.site', [$this->site, $rubrique]))->assertOk();
    $this->ecrire = fn (array $champs, string $rubrique = 'localisation'): TestResponse => ($this->ntanova)()
        ->post(route('admin.rubriques.enregistrer', [$this->site, $rubrique]), $champs + ['source_reference' => 'Appel du 20 décembre']);
    $this->repere = fn (string $repere): TestResponse => ($this->ecrire)(['city' => 'Brazzaville', 'district' => 'Moungali', 'landmark' => $repere])->assertSessionHasNoErrors();
    $this->ouvertes = fn (string $rubrique = 'localisation'): Collection => CampusSectionProposal::query()->where('campus_id', $this->site->id)
        ->where('section', $rubrique)->whereIn('status', CampusSectionProposal::EN_COURS)->orderBy('id')->get();
    // Ce qu'un navigateur enverrait du formulaire tel qu'il s'affiche.
    $this->saisie = function (string $rubrique = 'localisation'): array {
        $paires = [];
        $formulaire = HTMLDocument::createFromString(($this->ecran)($rubrique)->getContent(), LIBXML_NOERROR)->querySelector('form[aria-labelledby=formulaire-rubrique]');
        foreach ($formulaire->querySelectorAll('input:not([type=file]), select, textarea') as $champ) {
            if ($champ->getAttribute('type') === 'checkbox' && ! $champ->hasAttribute('checked')) {
                continue;
            }
            $paires[] = urlencode($champ->getAttribute('name')).'='.urlencode(match (strtolower($champ->tagName)) {
                'select' => ($champ->querySelector('option[selected]') ?? $champ->querySelector('option'))->getAttribute('value'),
                'textarea' => $champ->textContent,
                default => $champ->getAttribute('value') ?? '',
            });
        }
        parse_str(implode('&', $paires), $saisie);

        return $saisie;
    };
    $this->preparer = fn (array $propositions): TestResponse => ($this->ntanova)()->from(route('admin.catalogue.publier.voir', $this->site))
        ->post(route('admin.catalogue.publier.preparer', $this->site), ['source_origin' => 'fondateur', 'source_label' => 'Appel de l’école', 'scope_note' => 'Page entière',
            'reason' => 'Première page', 'propositions_soumises' => '1', 'propositions' => $propositions]);
    $this->publier = fn (CampusPublicationProposal $page): TestResponse => ($this->ntanova)()->from(route('admin.catalogue.publier.voir', $this->site))
        ->post(route('admin.catalogue.publier.decider', [$this->site, $page]), ['revision' => $page->revision, 'confirmer' => '1', 'mode_fondateur' => '1']);
    // Des demandes empilées avant cette règle.
    $this->empiler = function (string $repere): CampusSectionProposal {
        $ancienne = ($this->ouvertes)()->last();
        $item = $ancienne->replicate();
        $item->payload = array_replace_recursive($ancienne->payload, ['apres' => ['landmark' => $repere]]);
        $item->save();

        return $item;
    };
});

test('trois corrections de la même rubrique laissent une seule demande, la dernière, et les autres dans l’historique', function (string $rubrique, array $champs, string $cle, array $valeurs, string $avant) {
    // NTanova ne prépare ce mot que pour une école qui a un compte.
    $rubrique === 'mot_direction' && SchoolMembership::factory()->directeurDuSite($this->site)->create();
    foreach ($valeurs as $valeur) {
        ($this->ecrire)([$cle => $valeur] + $champs + ['declared_on' => $this->jour], $rubrique)->assertSessionHasNoErrors();
    }
    $toutes = CampusSectionProposal::query()->orderBy('id')->get();
    expect($toutes->pluck('status')->all())->toBe(['remplacee', 'remplacee', 'envoyee'])
        ->and($toutes->map(fn (CampusSectionProposal $item): mixed => $item->payload['apres'][$cle])->all())->toBe($valeurs)
        ->and(Activity::query()->where('event', 'remplacer')->orderBy('id')->pluck('subject_id')->all())->toBe($toutes->take(2)->modelKeys())
        ->and(session('status'))->toEndWith(' Cet envoi remplace la demande précédente. '.$avant);
    // Le même envoi, deux fois : rien ne part, rien n'est remplacé.
    ($this->ecrire)([$cle => $valeurs[2]] + $champs + ['declared_on' => $this->jour], $rubrique)->assertSessionHas('status', 'Cette demande était déjà envoyée. Rien n’est parti deux fois.');
    expect(CampusSectionProposal::count())->toBe(3);
    ($this->ntanova)()->get(route('admin.historique', ['site' => $this->site->id]))->assertOk()->assertSeeText('Version remplacée ou retirée');
})->with([
    'repère' => ['localisation', ['city' => 'Brazzaville'], 'landmark', ['Portail bleu', 'Portail vert', 'Portail rouge'], 'Repère avant : « Portail vert ».'],
    'identité' => ['identite', ['name' => 'École fictive du Fleuve'], 'acronym', ['EFA', 'EFB', 'EFC'], 'Sigle avant : « EFB ».'],
    'enseignement' => ['enseignement', ['cycles' => ['primaire']], 'curriculum_note', ['Anglais au CP.', 'Anglais au CE1.', 'Anglais au CE2.'], 'Précision avant : « Anglais au CE1 ».'],
    'mot de la direction' => ['mot_direction', ['statement_stated_on' => '2026-12-01'], 'statement_body', ['Bienvenue.', 'Bienvenue à tous.', 'Bienvenue chez nous.'], 'Mot de la direction avant : « Bienvenue à tous ».'],
    'places et effectifs' => ['places_effectifs', ['show_openings_public' => '1'], 'openings', array_map(fn (string $etat): array => [
        ['cycle' => 'primaire', 'level_label' => 'CM2', 'state' => $etat, 'detail' => null, 'expires_on' => '2027-06-30', 'said_on' => '2026-12-01']], ['disponibles', 'peu', 'complet']), 'Places avant : « Primaire · CM2 · Peu de places · annoncé le 1er décembre 20… ».'],
]);

test('le formulaire repart de la demande en attente et le dit : corriger le quartier garde le repère déjà corrigé', function () {
    ($this->ecran)()->assertDontSeeText('Le formulaire reprend cette demande');
    ($this->repere)('Portail bleu');
    ($this->ecran)()->assertSeeText('Une demande attend déjà pour cette rubrique. Le formulaire reprend cette demande, et ton envoi la remplacera.');
    $saisie = ($this->saisie)();
    expect($saisie['landmark'])->toBe('Portail bleu');

    ($this->ecrire)(['neighbourhood' => 'Plateau'] + $saisie)->assertSessionHasNoErrors();
    expect(($this->ouvertes)()->sole()->payload['apres'])->toMatchArray(['landmark' => 'Portail bleu', 'neighbourhood' => 'Plateau']);
});

test('renvoyer sans y toucher le formulaire qui repart d’une demande ne crée rien', function (string $rubrique, array $champs) {
    $rubrique === 'mot_direction' && SchoolMembership::factory()->directeurDuSite($this->site)->create();
    ($this->ecrire)($champs, $rubrique)->assertSessionHasNoErrors();
    $this->travel(1)->days();
    ($this->ecrire)(($this->saisie)($rubrique), $rubrique)->assertSessionHasNoErrors();
    expect(CampusSectionProposal::count())->toBe(1);
})->with([
    'identité' => ['identite', ['label' => 'Centre', 'name' => 'École du Fleuve', 'acronym' => 'EF', 'kind' => 'publique', 'founded_year' => '1998']],
    'localisation' => ['localisation', ['city' => 'Dolisie', 'landmark' => 'Gare', 'latitude' => '-4.2', 'longitude' => '12.7', 'position_source' => 'ecole']],
    'enseignement' => ['enseignement', ['cycles' => ['college'], 'teaching_languages' => ['fr'], 'shifts' => ['soir'], 'curriculum_note' => 'Note', 'declared_on' => '2026-12-01']],
    'équipements' => ['equipements', ['observed_on' => '2026-12-01', 'equipements' => ['cantine' => ['value' => 'present', 'note' => 'Le midi']]]],
    'places' => ['places_effectifs', ['show_openings_public' => '1', 'openings' => [['cycle' => 'primaire', 'state' => 'peu', 'expires_on' => '2027-06-30']]]],
    'mot' => ['mot_direction', ['statement_body' => 'Bienvenue.', 'statement_stated_on' => '2026-12-01']],
]);

test('ce qu’un relais a vu reste dans la demande quand NTanova la complète', function () {
    $visite = now()->subDay()->startOfSecond()->toIso8601String();
    $surPlace = fn (string $rubrique, array $champs): CampusSectionProposal => app(ProposerRubrique::class)
        ->enregistrer($this->fondateur, $this->site->id, $rubrique, null, $champs + ['source_reference' => 'Relevé fictif'], surPlace: true);
    $surPlace('localisation', ['city' => 'Brazzaville', 'landmark' => 'Portail bleu', 'latitude' => -4.25, 'longitude' => 15.25, 'position_source' => 'relais', 'located_at' => $visite, 'surveyed_at' => $visite]);
    ($this->ecrire)(['neighbourhood' => 'Plateau'] + ($this->saisie)())->assertSessionHasNoErrors();
    expect(($this->ouvertes)()->sole()->payload['apres'])->toMatchArray(['landmark' => 'Portail bleu', 'neighbourhood' => 'Plateau', 'position_source' => 'relais', 'located_at' => $visite, 'surveyed_at' => $visite]);
    // Déplacée à la main, la position n'est plus celle relevée ce jour-là. La visite, elle, a eu lieu.
    ($this->ecrire)(['latitude' => '-4.3', 'position_source' => 'carte_en_ligne'] + ($this->saisie)())->assertSessionHasNoErrors();
    expect(($this->ouvertes)()->sole()->payload['apres'])->toMatchArray(['surveyed_at' => $visite])->not->toHaveKey('located_at');

    // Le relais n'a vu que les niveaux : les langues et les horaires déjà demandés restent, avec leur date.
    ($this->ecrire)(['cycles' => ['primaire'], 'teaching_languages' => ['fr'], 'shifts' => ['matin'], 'declared_on' => '2026-12-01'], 'enseignement')->assertSessionHasNoErrors();
    $surPlace('enseignement', ['cycles' => ['primaire', 'college'], 'declared_on' => $this->jour]);
    expect(($this->ouvertes)('enseignement')->sole()->payload['apres'])
        ->toMatchArray(['cycles' => ['primaire', 'college'], 'teaching_languages' => ['fr'], 'shifts' => ['matin'], 'declared_on' => '2026-12-01']);
});

test('les équipements s’ajoutent dans une seule demande, et ce qui a été vu sur place le reste', function () {
    app(ProposerRubrique::class)->enregistrer($this->fondateur, $this->site->id, 'equipements', null,
        ['observed_on' => '2026-12-02', 'equipements' => ['eau' => ['value' => 'present']], 'source_reference' => 'Relevé fictif'], surPlace: true);
    $envoyer = fn (array $equipements): TestResponse => ($this->ecrire)(['observed_on' => $this->jour, 'equipements' => $equipements], 'equipements')->assertSessionHasNoErrors();
    // Un formulaire ouvert avant ne nomme pas l'eau : elle reste demandée.
    $envoyer(['cantine' => ['value' => 'present']]);
    $saisie = ($this->saisie)('equipements')['equipements'];
    expect($saisie['eau']['value'])->toBe('present')->and($saisie['cantine']['value'])->toBe('present')->and($saisie['transport']['value'])->toBe('');
    $envoyer(['cantine' => ['value' => 'absent']] + $saisie);

    $faits = collect(($this->ouvertes)('equipements')->sole()->payload['apres']['facts'])->keyBy('key');
    expect($faits)->toHaveCount(2)
        ->and($faits['eau'])->toMatchArray(['value' => 'present', 'source' => 'terrain', 'observed_on' => '2026-12-02'])
        ->and($faits['cantine'])->toMatchArray(['value' => 'absent', 'observed_on' => $this->jour]);
});

test('écrire ce que dit déjà la page explique quoi faire de la demande qui attend', function () {
    ($this->repere)('Portail bleu');
    ($this->ecrire)(['city' => 'Brazzaville', 'district' => 'Moungali', 'landmark' => 'Portail gris'])->assertRedirect();
    $this->get(route('admin.rubriques.site', [$this->site, 'localisation']))->assertSeeText('La page dit déjà cela, mais une demande attend avec autre chose. Pour y renoncer, annule-la dans « Suivi des propositions », plus bas.');
    expect(($this->ouvertes)()->sole()->payload['apres']['landmark'])->toBe('Portail bleu');
});

test('un retrait et un nouveau mot de la direction ne s’opposent pas : le dernier geste compte', function () {
    SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->site->forceFill(['statement_body' => 'Ancien mot.', 'statement_stated_on' => '2026-11-01'])->save();
    ($this->ecrire)(['statement_body' => 'Nouveau mot.', 'statement_stated_on' => $this->jour], 'mot_direction')->assertSessionHasNoErrors();
    ($this->ntanova)()->post(route('admin.rubriques.retirer', [$this->site, 'mot_direction']), ['cible' => 'mot'])->assertSessionHasNoErrors();
    expect(($this->ouvertes)('mot_direction')->sole()->operation)->toBe('retirer');
    ($this->ecran)('mot_direction')->assertSeeText('Une demande de retrait attend déjà');
    ($this->ecrire)(['statement_body' => 'Dernier mot.', 'statement_stated_on' => $this->jour], 'mot_direction')->assertSessionHasNoErrors();
    expect(($this->ouvertes)('mot_direction')->sole()->payload['apres']['statement_body'])->toBe('Dernier mot.');
});

test('une page déjà préparée avec l’ancien repère ne se publie pas : une phrase le dit, et on la prépare de nouveau', function () {
    ($this->repere)('Portail bleu');
    ($this->preparer)([($this->ouvertes)()->sole()->id])->assertSessionHasNoErrors();
    $ancienne = CampusPublicationProposal::sole();
    ($this->repere)('Portail vert');

    ($this->publier)($ancienne)->assertRedirect(route('admin.catalogue.publier.voir', $this->site))->assertSessionHasErrors(['demande' => PublierBrouillon::CHANGEE]);
    ($this->ntanova)()->get(route('admin.catalogue.publier.voir', $this->site))->assertOk()->assertSeeText('prépare la publication de nouveau')->assertSee('id="preparer"', false);
    expect($this->site->refresh()->publication)->toBe(Publication::Brouillon);

    $this->travel(1)->minutes();
    ($this->preparer)([($this->ouvertes)()->sole()->id])->assertSessionHasNoErrors();
    // L'onglet resté ouvert montre encore la première préparation.
    ($this->publier)($ancienne)->assertRedirect(route('admin.catalogue.publier.voir', $this->site))->assertSessionHasErrors(['demande' => PublierBrouillon::CHANGEE]);
    ($this->publier)(CampusPublicationProposal::query()->where('status', 'preparee')->sole())->assertSessionHasNoErrors();
    expect($this->site->refresh()->publication)->toBe(Publication::Publiee)->and($this->site->landmark)->toBe('Portail vert')
        ->and(CampusSectionProposal::query()->orderBy('id')->pluck('status')->all())->toBe(['remplacee', 'diffusee']);
});

test('un écran de préparation resté ouvert ne laisse pas la nouvelle version de côté', function () {
    ($this->repere)('Portail bleu');
    $ancienne = ($this->ouvertes)()->sole();
    ($this->repere)('Portail vert');
    ($this->preparer)([$ancienne->id])->assertRedirect(route('admin.catalogue.publier.voir', $this->site));
    $page = HTMLDocument::createFromString($this->get(route('admin.catalogue.publier.voir', $this->site))->assertSeeText('La liste est à jour')->getContent(), LIBXML_NOERROR);
    $case = $page->querySelector('#preparer input[name="propositions[]"]');
    expect($case->getAttribute('value'))->toBe(($this->ouvertes)()->sole()->id)->and($case->hasAttribute('checked'))->toBeTrue()
        ->and($page->querySelector('#pub-source')->getAttribute('value'))->toBe('Appel de l’école');
});

test('des demandes déjà empilées : l’aperçu ne montre que la valeur qui paraîtra, et la préparation ferme les autres', function () {
    ($this->repere)('Portail bleu');
    $premiere = ($this->ouvertes)()->sole();
    ($this->empiler)('Portail vert');
    $derniere = ($this->empiler)('Portail rouge');
    ($this->ntanova)()->get(route('admin.catalogue.publier.voir', $this->site))->assertOk()
        ->assertSeeText('Portail rouge')->assertDontSeeText('Portail bleu')->assertDontSeeText('Portail vert');
    ($this->preparer)([$derniere->id])->assertSessionHasNoErrors();
    expect(($this->ouvertes)()->modelKeys())->toBe([$derniere->id])->and($premiere->refresh()->status)->toBe('remplacee')
        ->and(Activity::query()->where('event', 'remplacer')->count())->toBe(2);
    ($this->publier)(CampusPublicationProposal::sole())->assertSessionHasNoErrors();
    expect($this->site->refresh()->landmark)->toBe('Portail rouge');
});

test('revenir à une valeur déjà empilée plus tôt compte : c’est elle qui reste, et une seule', function () {
    ($this->repere)('Portail bleu');
    ($this->empiler)('Portail vert');
    ($this->repere)('Portail bleu');
    expect(($this->ouvertes)()->sole()->payload['apres']['landmark'])->toBe('Portail bleu')->and(CampusSectionProposal::count())->toBe(3);
});

test('le message du deuxième envoi ne cite que ce qui a changé, deux valeurs courtes au plus', function () {
    $lieu = ['city' => 'Brazzaville', 'district' => 'Moungali', 'neighbourhood' => 'Plateau', 'landmark' => 'Portail bleu, '.str_repeat('juste après le grand marché, ', 5)];
    ($this->ecrire)($lieu)->assertSessionHasNoErrors();
    ($this->ecrire)(['city' => 'Pointe-Noire', 'district' => 'Tié-Tié', 'neighbourhood' => '', 'landmark' => 'Portail vert'])->assertSessionHasNoErrors();
    expect(session('status'))->toEndWith('Cet envoi remplace la demande précédente. Ville avant : « Brazzaville » ; Arrondissement avant : « Moungali » ; et 2 autres.');
    ($this->ecrire)(['city' => 'Pointe-Noire', 'neighbourhood' => 'Centre', 'landmark' => $lieu['landmark']])->assertSessionHasNoErrors();
    expect(session('status'))->toEndWith('précédente. Quartier avant : vide ; Repère avant : « Portail vert ».');
    ($this->ecrire)(['city' => 'Pointe-Noire', 'landmark' => 'Portail rouge'])->assertSessionHasNoErrors();
    expect(preg_match('/Repère avant : « (Portail bleu.+…) »\.$/u', session('status'), $lu))->toBe(1)->and(mb_strlen($lu[1]))->toBeLessThanOrEqual(60);

    ($this->ecrire)(['observed_on' => $this->jour, 'equipements' => ['eau' => ['value' => 'present'], 'cantine' => ['value' => 'present']]], 'equipements')->assertSessionHasNoErrors();
    ($this->ecrire)(['observed_on' => $this->jour, 'equipements' => ['eau' => ['value' => 'absent']]], 'equipements')->assertSessionHasNoErrors();
    expect(session('status'))->toEndWith('précédente. Eau avant : « Présent ».');
});

test('une demande écrite par l’école n’est jamais remplacée', function () {
    $this->site->forceFill(['publication' => Publication::Publiee, 'public_number' => 700411, 'public_slug' => 'fleuve'])->save();
    $mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $ecole = app(ProposerRubrique::class)->enregistrer($mandat->user, $this->site->id, 'localisation', $mandat->id, ['city' => 'Brazzaville', 'landmark' => 'Portail de l’école']);
    ($this->ecran)()->assertDontSeeText('Le formulaire reprend cette demande');
    expect(($this->saisie)()['landmark'])->toBe('Portail gris');
    ($this->repere)('Portail bleu');
    ($this->repere)('Portail vert');
    expect($ecole->refresh()->status)->toBe('envoyee')->and($ecole->revision)->toBe(1)
        ->and(($this->ouvertes)()->map(fn (CampusSectionProposal $item): string => $item->payload['apres']['landmark'])->all())->toBe(['Portail de l’école', 'Portail vert']);
    // L'inverse non plus : l'école écrit sans fermer ce que NTanova lui a envoyé.
    app(ProposerRubrique::class)->enregistrer($mandat->user, $this->site->id, 'localisation', $mandat->id, ['city' => 'Brazzaville', 'landmark' => 'Autre portail']);
    expect(($this->ouvertes)())->toHaveCount(3);
});

test('l’école n’a qu’une version à confirmer, et l’écran prévient avant de remplacer celle qu’elle lit ou a confirmée', function () {
    $this->site->forceFill(['publication' => Publication::Publiee, 'public_number' => 700411, 'public_slug' => 'fleuve'])->save();
    $mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    ($this->repere)('Portail bleu');
    $premiere = ($this->ouvertes)()->sole();
    ($this->ecran)()->assertSeeText('L’école a déjà reçu une correction de cette rubrique')->assertSeeText('l’école n’aura que la nouvelle à confirmer');
    ($this->repere)('Portail vert');
    $seconde = ($this->ouvertes)()->sole();
    expect($seconde->status)->toBe('a_confirmer')->and(session('status'))->toStartWith(CampusSectionProposal::ENVOYEE);

    // Restée ouverte chez l'école, la première ne se confirme plus.
    $repondre = fn (CampusSectionProposal $item, int $revision): TestResponse => $this->actingAs($mandat->user)
        ->post(route('ecole.page.rubrique.agir', [$this->site->public_number, $item]), ['geste' => 'confirmer', 'revision' => $revision]);
    $repondre($premiere, 1)->assertSessionHasErrors('demande');
    expect($premiere->refresh()->status)->toBe('remplacee');
    $repondre($seconde, 1)->assertSessionHasNoErrors();

    ($this->ecran)()->assertSeeText('L’école a confirmé une correction de cette rubrique')->assertSeeText('l’école devra confirmer la nouvelle');
    // Renvoyée telle quelle, même avec une autre source, elle garde le oui de l'école.
    ($this->ecrire)(['source_reference' => 'Autre appel'] + ($this->saisie)())->assertSessionHasNoErrors();
    expect(($this->ouvertes)()->sole()->status)->toBe('confirmee');
    ($this->repere)('Portail rouge');
    expect(($this->ouvertes)()->sole()->status)->toBe('a_confirmer')->and($seconde->refresh()->status)->toBe('remplacee');
});

test('dans une page que l’école lit, l’écran dit qu’il faudra la préparer de nouveau', function () {
    SchoolMembership::factory()->directeurDuSite($this->site)->create();
    ($this->repere)('Portail bleu');
    ($this->preparer)([($this->ouvertes)()->sole()->id])->assertSessionHasNoErrors();
    ($this->ecran)()->assertDontSeeText('préparer la page de nouveau');
    ($this->ntanova)()->post(route('admin.catalogue.publier.envoyer', [$this->site, CampusPublicationProposal::sole()]), ['revision' => 1])->assertSessionHasNoErrors();
    ($this->ecran)()->assertSeeText('L’école a reçu la page avec cette demande')->assertSeeText('il faudra préparer la page de nouveau');
});

test('photos, références, admissions et actualités s’ajoutent toujours, une demande chacune', function () {
    Storage::fake('local');
    $deuxFois = function (string $rubrique, array $une, array $autre): void {
        foreach ([$une, $autre] as $champs) {
            app(ProposerRubrique::class)->enregistrer($this->fondateur, $this->site->id, $rubrique, null, $champs, $champs['fichier'] ?? null);
        }
        expect(($this->ouvertes)($rubrique))->toHaveCount(2, $rubrique);
    };
    $photo = fn (): array => ['kind' => 'gallery', 'droit' => 'ntanova', 'source' => 'Prise sur place', 'controle_personnes' => '1', 'fichier' => creerImageTest()];
    $deuxFois('photos', $photo(), $photo());
    $deuxFois('admissions', $a = ['school_year' => '2026-2027', 'where_to_apply' => 'Secrétariat', 'declared_on' => $this->jour], ['where_to_apply' => 'Portail'] + $a);
    $deuxFois('agrements', $r = ['kind' => 'agrement', 'reference' => 'Arrêté 12', 'evidence' => 'document_vu', 'source_label' => 'Ministère', 'issued_on' => '2026-01-05'], ['reference' => 'Arrêté 13'] + $r);
    $deuxFois('actualites', $n = ['kind' => 'information', 'title' => 'Rentrée', 'body' => 'Lundi.', 'published_on' => $this->jour,
        'accord_qui' => 'directeur', 'accord_canal' => 'appel', 'accord_le' => $this->jour, 'provided_by_school' => '1'], ['title' => 'Fête'] + $n);
    expect(CampusSectionProposal::query()->where('status', 'remplacee')->count())->toBe(0);
});

test('la demande d’un collègue est remplacée aussi, et son repère reste dans la suivante', function () {
    $collegue = agentInterne('administrateur');
    $sienne = app(ProposerRubrique::class)->enregistrer($collegue, $this->site->id, 'localisation', null, ['city' => 'Brazzaville', 'landmark' => 'Portail bleu']);
    app(SuivreRubrique::class)->agir($this->fondateur, $this->site->id, $sienne->id, null, ['geste' => 'approuver', 'revision' => 1]);
    ($this->ecrire)(['city' => 'Brazzaville', 'district' => 'Moungali', 'landmark' => 'Portail gris'])
        ->assertSessionHasErrors(['rubrique' => 'La page dit déjà cela, mais une demande attend avec autre chose. Pour y renoncer, demande à la personne qui l’a écrite de l’annuler.']);
    // Après ce refus, le formulaire rend ce qui a été écrit ; rouvert, il repart de la demande.
    ($this->ecran)();
    ($this->ecrire)(['neighbourhood' => 'Plateau'] + ($this->saisie)())->assertSessionHasNoErrors();
    expect(($this->ouvertes)()->sole())->author_id->toBe($this->fondateur->id)->status->toBe('envoyee')
        ->and(($this->ouvertes)()->sole()->payload['apres']['landmark'])->toBe('Portail bleu')->and($sienne->refresh()->status)->toBe('remplacee');
});

test('une correction arrivée après la préparation se dit avant le bouton, sans empêcher de publier', function () {
    ($this->repere)('Portail bleu');
    ($this->preparer)([($this->ouvertes)()->sole()->id])->assertSessionHasNoErrors();
    $voir = fn (): TestResponse => ($this->ntanova)()->get(route('admin.catalogue.publier.voir', $this->site))->assertOk();
    $voir()->assertDontSeeText('arrivée après ta préparation');

    app(ProposerRubrique::class)->enregistrer($this->fondateur, $this->site->id, 'identite', null, ['name' => 'École fictive du Fleuve', 'acronym' => 'EFF', 'kind' => 'privee', 'touche_commun' => '1']);
    $ecran = $voir()->assertSeeTextInOrder(['Cette correction est arrivée après ta préparation : elle ne paraîtra pas.', 'prépare la page de nouveau', 'Identité', 'EFF', 'J’ai relu']);
    $page = HTMLDocument::createFromString($ecran->getContent(), LIBXML_NOERROR);
    expect($page->querySelector('details#preparation')->hasAttribute('open'))->toBeTrue()
        ->and($page->querySelector('a[href="#preparation"]'))->not->toBeNull();

    // Rien ne bloque : la page paraît sans elle, et la correction reste à traiter.
    ($this->publier)(CampusPublicationProposal::sole())->assertSessionHasNoErrors();
    expect($this->site->refresh()->publication)->toBe(Publication::Publiee)->and($this->site->institution->refresh()->acronym)->toBeNull()
        ->and(($this->ouvertes)('identite'))->toHaveCount(1);
});

test('ce qui est laissé de côté en préparant ne passe pas pour une correction arrivée après', function () {
    ($this->repere)('Portail bleu');
    ($this->preparer)([])->assertSessionHasNoErrors();
    ($this->ntanova)()->get(route('admin.catalogue.publier.voir', $this->site))->assertOk()->assertSeeText('Laissé de côté')->assertDontSeeText('arrivée après ta préparation');
});
