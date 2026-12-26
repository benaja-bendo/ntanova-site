<?php

use App\Actions\Ecoles\RapprocherReleve;
use App\Actions\Ecoles\RecevoirSignalement;
use App\Actions\Relais\SuiviReleves;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\Publication;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusMedia;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\Institution;
use App\Models\ProgramProposal;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23 09:00', 'Africa/Brazzaville'));
    Role::Relais->preparer();
    $this->relais = User::factory()->create();
    $this->relais->assignRole('relais');
    $this->agent = agentInterne('fondateur');
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));
});

/** @param array<string,mixed> $champs */
function releverLauriers(User $relais, array $champs = []): SchoolReport
{
    return app(RecevoirSignalement::class)->terrain($relais, $relais->id, $champs + [
        'id' => (string) Str::uuid(), 'type' => 'releve', 'prisLe' => '2026-12-22T10:20:00+01:00',
        'nomEnseigne' => 'École primaire Les Lauriers', 'sigle' => 'EPL', 'typeEcole' => 'privee',
        'niveaux' => ['maternelle', 'primaire'], 'repere' => 'Portail vert, en face de la pharmacie du rond-point.',
        'position' => ['latitude' => -4.8169, 'longitude' => 11.8954], 'precisionM' => 6, 'numeroEnseigne' => '242060000010',
        'direction' => 'vue', 'formationsVues' => [], 'vusSurPlace' => ['eau', 'electricite'], 'cloture' => 'non',
    ]);
}

/** Ce que le navigateur enverrait si personne ne touchait au formulaire.
 * @return array<string,mixed>
 */
function envoiTelQuel(TestResponse $page, string $formulaire): array
{
    $paires = [];
    foreach (HTMLDocument::createFromString($page->assertOk()->getContent(), LIBXML_NOERROR)->querySelectorAll($formulaire.' [name]') as $champ) {
        if ($champ->localName === 'button' || (in_array($champ->getAttribute('type'), ['checkbox', 'radio'], true) && ! $champ->hasAttribute('checked'))) {
            continue;
        }
        $valeur = match ($champ->localName) {
            'textarea' => $champ->textContent,
            'select' => ($champ->querySelector('option[selected]') ?? $champ->querySelector('option'))->getAttribute('value'),
            default => $champ->getAttribute('value') ?? 'on',
        };
        $paires[] = urlencode($champ->getAttribute('name')).'='.urlencode($valeur);
    }
    parse_str(implode('&', $paires), $champs);

    return $champs;
}

/** Une école en ligne, dont la fiche a été remplie avant le passage du relais.
 * @param  array<string,mixed>  $champs
 * @param  list<string>  $cycles
 */
function lauriersEnLigne(array $champs = [], array $cycles = ['primaire']): Campus
{
    $site = Campus::factory()->publiee()->for(Institution::factory()->create(['name' => 'École primaire Les Lauriers', 'kind' => 'privee']))->create();
    $site->forceFill($champs + ['city' => 'Pointe-Noire', 'district' => 'Tié-Tié', 'public_number' => 640001, 'public_slug' => 'les-lauriers',
        'latitude' => -4.8169, 'longitude' => 11.8954, 'position_source' => 'relais', 'landmark' => 'Près du marché'])->save();
    foreach ($cycles as $cycle) {
        CampusCycle::factory()->for($site)->create(['cycle' => $cycle]);
    }

    return $site->refresh();
}

test('depuis un relevé complet, la fiche se crée, se publie et se lit sans rien ressaisir', function () {
    $releve = releverLauriers($this->relais);
    $page = $this->get(route('admin.signalements.examiner', $releve));
    $page->assertSeeText('Maternelle, Primaire')->assertSeeText('+242 06 000 00 10')->assertSeeText('à 6 m près');
    $champs = envoiTelQuel($page, '#fiche');
    expect($champs)->toMatchArray([
        'nom' => 'École primaire Les Lauriers', 'type' => 'privee', 'sigle' => 'EPL', 'repere' => 'Portail vert, en face de la pharmacie du rond-point.',
        'latitude' => '-4.8169', 'longitude' => '11.8954', 'visite' => '2026-12-22', 'cycles' => ['maternelle', 'primaire'],
    ])->and($champs['equipements'])->toEqualCanonicalizing(['eau', 'electricite', 'cloture']);
    $this->post(route('admin.signalements.decider', $releve), ['geste' => 'creer', 'ville' => 'Pointe-Noire', 'compare' => '1'] + $champs)
        ->assertSessionHasNoErrors()->assertRedirect(route('admin.signalements.index'));

    $site = Campus::sole();
    expect($site->publication)->toBe(Publication::Brouillon)->and($site->position_source)->toBe('relais')
        ->and($site->surveyed_at->toIso8601String())->toBe('2026-12-22T09:20:00+00:00')
        ->and($releve->refresh()->campus_id)->toBe($site->id);
    $this->get(route('admin.signalements.index'))->assertSee(route('admin.catalogue.publier.voir', $site));

    // La première publication montre ce qui est déjà là et ne redemande rien de relevé.
    $page = $this->get(route('admin.catalogue.publier.voir', $site));
    $page->assertSeeText('Portail vert, en face de la pharmacie du rond-point.')->assertSeeText('Maternelle, Primaire')->assertSeeText('-4.8169, 11.8954');
    $champs = envoiTelQuel($page, '#preparer');
    expect($champs)->toMatchArray(['source_origin' => 'relais', 'source_label' => 'Relevé sur place du 22 décembre 2026', 'source_date' => '2026-12-22']);
    $this->post(route('admin.catalogue.publier.preparer', $site), $champs)->assertSessionHasNoErrors();
    $candidat = CampusPublicationProposal::sole();
    // Avant de publier, tout ce que la page dira se lit au même endroit que le bouton.
    $aPublier = HTMLDocument::createFromString($this->get(route('admin.catalogue.publier.voir', $site))->getContent(), LIBXML_NOERROR)->querySelector('#publier');
    expect($aPublier->textContent)->toContain('EPL', 'Maternelle, Primaire', 'Portail vert, en face de la pharmacie du rond-point.', '22 décembre 2026', '-4.8169, 11.8954', 'Électricité')
        ->and($aPublier->querySelector('form button')->textContent)->toBe('Publier cette page');
    $this->post(route('admin.catalogue.publier.decider', [$site, $candidat]), ['revision' => $candidat->revision, 'confirmer' => '1', 'mode_fondateur' => '1'])
        ->assertSessionHasNoErrors();

    auth()->logout();
    $fiche = $this->get($site->refresh()->adressePublique().'/')->assertOk()
        ->assertSeeTextInOrder(['Vue sur place', 'le 22 décembre 2026'])->assertDontSeeText('sans visite sur place')
        ->assertSeeText('Position relevée sur place le 22 décembre 2026')->assertSeeText('EPL')
        ->assertSeeText('Portail vert, en face de la pharmacie du rond-point.')->assertSeeText('Électricité');
    foreach (['242060000010', '060000010', '06 000 00 10'] as $numero) {
        $fiche->assertDontSee($numero);
    }
    $this->getJson('/carte/ecoles.geojson?q=Lauriers')->assertOk()->assertDontSee('060000010')
        ->assertJsonPath('features.0.geometry.coordinates', [11.8954, -4.8169]);
});

test('la ville vient de l’école connue la plus proche, l’arrondissement reste à vérifier', function () {
    Campus::factory()->publiee()->create(['label' => 'Voisine'])->forceFill(['city' => 'Pointe-Noire', 'district' => 'Loandjili', 'latitude' => -4.8249, 'longitude' => 11.8954])->save();
    $page = $this->get(route('admin.signalements.examiner', releverLauriers($this->relais)));
    $page->assertSeeText('Loandjili')->assertSeeText('à 890 m');
    expect(envoiTelQuel($page, '#fiche'))->toMatchArray(['ville' => 'Pointe-Noire', 'quartier' => '']);

    // Trop loin, elle ne dit plus rien de la ville.
    $loin = releverLauriers($this->relais, ['position' => ['latitude' => -4.2, 'longitude' => 15.2]]);
    expect(envoiTelQuel($this->get(route('admin.signalements.examiner', $loin)), '#fiche')['ville'])->toBe('');
});

test('ce qui est corrigé avant la création est enregistré à la place du relevé', function () {
    $releve = releverLauriers($this->relais);
    $url = route('admin.signalements.decider', $releve);
    $envoi = ['geste' => 'creer', 'ville' => 'Pointe-Noire', 'compare' => '1'] + envoiTelQuel($this->get(route('admin.signalements.examiner', $releve)), '#fiche');
    foreach ([
        'repere' => str_repeat('a', 251), 'latitude' => '48.85', 'longitude' => '', 'visite' => '2026-12-24', 'sigle' => str_repeat('A', 25), 'cycles' => ['fac'], 'equipements' => ['piscine'],
    ] as $champ => $valeur) {
        $this->post($url, [$champ => $valeur] + $envoi)->assertSessionHasErrors();
    }
    expect(Campus::count())->toBe(0)->and($releve->refresh()->status)->toBe('soumis');
    // Après un refus, l'écran s'ouvre sur le champ à corriger et la comparaison déjà faite reste cochée.
    $refus = HTMLDocument::createFromString($this->from(route('admin.signalements.examiner', $releve))->followingRedirects()->post($url, ['longitude' => ''] + $envoi)->getContent(), LIBXML_NOERROR);
    expect($refus->querySelector('#fiche-longitude + [autofocus]')?->textContent)->toBe('Renseigne à la fois la latitude et la longitude, ou laisse les deux vides.')
        ->and($refus->querySelector('#fiche [name="compare"]')->hasAttribute('checked'))->toBeTrue();

    $this->post($url, ['latitude' => '-4.8170', 'visite' => '2026-12-21', 'cycles' => ['primaire'], 'equipements' => ['eau', 'cantine'], 'sigle' => '', 'repere' => ' Portail   bleu '] + $envoi)
        ->assertSessionHasNoErrors();
    $site = Campus::sole();
    expect($site->position_source)->toBe('carte_en_ligne')->and($site->latitude)->toBe(-4.817)
        ->and($site->surveyed_at->timezone('Africa/Brazzaville')->toDateString())->toBe('2026-12-21')
        ->and($site->landmark)->toBe('Portail bleu')->and($site->institution->acronym)->toBeNull()
        ->and($site->cycles()->pluck('cycle')->all())->toBe(['primaire'])
        // La cantine n'a pas été vue par le relais : elle ne peut pas être dite « vue sur place ».
        ->and(array_column($site->facts, 'source', 'key'))->toBe(['eau' => 'terrain']);
});

test('un site de plus reçoit le relevé sans changer l’établissement déjà en ligne', function () {
    $ailleurs = lauriersEnLigne(['label' => 'Centre']);
    $releve = releverLauriers($this->relais, ['reponseDoublon' => 'autre_site', 'autreSiteDe' => $ailleurs->institution_id]);
    $page = $this->get(route('admin.signalements.examiner', $releve));
    $champs = envoiTelQuel($page, '#fiche');
    expect($champs)->toMatchArray(['ecole' => $ailleurs->institution_id, 'sigle' => 'EPL', 'visite' => '2026-12-22'])->not->toHaveKey('nom');
    // Relevé à la même position que le site connu : l'agent répond avant l'ajout.
    $page->assertSeeText('Non, c’est bien un nouveau lieu');
    $this->post(route('admin.signalements.decider', $releve), ['geste' => 'ajouter', 'libelle' => 'Rond-point', 'ville' => 'Pointe-Noire', 'reponse' => 'autre', 'raison' => 'Deux portails voisins'] + $champs)
        ->assertSessionHasNoErrors();
    $site = Campus::query()->whereKeyNot($ailleurs->id)->sole();
    expect($site->institution_id)->toBe($ailleurs->institution_id)->and($site->landmark)->toBe('Portail vert, en face de la pharmacie du rond-point.')
        ->and($site->surveyed_at)->not->toBeNull()->and($site->cycles()->count())->toBe(2)
        // Le sigle paraîtrait tout de suite sur l'autre page : il attend une relecture.
        ->and($site->institution->acronym)->toBeNull()
        ->and(CampusSectionProposal::sole()->only(['campus_id', 'section', 'status']))->toBe(['campus_id' => $site->id, 'section' => 'identite', 'status' => 'envoyee']);
});

test('au rattachement, rien ne remplace la fiche sans choix et chaque remplacement attend une relecture', function () {
    $site = lauriersEnLigne([
        'landmark' => 'Portail bleu, derrière l’église', 'teaching_languages' => ['fr'], 'languages_source' => 'ecole', 'languages_declared_on' => '2026-11-03',
        'shifts' => ['matin'], 'shifts_source' => 'ecole', 'shifts_declared_on' => '2026-11-03', 'surveyed_at' => '2026-03-04 10:00:00',
        'facts' => [['key' => 'eau', 'label' => 'Eau', 'value' => 'absent', 'source' => 'ecole', 'observed_on' => '2026-11-03', 'note' => null],
            ['key' => 'cantine', 'label' => 'Cantine', 'value' => 'present', 'source' => 'ecole', 'observed_on' => '2026-11-03', 'note' => null]],
    ]);
    $releve = releverLauriers($this->relais, ['reponseDoublon' => 'la_meme', 'doublonDe' => $site->id]);
    $page = $this->get(route('admin.signalements.examiner', $releve));
    $page->assertSeeText('Portail bleu, derrière l’église')->assertSeeText('Portail vert, en face de la pharmacie du rond-point.')->assertSeeText('Garder')->assertSeeText('Remplacer');
    $champs = envoiTelQuel($page, '#fiche');
    // Ce que la fiche dit déjà se garde ; ce qu'elle ne dit pas et une visite plus récente se proposent.
    expect($champs)->toMatchArray(['site' => $site->id])->and($champs['choix'])->toEqual([
        'sigle' => 'remplacer', 'repere' => 'garder', 'visite' => 'remplacer', 'niveau_maternelle' => 'remplacer',
        'equipement_eau' => 'garder', 'equipement_electricite' => 'remplacer', 'equipement_cloture' => 'remplacer',
    ]);

    $avant = $this->get($site->adressePublique().'/')->getContent();
    $champs['choix'] = ['repere' => 'remplacer', 'equipement_eau' => 'remplacer'] + $champs['choix'];
    $this->post(route('admin.signalements.decider', $releve), ['geste' => 'rattacher', 'compare' => '1'] + $champs)
        ->assertSessionHasNoErrors()->assertRedirect(route('admin.signalements.index'));
    app(ProposerRubrique::class)->enregistrer($this->agent, Campus::factory()->publiee()->create()->id, 'localisation', null, ['city' => 'Dolisie', 'landmark' => 'Repère d’une autre école']);
    $suite = HTMLDocument::createFromString($this->get(route('admin.signalements.index'))->assertSeeText('Relevé rattaché')->getContent(), LIBXML_NOERROR)->querySelector('main .action');
    expect($suite->textContent)->toBe('Relire les changements proposés');
    $this->get($suite->getAttribute('href'))->assertOk()->assertSeeText('Portail vert, en face de la pharmacie du rond-point.')->assertDontSeeText('Repère d’une autre école');
    expect($releve->refresh()->campus_id)->toBe($site->id)
        ->and($this->get($site->adressePublique().'/')->getContent())->toBe($avant)
        ->and($site->refresh()->landmark)->toBe('Portail bleu, derrière l’église');
    $demandes = CampusSectionProposal::query()->where('campus_id', $site->id)->get()->keyBy('section');
    expect($demandes->keys()->all())->toEqualCanonicalizing(['identite', 'localisation', 'enseignement', 'equipements'])
        ->and($demandes->every(fn ($d) => $d->evidence['provenance']['source_label'] === 'Relevé sur place du 22 décembre 2026'))->toBeTrue();
    $this->get(route('admin.rubriques.site', [$site, 'localisation']))->assertOk()
        ->assertSeeText('Portail bleu, derrière l’église')->assertSeeText('22 décembre 2026')->assertDontSeeText('Ne figurera plus');

    foreach ($demandes as $demande) {
        app(PublierRubrique::class)->publierParFondateur($this->agent, $site->id, $demande->id, 1, 'Relevé vérifié');
    }
    $site->refresh();
    $faits = collect($site->facts)->keyBy('key');
    expect($site->landmark)->toBe('Portail vert, en face de la pharmacie du rond-point.')->and($site->city)->toBe('Pointe-Noire')
        ->and($site->surveyed_at->toDateString())->toBe('2026-12-22')->and($site->position_source)->toBe('relais')
        ->and($site->cycles()->actifs()->pluck('cycle')->all())->toEqualCanonicalizing(['maternelle', 'primaire'])
        ->and($faits['eau']['source'])->toBe('terrain')->and($faits['cantine']['source'])->toBe('ecole')->and($faits['cloture']['value'])->toBe('absent')
        // Ce que l'école a déclaré elle-même n'est ni effacé ni redaté.
        ->and($site->only(['teaching_languages', 'languages_source', 'languages_declared_on', 'shifts', 'shifts_source']))
        ->toBe(['teaching_languages' => ['fr'], 'languages_source' => 'ecole', 'languages_declared_on' => '2026-11-03', 'shifts' => ['matin'], 'shifts_source' => 'ecole']);
    $this->get($site->adressePublique().'/')->assertSeeTextInOrder(['Vue sur place', 'le 22 décembre 2026'])->assertDontSee('060000010');
});

test('une fiche changée pendant la comparaison se relit avant d’être rattachée', function () {
    $site = lauriersEnLigne();
    $releve = releverLauriers($this->relais);
    $champs = envoiTelQuel($this->get(route('admin.signalements.examiner', [$releve, 'site' => $site->id])), '#fiche');
    $site->forceFill(['landmark' => 'Portail rouge'])->save();
    $this->post(route('admin.signalements.decider', $releve), ['geste' => 'rattacher', 'compare' => '1'] + $champs)->assertSessionHasErrors('version_fiche');
    expect($releve->refresh()->status)->toBe('soumis')->and(CampusSectionProposal::count())->toBe(0);
});

test('une demande de NTanova en attente se lit à côté du relevé, qui ne la remplace jamais sans choix', function () {
    $site = lauriersEnLigne(['landmark' => null, 'surveyed_at' => '2026-12-22 09:20:00'], ['maternelle', 'primaire']);
    $site->institution->update(['kind' => 'publique']);
    $proposer = fn (string $rubrique, array $champs): CampusSectionProposal => app(ProposerRubrique::class)->enregistrer($this->agent, $site->id, $rubrique, null, $champs);
    $releve = releverLauriers($this->relais, ['repere' => 'Portail vert']);
    $lire = fn (): TestResponse => $this->get(route('admin.signalements.examiner', [$releve, 'site' => $site->id]))->assertOk();
    $rattacher = fn (array $champs): TestResponse => $this->post(route('admin.signalements.decider', $releve), ['geste' => 'rattacher', 'compare' => '1'] + $champs);
    $ouverte = $lire()->assertDontSeeText('Une demande attend déjà');
    expect(envoiTelQuel($ouverte, '#fiche')['choix'])->toMatchArray(['repere' => 'remplacer', 'sigle' => 'remplacer', 'equipement_eau' => 'remplacer']);

    // Arrivée entre l'affichage et l'envoi : la personne relit, et rien ne part.
    $attente = $proposer('localisation', ['city' => 'Pointe-Noire', 'landmark' => 'Portail bleu']);
    $rattacher(envoiTelQuel($ouverte, '#fiche'))->assertSessionHasErrors('version_fiche');
    expect($releve->refresh()->status)->toBe('soumis')->and($attente->refresh()->status)->toBe('envoyee');

    // La session de test ne rend pas l'erreur : sans elle, l'écran reprendrait les anciens choix.
    session()->forget('_old_input');
    $proposer('identite', ['name' => 'École primaire Les Lauriers', 'kind' => 'privee', 'acronym' => 'EPL']);
    $proposer('equipements', ['observed_on' => '2026-12-22', 'equipements' => ['eau' => ['value' => 'absent']]]);
    $page = $lire()->assertSeeText('Une demande attend déjà et dit : « Portail bleu ». « Remplacer » prendra sa place.')
        ->assertSeeText('Une demande attend déjà et dit : « Absent ». « Remplacer » prendra sa place.')
        ->assertSeeText('Une demande attend déjà et dit la même chose : tu peux garder.')->assertDontSeeText('dit : « Privé');
    $champs = envoiTelQuel($page, '#fiche');
    // L'électricité n'a pas de demande : elle se propose comme avant.
    expect($champs['choix'])->toEqual(['type' => 'garder', 'sigle' => 'garder', 'repere' => 'garder', 'equipement_eau' => 'garder', 'equipement_electricite' => 'remplacer', 'equipement_cloture' => 'remplacer']);
    $rattacher($champs)->assertSessionHasNoErrors();
    $eau = CampusSectionProposal::query()->aSuivre()->where('section', 'equipements')->sole()->payload['apres']['facts'];
    expect($attente->refresh()->status)->toBe('envoyee')->and(collect($eau)->firstWhere('key', 'eau')['value'])->toBe('absent');
});

test('la correction d’un relevé déjà rattaché propose ce qui a changé et garde la date de la visite', function () {
    $premier = releverLauriers($this->relais);
    $site = lauriersEnLigne(['landmark' => 'Portail vert, en face de la pharmacie du rond-point.', 'surveyed_at' => '2026-12-22 09:20:00'], ['maternelle', 'primaire']);
    $site->institution->update(['acronym' => 'EPL']);
    $premier->forceFill(['status' => 'rattache', 'campus_id' => $site->id])->save();
    // Le téléphone ne renvoie ni la position, ni le sigle, ni les équipements d'une fiche corrigée.
    $correction = releverLauriers($this->relais, ['type' => 'correction', 'corrigeReleveId' => $premier->request_id, 'prisLe' => '2026-12-23T08:00:00+01:00',
        'niveaux' => ['primaire', 'college'], 'repere' => 'Portail vert, à gauche de la pharmacie.', 'position' => null, 'precisionM' => null, 'sigle' => null, 'vusSurPlace' => [], 'cloture' => null]);
    $page = $this->get(route('admin.signalements.examiner', $correction));
    $page->assertSee(route('admin.signalements.examiner', $premier))->assertSeeText('-4.8169, 11.8954')->assertSeeText('22 décembre 2026');
    $champs = envoiTelQuel($page, '#fiche');
    expect($champs)->toMatchArray(['site' => $site->id])->and($champs['choix'])->toEqual([
        'repere' => 'remplacer', 'niveau_maternelle' => 'remplacer', 'niveau_college' => 'remplacer',
        'equipement_eau' => 'remplacer', 'equipement_electricite' => 'remplacer', 'equipement_cloture' => 'remplacer',
    ]);

    // Depuis, l'école a écrit elle-même son repère : la correction ne le remplace plus d'office.
    $site->forceFill(['landmark' => 'Portail vert, après la pharmacie'])->save();
    expect(envoiTelQuel($this->get(route('admin.signalements.examiner', $correction)), '#fiche')['choix']['repere'])->toBe('garder');
});

test('une école qui a un compte garde ce qu’elle a confirmé et reçoit les changements du relevé', function () {
    $site = lauriersEnLigne();
    $releve = releverLauriers($this->relais, ['reponseDoublon' => 'la_meme', 'doublonDe' => $site->id]);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    $repere = app(ProposerRubrique::class)->enregistrer($this->agent, $site->id, 'localisation', null,
        ['city' => 'Pointe-Noire', 'landmark' => 'Portail vert, près du puits', 'source_reference' => 'Appel de la directrice']);
    app(SuivreRubrique::class)->agir($mandat->user, $site->id, $repere->id, $mandat->id, ['geste' => 'confirmer', 'revision' => 1]);
    app(PublierRubrique::class)->handle($this->agent, $site->id, $repere->id, 2);

    $page = $this->get(route('admin.signalements.examiner', $releve))->assertSeeText('chaque changement retenu lui sera envoyé')
        ->assertSeeText('L’école a confirmé cette rubrique, en ligne depuis le 23 décembre 2026.');
    $champs = envoiTelQuel($page, '#fiche');
    expect($champs['choix']['repere'])->toBe('garder');
    $this->post(route('admin.signalements.decider', $releve), ['geste' => 'rattacher', 'compare' => '1'] + $champs)->assertSessionHasNoErrors()
        ->assertSessionHas('suite.0', 'Voir les changements envoyés à l’école');
    $demandes = CampusSectionProposal::query()->where('campus_id', $site->id)->whereKeyNot($repere->id)->get();
    expect($demandes->pluck('status')->unique()->all())->toBe(['a_confirmer'])->and($site->refresh()->landmark)->toBe('Portail vert, près du puits');
    $this->get(route('admin.rubriques.index', ['statut' => 'ecole']))->assertOk()->assertSeeText('Gardé en privé : Relevé sur place du 22 décembre 2026')
        ->assertDontSee(RapprocherReleve::reference($releve));
});

test('les formations vues attendent une réponse de l’école et les photos restent privées', function () {
    $releve = releverLauriers($this->relais, ['niveaux' => ['superieur'], 'formationsVues' => [
        ['cycle' => 'superieur', 'titre' => 'BTS Gestion', 'domaine' => 'gestion', 'serie' => null, 'diplome' => 'bts', 'rythmes' => ['soir']],
        ['cycle' => 'superieur', 'titre' => 'Licence Droit', 'domaine' => 'droit', 'serie' => null, 'diplome' => 'licence', 'rythmes' => []],
    ]]);
    $releve->photos()->forceCreate(['role' => 'signboard', 'path' => 'releves/enseigne.webp', 'mime' => 'image/webp', 'size' => 10,
        'width' => 1200, 'height' => 800, 'taken_at' => '2026-12-22T10:20:00+01:00', 'subjects' => [], 'sha256' => str_repeat('a', 64)]);
    $champs = envoiTelQuel($this->get(route('admin.signalements.examiner', $releve))->assertSeeText('BTS Gestion · Le soir'), '#fiche');
    $this->post(route('admin.signalements.decider', $releve), ['geste' => 'creer', 'ville' => 'Pointe-Noire', 'compare' => '1'] + $champs)->assertSessionHasNoErrors();
    $question = ProgramProposal::sole();
    expect($question->only(['status', 'missing', 'operation']))->toBe(['status' => 'preparee', 'missing' => 'offre', 'operation' => 'creer'])
        ->and($question->evidence['question'])->toContain('BTS Gestion', 'Licence Droit')->and(CampusMedia::count())->toBe(0);
    $site = Campus::sole();
    $this->get(route('admin.formations.site', $site))->assertOk()->assertSeeText('Licence Droit');
    $this->get(route('admin.catalogue.publier.voir', $site))->assertOk()->assertSeeText('Le numéro lu sur l’enseigne reste privé');

    // Un second relevé garde ses formations avec lui, sans ouvrir une deuxième question pour le même site.
    $second = releverLauriers($this->relais, ['doublonDe' => $site->id, 'formationsVues' => [['cycle' => 'superieur', 'titre' => 'Master Droit']]]);
    $champs = envoiTelQuel($this->get(route('admin.signalements.examiner', $second)), '#fiche');
    $this->post(route('admin.signalements.decider', $second), ['geste' => 'rattacher', 'compare' => '1'] + $champs)->assertSessionHasNoErrors();
    expect(ProgramProposal::count())->toBe(1)->and($second->refresh()->campus_id)->toBe($site->id);
});

test('la photo du relevé se propose à une page sans photo, sans rien de coché, et le relais ne la voit retenue qu’une fois en ligne', function () {
    Storage::fake('local');
    config(['espaces.disque' => 'local']);
    $site = lauriersEnLigne();
    $photographier = function () use ($site): SchoolReport {
        $releve = releverLauriers($this->relais, ['reponseDoublon' => 'la_meme', 'doublonDe' => $site->id]);
        foreach (['signboard', 'enrollment_poster'] as $role) {
            Storage::disk('local')->put('releves/'.$role.$releve->id, $octets = file_get_contents(creerImageTest()->getPathname()));
            $releve->photos()->forceCreate(['role' => $role, 'path' => 'releves/'.$role.$releve->id, 'mime' => 'image/png', 'size' => strlen($octets),
                'width' => 640, 'height' => 480, 'taken_at' => '2026-12-22T10:20:00+01:00', 'subjects' => [], 'sha256' => hash('sha256', $octets)]);
        }

        return $releve;
    };
    $releve = $photographier();
    [$enseigne, $affiche] = [$releve->photos()->where('role', 'signboard')->sole(), $releve->photos()->where('role', 'enrollment_poster')->sole()];
    $page = $this->get(route('admin.signalements.examiner', $releve))->assertOk()->assertSeeText('La page n’a pas de photo.')->assertSeeText('Aucune pour l’instant')
        ->assertSee('name="photo" value="'.$enseigne->id.'"', false)->assertDontSee('name="photo" value="'.$affiche->id.'"', false);
    $champs = envoiTelQuel($page, '#fiche');
    expect($champs)->not->toHaveKeys(['photo', 'controle_personnes']);
    $decider = fn (array $choix) => $this->from(route('admin.signalements.examiner', $releve))
        ->post(route('admin.signalements.decider', $releve), $choix + ['geste' => 'rattacher', 'compare' => '1'] + $champs);

    // Une affiche porte des prix ; une photo sans contrôle des personnes ne part pas. Rien n'est décidé à moitié.
    $decider(['photo' => $affiche->id, 'controle_personnes' => '1'])->assertSessionHasErrors('photo');
    $decider(['photo' => $enseigne->id])->assertSessionHasErrors(['photo' => 'Il manque la confirmation : aucun enfant ni personne reconnaissable n’apparaît, et la photo est autorisée.']);
    expect($releve->refresh()->status)->toBe('soumis')->and(CampusSectionProposal::count())->toBe(0);

    $decider(['photo' => $enseigne->id, 'controle_personnes' => '1'])->assertSessionHasNoErrors();
    $demande = CampusSectionProposal::query()->where('section', 'photos')->sole();
    expect($demande->only(['status', 'operation']))->toBe(['status' => 'envoyee', 'operation' => 'enregistrer'])
        ->and($demande->evidence)->toMatchArray(['photo_releve' => $enseigne->id, 'source' => 'Relevé sur place du 22 décembre 2026'])
        ->and($demande->payload['apres']['kind'])->toBe('cover')->and(CampusMedia::count())->toBe(0);
    $suivi = fn (): array => collect(app(SuiviReleves::class)->lire($this->relais))->firstWhere('id', $releve->request_id);
    expect($suivi()['photosSurLaPage'])->toBe([])->and($suivi()['photos'])->toHaveCount(2);

    // Un autre relevé arrive pendant ce temps : la photo en attente se dit, et rien ne se propose deux fois.
    $this->get(route('admin.signalements.examiner', $photographier()))->assertSeeText('Une photo attend déjà d’être relue.')->assertDontSee('name="photo"', false);
    app(PublierRubrique::class)->publierParFondateur($this->agent, $site->id, $demande->id, 1, 'Photo vérifiée');
    expect($suivi()['photosSurLaPage'])->toBe(['signboard']);
    $this->get(route('admin.signalements.examiner', $photographier()))->assertSeeText('La page a déjà une photo.')->assertDontSee('name="photo"', false);
});

test('un relevé incomplet s’ouvre et dit ce qui manque', function (array $preuve) {
    $releve = SchoolReport::factory()->create(['origin' => 'relais', 'evidence' => $preuve]);
    $page = $this->get(route('admin.signalements.examiner', $releve))->assertOk()->assertSeeText('Non relevé');
    expect(envoiTelQuel($page, '#fiche'))->toMatchArray(['latitude' => '', 'visite' => ''])->not->toHaveKey('cycles');
})->with([
    'vide' => [[]],
    'valeurs inattendues' => [['type' => 'autre', 'prisLe' => 'hier peut-être', 'niveaux' => ['fac', ['primaire']], 'position' => ['latitude' => 3], 'vusSurPlace' => [['eau'], 'autre'],
        'formationsVues' => ['BTS', ['titre' => ['x'], 'diplome' => ['bts']]], 'numeroEnseigne' => 'illisible', 'cloture' => 'peut-être']],
]);
