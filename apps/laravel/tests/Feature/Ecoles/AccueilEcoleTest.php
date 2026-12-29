<?php

use App\Http\Controllers\Ecole\EspaceController;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../Admin/demandes.php';

/* L'accueil d'une école : un seul geste en premier, choisi selon ce qui attend et selon le droit de la personne. */

beforeEach(function () {
    $this->travelTo(now('Africa/Brazzaville')->setTime(10, 0));
    $this->site = Campus::factory()->publiee()->create(['public_number' => 700510, 'public_slug' => 'fleuve', 'label' => 'Rive', 'city' => 'Brazzaville', 'landmark' => 'Portail vert']);
    $this->site->institution->update(['name' => 'École fictive du Fleuve']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->page = SchoolMembership::factory()->gestionnaire($this->site)->create();

    // Une demande de l'école vient de sa direction ; ce que NTanova prépare n'a pas d'auteur chez elle.
    $this->rubrique = function (string $etat, array $champs = []): CampusSectionProposal {
        if ($etat === 'a_confirmer') {
            $lieu = array_fill_keys(['city', 'district', 'neighbourhood', 'address', 'latitude', 'longitude'], null);

            return rubriqueATraiter($etat, $champs + ['site' => $this->site, 'section' => 'localisation', 'payload' => ['avant' => $lieu + ['landmark' => 'Portail vert'], 'apres' => $lieu + ['landmark' => 'Portail bleu']]]);
        }
        $item = (new CampusSectionProposal)->forceFill($champs + ['campus_id' => $this->site->id, 'institution_id' => $this->site->institution_id, 'base_version' => 0,
            'status' => $etat, 'author_id' => $this->direction->user_id, 'membership_id' => $this->direction->id, 'membership_revision' => 1, 'confirmed_by' => $this->direction->user_id, 'operation' => 'enregistrer',
            'payload' => ['avant' => null, 'apres' => ['observed_on' => '2026-12-20']]] + decisionsPour($etat));
        $item->save();

        return $item;
    };
    $this->question = fn (?Campus $site = null, array $champs = []): SchoolEnquiry => SchoolEnquiry::factory()->pourSite($site ?? $this->site)->create($champs + ['user_id' => User::factory()]);
    $this->accord = fn (string $section, array $champs = []): PublicationAgreement => PublicationAgreement::factory()->create($champs + ['campus_id' => $this->site->id, 'membership_id' => $this->direction->id, 'section' => $section]);
    // Un cas par sorte de geste, du dernier au premier dans l'ordre retenu.
    $this->cas = [
        'refus' => fn () => ($this->rubrique)('refusee', ['section' => 'equipements', 'decided_at' => now(), 'dialogue' => [['geste' => 'refuser', 'texte' => 'La photo est floue.', 'le' => '2026-12-20']]]),
        'question' => fn () => ($this->question)(),
        'precision' => fn () => ($this->rubrique)('precision', ['section' => 'admissions', 'dialogue' => [['geste' => 'preciser', 'texte' => 'Quelle année scolaire ?', 'le' => '2026-12-20']]]),
        'correction' => fn () => ($this->rubrique)('a_confirmer'),
    ];
    $this->accueil = fn (SchoolMembership $mandat): Element => HTMLDocument::createFromString($this->actingAs($mandat->user)
        ->get(route('ecole.page.espace', ['numero' => $this->site->public_number, 'mandat' => $mandat->id]))->assertOk()->getContent(), LIBXML_NOERROR)->querySelector('main');
    $this->premier = fn (SchoolMembership $mandat): Element => ($this->accueil)($mandat)->querySelector('.geste-premier');
    $this->texte = fn (Element $element): string => trim(preg_replace('/\s+/u', ' ', $element->textContent));
});

test('la direction voit d’abord ce qui bloque le plus ; le reste se lit dessous, une ligne chacun', function () {
    expect(($this->premier)($this->direction)->getAttribute('data-geste'))->toBe('a-jour');
    $attendus = [
        'refus' => ['Équipements sur place : votre demande n’a pas été acceptée', 'La photo est floue.', 'Revoir ma demande', '#formulaire-rubrique'],
        'question' => ['Une question attend votre réponse', 'Elle vous a été envoyée le', 'Lire et répondre', '/questions/'],
        'precision' => ['NTanova a une question sur « Admissions', 'Quelle année scolaire ?', 'Répondre à NTanova', '/admissions'],
        'correction' => ['Une correction attend votre accord', 'Rien ne change sans votre accord.', 'Lire la correction et répondre', '/page-publique#a-confirmer'],
    ];
    $passes = 0;
    foreach ($this->cas as $genre => $creer) {
        $creer();
        $main = ($this->accueil)($this->direction);
        $bloc = $main->querySelector('.geste-premier');
        [$titre, $detail, $bouton, $adresse] = $attendus[$genre];
        expect($bloc->getAttribute('data-geste'))->toBe($genre)
            ->and(($this->texte)($bloc))->toContain($titre, $detail)
            // Une seule chose à faire, un seul bouton plein dans tout l'écran.
            ->and($bloc->querySelectorAll('a')->length)->toBe(1)
            ->and($main->querySelectorAll('.action')->length)->toBe(1)
            ->and(($this->texte)($bloc->querySelector('.action')))->toBe($bouton)
            ->and($bloc->querySelector('.action')->getAttribute('href'))->toContain($adresse);
        // Ce qui était premier descend d'un rang et ne disparaît pas.
        expect($main->querySelectorAll('[aria-labelledby=titre-ensuite] .choix')->length)->toBe($passes++);
        $this->get($bloc->querySelector('.action')->getAttribute('href'))->assertOk();
    }
});

test('une fois la réponse donnée, le geste suivant prend la place', function () {
    $question = ($this->question)();
    ($this->question)(null, ['consented_at' => now()->subDays(3)]);
    expect(($this->texte)(($this->premier)($this->direction)))->toContain('2 questions attendent votre réponse', 'La plus ancienne date du');

    $question->delete();
    expect(($this->texte)(($this->premier)($this->direction)))->toContain('Une question attend votre réponse');
    SchoolEnquiry::query()->update(['closed_at' => now()]);
    expect(($this->texte)(($this->premier)($this->direction)))->toContain('Rien n’attend votre réponse', 'Gérer la page publique')->not->toContain('Tout est à jour');
});

test('la personne qui ne tient que la page ne voit ni question, ni accord, ni geste de direction', function () {
    ($this->question)();
    ($this->accord)('frais')->clore($this->direction->user, 'refuse', 'Montant à revoir.');
    // Le mot de la direction revient à la direction, même sur un seul lieu.
    Campus::factory()->publiee()->create(['institution_id' => $this->site->institution_id, 'public_number' => 700511, 'public_slug' => 'autre']);
    rubriqueATraiter('a_confirmer', ['site' => $this->site]);

    $main = ($this->accueil)($this->page);
    expect($main->querySelector('.geste-premier')->getAttribute('data-geste'))->toBe('a-jour')
        ->and(($this->texte)($main))->toContain('1 correction attend la réponse de la direction')
        ->not->toContain('Montant à revoir.', 'Questions reçues', 'question attend', 'Mon équipe', 'Confirmer la page', 'Frais de scolarité', 'Ajouter les prix', 'Ajouter un numéro');
    ($this->rubrique)('a_confirmer');
    expect(($this->premier)($this->page)->getAttribute('data-geste'))->toBe('correction');
});

test('une réponse ancienne reste lisible sans rester la première tâche', function () {
    ($this->cas['refus'])();
    expect(($this->premier)($this->direction)->getAttribute('data-geste'))->toBe('refus');
    $this->travel(CampusSectionProposal::JOURS_A_LIRE + 1)->days();
    $main = ($this->accueil)($this->direction);
    expect($main->querySelector('.geste-premier')->getAttribute('data-geste'))->toBe('a-jour')
        ->and(($this->texte)($main->querySelector('[aria-labelledby=titre-ensuite]')))->toContain('À savoir', 'Équipements sur place : votre demande n’a pas été acceptée');
});

test('une raison gardée par NTanova ne se lit ni sur l’accueil ni sur la page de l’école', function () {
    accordATraiter('verifie', ['campus_id' => $this->site->id, 'source' => PublicationAgreement::NOTE, 'membership_id' => null, 'membership_revision' => null,
        'author_id' => User::factory()->create()->id, 'evidence' => ['fonction' => 'direction', 'canal' => 'appel', 'nom' => 'Madame Exemple', 'trace' => null]])->clore(agentInterne('fondateur'), 'retire', 'Raison interne à garder');
    expect(($this->texte)(($this->accueil)($this->direction)))->not->toContain('Raison interne à garder', 'Madame Exemple');
    $this->get(route('ecole.page.hub', $this->site->public_number))->assertOk()->assertDontSeeText('Raison interne à garder');
});

test('ce qui manque aux familles : trois points au plus, chacun ouvre son écran, sans redemander ce qui est envoyé', function () {
    $manques = fn (SchoolMembership $mandat): array => array_map(fn (Element $ligne): string => $ligne->getAttribute('data-manque'),
        iterator_to_array(($this->accueil)($mandat)->querySelectorAll('[data-manque]')));
    $this->site->update(['shifts' => [], 'public_phone' => null, 'signboard_phone' => null]);
    expect($manques($this->direction))->toBe(['horaires', 'prix', 'contact'])->and($manques($this->page))->toBe(['horaires', 'photo']);
    foreach (($this->accueil)($this->direction)->querySelectorAll('[data-manque]') as $ligne) {
        $this->get($ligne->getAttribute('href'))->assertOk();
    }

    PageProposal::factory()->create(['campus_id' => $this->site->id]);
    ($this->accord)('frais');
    expect($manques($this->direction))->toBe(['contact', 'photo']);

    $this->site->update(['publication' => 'retiree', 'retired_at' => now()]);
    expect($manques($this->direction))->toBe([]);
});

test('une école à plusieurs lieux nomme le lieu avant chaque geste', function () {
    $autre = Campus::factory()->publiee()->create(['institution_id' => $this->site->institution_id, 'public_number' => 700511, 'public_slug' => 'colline', 'label' => 'Colline', 'city' => 'Pointe-Noire']);
    $toute = SchoolMembership::factory()->directeurEtablissement($this->site->institution)->create();
    ($this->question)($autre);
    ($this->question)();
    ($this->rubrique)('a_confirmer', ['site' => $autre]);

    $main = ($this->accueil)($toute);
    expect(($this->texte)($main->querySelector('.tete-ecole')))->toContain('École fictive du Fleuve', '2 lieux : Rive, Colline', 'Tout l’établissement')
        ->and(($this->texte)($main->querySelector('.geste-premier .geste-lieu')))->toBe('Colline')
        ->and($main->querySelector('.geste-premier .action')->getAttribute('href'))->toContain('/700511/page-publique');
    foreach ($main->querySelectorAll('[aria-labelledby=titre-ensuite] .choix, [data-manque]') as $ligne) {
        expect(($this->texte)($ligne))->toMatch('/Rive|Colline/');
    }
    foreach ($main->querySelectorAll('.lieu-ecole .raccourcis a') as $lien) {
        expect($lien->getAttribute('aria-label'))->toMatch('/ · (Rive|Colline)$/');
    }
});

test('le choix entre deux écoles dit où elles sont', function () {
    $toute = SchoolMembership::factory()->directeurEtablissement($this->site->institution)->create();
    SchoolMembership::factory()->gestionnaire(Campus::factory()->publiee()->create(['label' => 'Port', 'city' => 'Pointe-Noire']))->for($toute->user)->create();
    Route::middleware('web')->get('/essai-entree', [EspaceController::class, 'entree']);
    $this->actingAs($toute->user)->get('/essai-entree')->assertOk()
        ->assertSeeText('Vous avez accès à 2 écoles.')->assertSeeText('Rive (Brazzaville)')->assertSeeText('Port (Pointe-Noire)');
});
