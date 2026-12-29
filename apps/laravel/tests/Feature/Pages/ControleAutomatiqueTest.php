<?php

use App\Actions\Formations\ContenuFormation;
use App\Actions\Formations\ProposerFormation;
use App\Actions\Formations\PublierFormation;
use App\Actions\Formations\SuivreFormation;
use App\Actions\Pages\ProposerHoraires;
use App\Actions\Pages\PublierBrouillon;
use App\Actions\Pages\PublierHoraires;
use App\Actions\Pages\TraiterProposition;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\SchoolMembership;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Après une publication, NTanova regarde tout seul ce que voient les familles, et le dit en trois phrases. */
beforeEach(function () {
    // 14 h 02 au Congo.
    $this->travelTo('2026-12-23 13:02:10');
    config(['app.url' => 'http://127.0.0.1:8120']);
    Http::preventStrayRequests();
    $this->site = Campus::factory()->publiee()->enRelecture()->create(['public_slug' => 'centre', 'public_number' => 610090, 'city' => 'Pointe-Noire', 'shifts' => ['matin']]);
    CampusCycle::factory()->for($this->site)->create();
    $groupe = fn (string $code, string $titre): array => ['code' => $code, 'title' => $titre, 'starts_on' => null, 'ends_on' => null,
        'slots' => [], 'checked_on' => ContenuFormation::jour(), 'full' => false];
    $this->formation = CampusProgram::factory()->for($this->site)->create(['title' => 'Art oratoire', 'public_code' => 'art-oratoire',
        'sessions' => [$groupe('lundi', 'Groupe du lundi'), $groupe('jeudi', 'Groupe du jeudi')]]);
    $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->agent = agentInterne();

    $this->rubrique = function (string $section, array $champs, ?UploadedFile $fichier = null): CampusSectionProposal {
        $item = app(ProposerRubrique::class)->enregistrer($this->mandat->user, $this->site->id, $section, $this->mandat->id, $champs, $fichier);
        app(SuivreRubrique::class)->agir($this->agent, $this->site->id, $item->id, null, ['geste' => 'approuver', 'revision' => 1]);
        app(PublierRubrique::class)->handle($this->agent, $this->site->id, $item->id, 2);

        return $item->fresh();
    };
    $this->mot = fn (string $texte): CampusSectionProposal => ($this->rubrique)('mot_direction', ['statement_body' => $texte, 'statement_stated_on' => ContenuRubrique::jour()]);
    $this->horaires = function (array $choix): PageProposal {
        $item = app(ProposerHoraires::class)->handle($this->mandat->user, $this->mandat->id, $this->site->id, (string) Str::uuid(), $this->site->fresh()->page_version, $choix);
        app(TraiterProposition::class)->handle($this->agent, $item->id, 'approuver', 1);
        app(PublierHoraires::class)->handle($this->agent, $item->id, 2);

        return $item->fresh();
    };
    $this->offre = function (string $operation, array $champs, ?string $groupe = null): ProgramProposal {
        $action = app(ProposerFormation::class);
        $dossier = $action->ouvrir($this->mandat->user, $this->site->fresh('institution'), $this->mandat, $operation, $this->formation->id, $groupe, null);
        $apercu = $action->apercu($dossier, ['preuve' => $action->formulaire($dossier), 'date' => ContenuFormation::jour()] + $champs);
        $item = $action->envoyer($this->mandat->user, $dossier, $apercu['preuve']);
        app(SuivreFormation::class)->agir($this->agent, $this->site->id, $item->id, null, ['geste' => 'approuver', 'revision' => $item->fresh()->revision]);
        app(PublierFormation::class)->handle($this->agent, $this->site->id, $item->id, $item->fresh()->revision);

        return $item->fresh();
    };
    // Ce que reçoit un visiteur sans compte : la vraie page, telle que Laravel la rend à cet instant.
    $this->servirLaPage = fn () => Http::fake(function (Request $requete) {
        auth()->logout();
        $this->flushSession();
        $adresse = parse_url($requete->url());
        $page = $this->get($adresse['path'].(isset($adresse['query']) ? '?'.$adresse['query'] : ''));

        return Http::response($page->getContent(), $page->getStatusCode());
    });
    $this->controler = fn () => $this->artisan('pages:constater')->assertSuccessful();
    $this->ecransInternes = fn (string $section = 'mot_direction'): array => [
        route('admin.rubriques.site', [$this->site, $section]), route('admin.historique'), route('admin.rubriques.ma-page', $this->site),
    ];
    $this->ecransEcole = fn (string $section = 'mot-de-la-direction'): array => [
        route('ecole.page.rubrique', [$this->site->public_number, $section]), route('ecole.page.hub', $this->site->public_number),
        route('ecole.page.historique', $this->site->public_number),
    ];
    $this->voir = function (array $ecrans, bool $ecole, string $phrase): void {
        $this->flushSession();
        $compte = $ecole ? $this->mandat->user : $this->agent;
        foreach ($ecrans as $ecran) {
            $this->actingAs($compte)->withSession($ecole ? [] : preuveDeSecondFacteur($compte))->get($ecran)->assertOk()->assertSeeText($phrase)
                ->assertDontSeeText('cURL')->assertDontSeeText('HTTP')->assertDontSeeText('Exception')->assertDontSeeText('constat')->assertDontSeeText('503');
        }
    };
});

test('le contrôle part tout seul toutes les cinq minutes, sans jamais se chevaucher ni rester bloqué un jour', function () {
    $tache = collect(app(Schedule::class)->events())->sole(fn ($t): bool => str_contains((string) $t->command, 'pages:constater'));
    expect($tache->expression)->toBe('*/5 * * * *')->and($tache->withoutOverlapping)->toBeTrue()->and($tache->expiresAt)->toBeLessThanOrEqual(15);
});

test('seule l’adresse du site public configuré est contrôlée, en https hors d’un ordinateur de développeur', function (string $environnement, string $adresse, bool $acceptee) {
    ($this->mot)('Bienvenue.');
    $this->app->detectEnvironment(fn (): string => $environnement);
    config(['app.url' => $adresse]);
    Http::fake(['*' => Http::response('', 503)]);
    $commande = $this->artisan('pages:constater');
    if (! $acceptee) {
        $commande->assertFailed();
        Http::assertNothingSent();

        return;
    }
    $commande->assertSuccessful()->run();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r): bool => $r->url() === $adresse.'/ecoles/centre-610090/' && ! $r->hasHeader('Cookie'));
})->with([
    'site en ligne' => ['production', 'https://annuaire.example', true],
    'sans https' => ['production', 'http://annuaire.example', false],
    'ordinateur en ligne' => ['production', 'https://127.0.0.1', false],
    'nom local en ligne' => ['production', 'https://ntanova.localhost', false],
    'adresse avec compte' => ['production', 'https://a:b@annuaire.example', false],
    'adresse avec chemin' => ['production', 'https://annuaire.example/autre', false],
    'atelier' => ['local', 'http://ntanova.localhost:2127', true],
    'site étranger depuis un ordinateur' => ['local', 'https://annuaire.example', false],
]);

test('une publication passe à « En ligne » sans aucun clic, à l’heure du Congo, avec les mêmes mots partout', function () {
    $mot = ($this->mot)('Bienvenue au centre.');
    $attente = 'Publié, votre page se met à jour';
    ($this->voir)(($this->ecransInternes)(), false, 'À vérifier, contrôle à 14 h 05');
    ($this->voir)(($this->ecransEcole)(), true, $attente);

    $this->travelTo('2026-12-23 13:05:04');
    ($this->servirLaPage)();
    ($this->controler)();
    expect($mot->fresh()->status)->toBe('constatee');
    ($this->voir)(($this->ecransInternes)(), false, 'En ligne, vérifié à 14 h 05');
    ($this->voir)(($this->ecransEcole)(), true, 'En ligne');
    // L'heure du contrôle ne sert qu'à NTanova.
    $this->get(route('ecole.page.hub', $this->site->public_number))->assertDontSeeText('vérifié à')->assertDontSeeText('se met à jour');

    // Le lendemain, l'heure seule ne suffit plus.
    $this->travelTo('2026-12-24 08:00:00');
    ($this->voir)([route('admin.historique')], false, 'En ligne, vérifié le 23 décembre 2026 à 14 h 05');

    // Plus rien à vérifier : aucune page n'est relue.
    Http::assertSentCount(1);
    ($this->controler)();
    Http::assertSentCount(1);
});

test('une page qui ne montre pas le changement est relue de plus en plus rarement, puis l’écran demande de l’aide', function (Closure $reponse) {
    $mot = ($this->mot)('Un mot que personne ne lit encore.');
    $page = fn (): string => str_replace('data-version-page="1"', 'data-version-page="0"', $this->get('/ecoles/centre-610090/')->getContent());
    $servie = $reponse($page());
    Http::fake(['*' => $servie]);
    Log::spy();
    $essais = [];
    foreach (range(0, 120, 5) as $minutes) {
        $this->travelTo(now()->parse('2026-12-23 13:05:03')->addMinutes($minutes));
        $avant = $mot->fresh()->check_attempts;
        ($this->controler)();
        $mot->refresh();
        if ($mot->check_attempts > $avant) {
            $essais[] = $minutes;
        }
        if ($minutes === 0) {
            ($this->voir)(($this->ecransInternes)(), false, 'À vérifier, nouvel essai à 14 h 10');
            ($this->voir)(($this->ecransEcole)(), true, 'Pas encore visible, votre page se met à jour');
        }
    }
    expect($essais)->toBe([0, 5, 15, 35, 75])->and($mot->status)->toBe('echec')->and($mot->observed_at)->toBeNull();
    ($this->voir)(($this->ecransInternes)(), false, 'Toujours pas visible : préviens NTanova');
    ($this->voir)(($this->ecransEcole)(), true, 'Toujours pas visible : prévenez NTanova');
    Log::shouldHaveReceived('log')->times(5)->withArgs(fn (string $niveau, string $message, array $contexte): bool => filled($contexte['raison'])
        && ! str_contains(json_encode($contexte), 'personne ne lit') && ! str_contains(json_encode($contexte), $this->mandat->user->email));

    // La page revient : le contrôle suivant le voit, sans geste.
    $this->travelTo('2026-12-24 02:00:00');
    $this->app->forgetInstance(Factory::class);
    Http::clearResolvedInstances();
    ($this->servirLaPage)();
    ($this->controler)();
    expect($mot->fresh()->status)->toBe('constatee');
})->with([
    'page en erreur' => [fn (string $page) => Http::response('Indisponible', 503)],
    'page trop lente' => [fn (string $page) => Http::failedConnection('cURL error 28: Operation timed out')],
    'ancienne version servie' => [fn (string $page) => Http::response($page)],
    'renvoi vers un autre site' => [fn (string $page) => Http::response('', 302, ['Location' => 'https://ailleurs.example/'])],
    'page démesurée' => [fn (string $page) => Http::response($page.str_repeat(' ', 4 * 1024 * 1024))],
]);

test('un retrait dit ce qu’il est, avant l’essai, après un essai manqué et une fois constaté', function () {
    ($this->mot)('Bienvenue.');
    $lundi = ($this->offre)('retirer_groupe', ['motif' => 'Groupe arrêté'], 'lundi');
    $mot = app(ProposerRubrique::class)->retirer($this->mandat->user, $this->site->id, 'mot_direction', 'mot', $this->mandat->id);
    app(SuivreRubrique::class)->agir($this->agent, $this->site->id, $mot->id, null, ['geste' => 'approuver', 'revision' => 1]);
    app(PublierRubrique::class)->handle($this->agent, $this->site->id, $mot->id, 2);
    $phrases = function (string $phrase, string $phraseEcole): void {
        ($this->voir)([...($this->ecransInternes)(), route('admin.formations.site', $this->site)], false, $phrase);
        ($this->voir)([...($this->ecransEcole)(), route('ecole.page.formations', $this->site->public_number)], true, $phraseEcole);
    };
    $phrases('À vérifier, contrôle à 14 h 05', 'Retrait publié, votre page se met à jour');

    Http::fake(['*' => Http::response('Indisponible', 503)]);
    ($this->controler)();
    $phrases('À vérifier, nouvel essai à 14 h 05', 'Encore visible, votre page se met à jour');
    foreach ([$lundi, $mot] as $item) {
        $item->newQuery()->whereKey($item->id)->update(['check_attempts' => 4, 'next_check_at' => null]);
    }
    ($this->controler)();
    $phrases('Toujours visible : préviens NTanova', 'Toujours visible : prévenez NTanova');

    $this->travelTo('2026-12-24 02:00:00');
    $this->app->forgetInstance(Factory::class);
    Http::clearResolvedInstances();
    ($this->servirLaPage)();
    ($this->controler)();
    expect($mot->fresh()->status)->toBe('constatee')->and($lundi->fresh()->status)->toBe('constatee')
        ->and($mot->fresh()->etat())->toBe('Retiré de la page, vérifié à 3 h 00')->and($lundi->fresh()->etat())->toBe('Retiré de la page, vérifié à 3 h 00');
    ($this->voir)([route('admin.historique')], false, 'Retiré de la page, vérifié à 3 h 00');
    ($this->voir)([route('ecole.page.historique', $this->site->public_number)], true, 'Retiré de la page');
    // La carte parle de ce qui reste en ligne, pas du groupe retiré.
    $this->actingAs($this->mandat->user)->get(route('ecole.page.hub', $this->site->public_number))->assertOk()->assertDontSeeText('Retiré de la page');
});

test('l’historique nomme la formation et le groupe, sans répéter la rubrique', function () {
    ($this->mot)('Bienvenue au centre.');
    ($this->offre)('modifier_groupe', ['groupe' => 'Groupe du lundi soir', 'etat' => 'inconnu'], 'lundi');
    ($this->offre)('retirer', ['motif' => 'Formation arrêtée']);
    ($this->voir)([route('ecole.page.historique', $this->site->public_number)], true, 'Retirer la formation : Art oratoire');
    foreach (['Modifier le groupe « Groupe du lundi » : Art oratoire', 'Mot de la direction · Bienvenue au centre.'] as $phrase) {
        ($this->voir)([route('ecole.page.historique', $this->site->public_number)], true, $phrase);
    }
    foreach (['Retirer la formation : Art oratoire', 'Modifier le groupe « Groupe du lundi » : Art oratoire'] as $phrase) {
        ($this->voir)([route('admin.historique')], false, $phrase);
    }
    foreach ([[$this->mandat->user, route('ecole.page.historique', $this->site->public_number)], [$this->agent, route('admin.historique')]] as [$compte, $ecran]) {
        $this->flushSession();
        $this->actingAs($compte)->withSession($compte->is($this->agent) ? preuveDeSecondFacteur($compte) : [])->get($ecran)->assertOk()->assertDontSeeText('Mot de la direction : ');
    }
});

test('deux changements coup sur coup finissent tous les deux « En ligne »', function () {
    $ville = ($this->rubrique)('localisation', ['city' => 'Pointe-Noire', 'landmark' => 'Face à la gare']);
    $mot = ($this->mot)('Bienvenue.');
    $horaires = ($this->horaires)(['soir']);
    $lundi = ($this->offre)('modifier_groupe', ['groupe' => 'Groupe du lundi soir', 'etat' => 'inconnu'], 'lundi');
    $jeudi = ($this->offre)('modifier_groupe', ['groupe' => 'Groupe du jeudi soir', 'etat' => 'inconnu'], 'jeudi');
    ($this->servirLaPage)();
    ($this->controler)();
    foreach ([$ville, $mot, $horaires, $lundi, $jeudi] as $item) {
        expect($item->fresh()->status)->toBe('constatee', class_basename($item));
    }
    ($this->voir)([route('horaires.fiche', [$this->mandat, $this->site]), route('ecole.page.formations', $this->site->public_number)], true, 'En ligne');
    ($this->voir)([route('admin.formations.site', $this->site)], false, 'En ligne, vérifié à 14 h 02');
});

test('une demande dont le contenu a été remplacé le dit et n’est plus jamais vérifiée', function (bool $dejaVerifiee) {
    ($this->servirLaPage)();
    $premier = ($this->mot)('Premier mot.');
    $groupe = ($this->offre)('modifier_groupe', ['groupe' => 'Lundi, première version', 'etat' => 'inconnu'], 'lundi');
    if ($dejaVerifiee) {
        ($this->controler)();
        expect($premier->fresh()->status)->toBe('constatee')->and($groupe->fresh()->status)->toBe('constatee');
    }
    $second = ($this->mot)('Second mot.');
    $groupeSuivant = ($this->offre)('modifier_groupe', ['groupe' => 'Lundi, seconde version', 'etat' => 'inconnu'], 'lundi');
    foreach ([$premier, $groupe] as $item) {
        expect($item->fresh()->status)->toBe('remplacee');
    }
    ($this->controler)();
    expect($premier->fresh()->status)->toBe('remplacee')->and($groupe->fresh()->status)->toBe('remplacee')
        ->and($second->fresh()->status)->toBe('constatee')->and($groupeSuivant->fresh()->status)->toBe('constatee');
    ($this->voir)(($this->ecransInternes)(), false, 'En ligne, vérifié à 14 h 02');
    ($this->voir)([route('admin.historique')], false, 'Version remplacée ou retirée');
})->with(['encore à vérifier' => false, 'déjà vérifiée' => true]);

test('un changement voisin dans la même rubrique ne fait pas passer le premier pour remplacé', function () {
    $repere = ($this->rubrique)('localisation', ['city' => 'Pointe-Noire', 'landmark' => 'Face à la gare']);
    $quartier = ($this->rubrique)('localisation', ['city' => 'Pointe-Noire', 'landmark' => 'Face à la gare', 'neighbourhood' => 'Mpita']);
    ($this->servirLaPage)();
    ($this->controler)();
    expect($repere->fresh()->status)->toBe('constatee')->and($quartier->fresh()->status)->toBe('constatee');

    $autre = ($this->rubrique)('localisation', ['city' => 'Pointe-Noire', 'landmark' => 'Derrière le port', 'neighbourhood' => 'Mpita']);
    expect($repere->fresh()->status)->toBe('remplacee')->and($quartier->fresh()->status)->toBe('constatee');
    ($this->controler)();
    expect($autre->fresh()->status)->toBe('constatee');
});

test('équipements et photos se suivent un par un, la couverture remplacée le dit', function () {
    Storage::fake('local');
    $equipements = fn (array $etats): CampusSectionProposal => ($this->rubrique)('equipements', ['observed_on' => ContenuRubrique::jour(),
        'equipements' => array_map(fn (string $etat): array => ['value' => $etat], $etats)]);
    $photo = fn (string $genre): CampusSectionProposal => ($this->rubrique)('photos', ['kind' => $genre, 'controle_personnes' => '1'], creerImageTest());
    [$eau, $galerie, $couverture] = [$equipements(['eau' => 'present']), $photo('gallery'), $photo('cover')];
    $cantine = $equipements(['eau' => 'present', 'cantine' => 'present']);
    $autreGalerie = $photo('gallery');
    ($this->servirLaPage)();
    ($this->controler)();
    foreach ([$eau, $cantine, $galerie, $autreGalerie, $couverture] as $item) {
        expect($item->fresh()->status)->toBe('constatee', $item->section);
    }

    $sansEau = $equipements(['eau' => 'retirer']);
    $autreCouverture = $photo('cover');
    expect($eau->fresh()->status)->toBe('remplacee')->and($cantine->fresh()->status)->toBe('constatee')
        ->and($couverture->fresh()->status)->toBe('remplacee')->and($galerie->fresh()->status)->toBe('constatee');
    ($this->controler)();
    expect($sansEau->fresh()->status)->toBe('constatee')->and($autreCouverture->fresh()->status)->toBe('constatee');

    $retrait = app(ProposerRubrique::class)->retirer($this->mandat->user, $this->site->id, 'photos', $galerie->fresh()->payload['media_id'], $this->mandat->id);
    app(SuivreRubrique::class)->agir($this->agent, $this->site->id, $retrait->id, null, ['geste' => 'approuver', 'revision' => 1]);
    app(PublierRubrique::class)->handle($this->agent, $this->site->id, $retrait->id, 2);
    ($this->controler)();
    expect($retrait->fresh()->etat())->toBe('Retiré de la page, vérifié à 14 h 02')
        ->and($galerie->fresh()->status)->toBe('remplacee')->and($autreGalerie->fresh()->status)->toBe('constatee');
});

test('une première publication met vraiment en ligne le lieu et les langues qu’elle emporte', function () {
    $fondateur = agentInterne('fondateur');
    $site = Campus::factory()->brouillon()->create(['city' => 'Dolisie', 'shifts' => []]);
    $lieu = app(ProposerRubrique::class)->enregistrer($fondateur, $site->id, 'localisation', null, ['city' => 'Dolisie', 'landmark' => 'Face à la mairie',
        'accord_canal' => 'appel', 'accord_le' => ContenuRubrique::jour(), 'accord_nom' => 'Contact fictif']);
    $premiere = app(PublierBrouillon::class)->preparer($fondateur, $site->id, ['source_origin' => 'fondateur', 'source_label' => 'Répertoire local',
        'scope_note' => 'Fiche minimale', 'reason' => 'Première publication', 'propositions' => [$lieu->id]]);
    app(PublierBrouillon::class)->deciderEtPublier($fondateur, $premiere->id, $premiere->revision, true);
    expect($site->fresh()->landmark)->toBe('Face à la mairie');
    ($this->servirLaPage)();
    ($this->controler)();
    expect($lieu->fresh()->status)->toBe('constatee')->and($premiere->fresh()->status)->toBe('constatee');
});

test('une demande publiée avant ce suivi se reconnaît aussi comme remplacée', function () {
    $premier = ($this->mot)('Premier mot.');
    $this->travel(1)->minutes();
    $second = ($this->mot)('Second mot.');
    foreach ([$premier, $second] as $item) {
        $item->refresh()->forceFill(['status' => 'diffusee', 'payload' => Arr::except($item->payload, 'element_apres')])->save();
    }
    ($this->servirLaPage)();
    ($this->controler)();
    expect($premier->fresh()->status)->toBe('remplacee')->and($second->fresh()->status)->toBe('constatee');
});

test('une publication faite pendant un contrôle l’emporte, et le contrôle suivant voit les deux', function () {
    $ville = ($this->rubrique)('localisation', ['city' => 'Pointe-Noire', 'landmark' => 'Face à la gare']);
    $avant = $this->get('/ecoles/centre-610090/')->getContent();
    $mot = null;
    Http::fake(function () use ($avant, &$mot) {
        $mot ??= ($this->mot)('Publié pendant la lecture.');

        return Http::response($avant);
    });
    ($this->controler)();
    // La page lue est déjà dépassée : ce n'est ni un succès, ni un essai manqué.
    expect($ville->fresh()->status)->toBe('diffusee')->and($ville->fresh()->check_attempts)->toBe(0);

    $this->travel(5)->minutes();
    $this->app->forgetInstance(Factory::class);
    Http::clearResolvedInstances();
    ($this->servirLaPage)();
    ($this->controler)();
    expect($ville->fresh()->status)->toBe('constatee')->and($mot->fresh()->status)->toBe('constatee');
});
