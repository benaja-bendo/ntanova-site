<?php

use App\Actions\Mandats\QuitterEcole;
use App\Actions\Mandats\RetablirMandat;
use App\Actions\Mandats\RetirerMandat;
use App\Actions\Mandats\SuspendreMandat;
use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\EmpreinteDePage;
use App\Actions\Pages\ProposerHoraires;
use App\Actions\Pages\PublierHoraires;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\Institution;
use App\Models\PageConfirmation;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Notifications\RetraitSurLaPage;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;

/*
 * Une seule pastille par page, le plus haut niveau atteint. Le oui de l'école vaut pour ce que la page disait ce jour-là :
 * il suit les changements de l'école et les retraits, jamais ce que NTanova ajoute ou modifie sans elle.
 */

beforeEach(function () {
    $this->travelTo(now('Africa/Brazzaville')->setDate(2026, 12, 24)->setTime(10, 0));
    Notification::fake();
    $this->jour = ContenuRubrique::jour();
    $this->site = Campus::factory()->for(Institution::factory()->create(['name' => 'Les Manguiers fictifs']))->publiee()->enRelecture()->create([
        'public_slug' => 'les-manguiers', 'public_number' => 700406, 'city' => 'Ouesso', 'origin' => 'administration',
        'latitude' => 1.61, 'longitude' => 16.05, 'position_source' => 'carte_en_ligne',
    ]);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->fondateur = agentInterne('fondateur');
    $this->interne = function (?User $agent = null) {
        $agent ??= $this->fondateur;

        return $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    };

    // La pastille telle qu'un visiteur la lit : une, et une seule.
    $this->pastille = function (?Campus $site = null): string {
        $page = lirePage($this->get(($site ?? $this->site)->fresh()->adressePublique().'/')->assertOk());
        expect($page->querySelectorAll('.niveau'))->toHaveCount(1);

        return str($page->querySelector('.niveau')->textContent)->squish()->value();
    };
    $this->ligne = fn (): string => str(lirePage($this->get($this->site->fresh()->adressePublique().'/'))->querySelector('.preuves')->textContent)->squish()->value();

    $this->ouvrirCompte = fn (?Campus $site = null): SchoolMembership => $this->mandat = SchoolMembership::factory()->directeurDuSite($site ?? $this->site)->create();
    $this->confirmer = function (?SchoolMembership $mandat = null): void {
        $mandat ??= $this->mandat ?? ($this->ouvrirCompte)();
        $adresse = route('ecole.page.confirmer', [$this->site->public_number, 'mandat' => $mandat->id]);
        $preuve = lirePage($this->actingAs($mandat->user)->get($adresse)->assertOk())->querySelector('input[name="preuve"]')->getAttribute('value');
        $this->post($adresse, ['confirmation' => '1', 'preuve' => $preuve])->assertSessionHasNoErrors()->assertRedirect();
    };

    $this->dossier = fn (): string => route('admin.catalogue.site', $this->site);
    $this->oui = ['oui_le' => '2026-12-23', 'oui_qui' => 'directeur', 'oui_canal' => 'appel', 'nom' => 'Madame Exemple', 'trace' => 'Rappel à 16 h', 'relue' => '1'];
    $this->noter = function (array $champs = []): TestResponse {
        $page = lirePage(($this->interne)()->get(($this->dossier)())->assertOk());

        return $this->from(($this->dossier)())->post(route('admin.catalogue.oui.noter', $this->site),
            $champs + $this->oui + ['preuve' => $page->querySelector('input[name="preuve"]')?->getAttribute('value') ?? str_repeat('0', 64)]);
    };

    $this->equipement = fn (string $cle = 'bibliotheque'): array => ['observed_on' => $this->jour, 'equipements' => [$cle => ['value' => 'present']]];
    $this->parFondateur = function (string $rubrique, array $champs): CampusSectionProposal {
        ($this->interne)()->post(route('admin.rubriques.enregistrer', [$this->site, $rubrique]), $champs)->assertSessionHasNoErrors();
        $item = CampusSectionProposal::query()->where('status', 'envoyee')->sole();
        $this->post(route('admin.rubriques.publier-fondateur', [$this->site, $item]), ['revision' => $item->revision, 'motif' => 'Appel reçu', 'confirmer' => '1'])->assertSessionHasNoErrors();

        return $item->refresh();
    };
    $this->publier = function (CampusSectionProposal $item): void {
        $decideur = agentInterne('decideur');
        if ($item->refresh()->status === 'envoyee') {
            ($this->interne)($decideur)->post(route('admin.rubriques.agir', [$item->campus_id, $item]), ['geste' => 'approuver', 'revision' => $item->revision])->assertSessionHasNoErrors();
        }
        ($this->interne)(agentInterne('publication'))->post(route('admin.rubriques.publier', [$item->campus_id, $item]), ['revision' => $item->refresh()->revision])->assertSessionHasNoErrors();
        expect($item->refresh()->status)->toBe('diffusee');
    };
    $this->parEcole = function (string $rubrique, array $champs): void {
        ($this->publier)(app(ProposerRubrique::class)->enregistrer($this->mandat->user, $this->mandat->campus_id ?? $this->site->id, $rubrique, $this->mandat->id, $champs));
    };
});

function lirePage(TestResponse $reponse): HTMLDocument
{
    return HTMLDocument::createFromString($reponse->getContent(), LIBXML_NOERROR);
}

test('sans l’école, la page dit d’où elle vient, et la visite compte plus', function (array $etat, string $pastille, ?string $visite) {
    $this->site->forceFill($etat)->save();

    expect(($this->pastille)())->toBe($pastille);
    $reponse = $this->get($this->site->adressePublique().'/')->assertDontSeeText('Tenue par l’école')->assertDontSeeText('Vérifiée avec l’école')->assertDontSeeText('fficielle');
    $visite ? $reponse->assertSeeText($visite) : $reponse->assertDontSeeText('Vue sur place');
})->with([
    'trouvée par NTanova' => [[], 'Ajoutée par NTanova', null],
    'déclarée, reprise de l’ancien site' => [['origin' => 'school'], 'Déclarée par l’école', null],
    'publiée d’après la déclaration de l’école' => [['profile_source' => 'declaration_ecole'], 'Déclarée par l’école', null],
    'vue par un relais' => [['surveyed_at' => '2026-12-22 09:00:00'], 'Vue sur place', 'le 22 décembre 2026'],
    'déclarée puis vue' => [['origin' => 'school', 'surveyed_at' => '2026-12-22 09:00:00'], 'Vue sur place', 'le 22 décembre 2026'],
    'visite datée de demain' => [['surveyed_at' => '2026-12-26 09:00:00'], 'Ajoutée par NTanova', null],
]);

test('la direction confirme sa page : « Tenue par l’école », et la visite garde sa ligne', function () {
    $this->site->forceFill(['surveyed_at' => '2026-12-22 09:00:00', 'public_phone' => '242060000031', 'public_phone_agreed_on' => '2026-12-20'])->save();
    $this->get($this->site->adressePublique().'/')->assertDontSee('wa.me', false);
    ($this->confirmer)();

    expect(($this->pastille)())->toBe('Tenue par l’école')
        ->and(($this->ligne)())->toContain('page confirmée le 24 décembre 2026')->toContain('Vue sur place le 22 décembre 2026');
    $this->get($this->site->adressePublique().'/')->assertSee('wa.me/242060000031', false);
    $this->get('/partage/affiche/700406/')->assertOk();
    // Confirmer deux fois la même page n'écrit qu'une ligne.
    $this->actingAs($this->mandat->user)->get(route('ecole.page.confirmer', 700406))->assertSeeText('Page confirmée le 24 décembre 2026');
    expect(PageConfirmation::count())->toBe(1);
});

test('un changement de l’école garde la pastille, le bouton WhatsApp et l’affiche', function (Closure $changer) {
    $this->site->forceFill(['public_phone' => '242060000031', 'public_phone_agreed_on' => '2026-12-20'])->save();
    ($this->confirmer)();
    $avant = $this->site->fresh()->page_version;
    $changer->call($this);

    expect(($this->pastille)())->toBe('Tenue par l’école')->and(PageConfirmation::count())->toBe(1);
    $this->get($this->site->adressePublique().'/')->assertSee('wa.me/', false);
    $this->get('/partage/affiche/700406/')->assertOk();
    // La preuve d'origine reste celle que la direction a relue.
    $oui = PageConfirmation::sole();
    expect($oui->page_fingerprint)->not->toBe($oui->fingerprint);
})->with([
    'un équipement' => [function () {
        ($this->parEcole)('equipements', ($this->equipement)());
        $this->get($this->site->adressePublique().'/')->assertSeeText('Bibliothèque');
    }],
    'les horaires' => [function () {
        $item = app(ProposerHoraires::class)->handle($this->mandat->user, $this->mandat->id, $this->site->id, (string) Str::uuid(), $this->site->fresh()->page_version, ['soir']);
        $item->forceFill(['status' => 'acceptee', 'decided_by' => agentInterne('decideur')->id, 'decided_at' => now()])->save();
        app(PublierHoraires::class)->handle(agentInterne('publication'), $item->id, $item->revision);
        expect($this->site->fresh()->shifts)->toBe(['soir']);
    }],
    'un nouveau numéro' => [function () {
        $accords = app(AccordDePublication::class);
        $item = $accords->donner($this->mandat->user, $this->mandat->id, $this->site->id, RubriquePublique::Telephone,
            ['accord' => '1', 'numero' => '+242 06 000 00 32', 'preuve' => $accords->preuve($this->site->fresh(), $this->mandat, RubriquePublique::Telephone)]);
        $accords->traiter(agentInterne('decideur'), $item->id, 'verifier', 1);
        $accords->traiter(agentInterne('publication'), $item->id, 'publier', 2);
        $this->get($this->site->adressePublique().'/')->assertSee('wa.me/242060000032', false);
    }],
    'une correction de NTanova que l’école a confirmée' => [function () {
        ($this->interne)()->post(route('admin.rubriques.enregistrer', [$this->site, 'equipements']), ($this->equipement)('cantine') + ['source_reference' => 'Appel de la direction'])->assertSessionHasNoErrors();
        $item = CampusSectionProposal::query()->where('status', 'a_confirmer')->sole();
        // Tant que l'école n'a rien dit, la page n'a pas bougé : la pastille non plus.
        expect(($this->pastille)())->toBe('Tenue par l’école');
        $this->actingAs($this->mandat->user)->post(route('ecole.page.rubrique.agir', [700406, $item]), ['geste' => 'confirmer', 'revision' => $item->revision])->assertSessionHasNoErrors();
        ($this->publier)($item);
        $this->get($this->site->adressePublique().'/')->assertSeeText('Cantine');
    }],
]);

test('un ajout ou une modification de NTanova fait redescendre la pastille jusqu’au nouveau oui', function (?string $visite, string $niveau) {
    $this->site->forceFill(['surveyed_at' => $visite, 'landmark' => 'Derrière la mairie'])->save();
    ($this->noter)()->assertSessionHasNoErrors();
    expect(($this->pastille)())->toBe('Vérifiée avec l’école');

    $repere = fn (string $texte): array => ['city' => 'Ouesso', 'landmark' => $texte];
    ($this->parFondateur)('localisation', $repere('Face au marché'));
    expect(($this->pastille)())->toBe($niveau);
    // Revenir au même contenu ne rend pas le oui : c'est à l'école de le redire.
    ($this->parFondateur)('localisation', $repere('Derrière la mairie'));
    expect(($this->pastille)())->toBe($niveau);

    ($this->noter)(['oui_le' => $this->jour])->assertSessionHasNoErrors();
    expect(($this->pastille)())->toBe('Vérifiée avec l’école')->and(($this->ligne)())->toContain('24 décembre 2026');
})->with(['sans visite' => [null, 'Ajoutée par NTanova'], 'avec visite' => ['2026-12-22 09:00:00', 'Vue sur place']]);

test('ce qui change la page sans passer par un geste connu fait toujours redescendre la pastille', function (Closure $changer) {
    ($this->confirmer)();
    $changer->call($this);

    expect(($this->pastille)())->toBe('Ajoutée par NTanova');
    $this->get('/partage/affiche/700406/')->assertNotFound();
    $this->actingAs($this->mandat->user)->get(route('ecole.page.confirmer', 700406))->assertOk()->assertSeeText('Confirmer cette page');
})->with([
    'une formation' => [fn () => $this->site->programs()->create(['cycle' => 'primaire', 'title' => 'Initiation'])],
    'le nom de l’établissement' => [fn () => $this->site->institution->update(['name' => 'Autre nom fictif'])],
    'un repère' => [fn () => $this->site->forceFill(['landmark' => 'Face au marché'])->save()],
    'une photo' => [fn () => CampusMedia::factory()->for($this->site)->create(['kind' => 'gallery'])],
]);

test('un relais qui repasse ne fait pas redescendre la pastille ; un repère ou une position changés par NTanova, si', function (array $change, bool $reste) {
    $this->site->forceFill(['surveyed_at' => '2026-12-01 09:00:00', 'landmark' => 'Derrière la mairie'])->save();
    ($this->noter)()->assertSessionHasNoErrors();
    $lieu = $this->site->fresh()->only(['city', 'district', 'neighbourhood', 'landmark', 'latitude', 'longitude', 'position_source']);
    $visite = ['surveyed_at' => '2026-12-22T09:00:00+00:00', 'source_origin' => 'relais', 'source_label' => 'Relevé sur place', 'source_reference' => 'Relevé fictif', 'source_date' => '2026-12-22'];
    // Le chemin d'un relevé rapproché de la fiche : une demande, puis la publication.
    $item = app(ProposerRubrique::class)->enregistrer($this->fondateur, $this->site->id, 'localisation', null, $change + $lieu + $visite, surPlace: true);
    $ecran = ($this->interne)()->get(route('admin.rubriques.site', [$this->site, 'localisation']))->assertOk();
    $reste ? $ecran->assertDontSeeText('redescendra') : $ecran->assertSeeText('redescendra à « Vue sur place »');
    $this->post(route('admin.rubriques.publier-fondateur', [$this->site, $item]), ['revision' => $item->revision, 'motif' => 'Relevé relu', 'confirmer' => '1'])->assertSessionHasNoErrors();

    expect($this->site->fresh()->surveyed_at->toDateString())->toBe('2026-12-22')
        ->and(($this->pastille)())->toBe($reste ? 'Vérifiée avec l’école' : 'Vue sur place')
        ->and(($this->ligne)())->toContain('22 décembre 2026');
})->with([
    'la date seule' => [[], true],
    'un repère' => [['landmark' => 'Face au marché'], false],
    'une position' => [['latitude' => 1.62, 'longitude' => 16.06, 'position_source' => 'relais'], false],
    'l’origine de la position' => [['position_source' => 'relais'], false],
]);

test('sur la page d’une école, la pastille mène à l’explication ; dans la liste, elle reste un texte', function () {
    ($this->confirmer)();
    $lien = lirePage($this->get($this->site->adressePublique().'/'))->querySelector('.niveau')->closest('a');
    expect($lien?->getAttribute('href'))->toBe('/methode/#mentions')
        ->and(str($lien->textContent)->squish()->value())->toBe('Tenue par l’école : comprendre les quatre niveaux');
    expect(lirePage($this->get('/methode/'))->getElementById('mentions'))->not->toBeNull();

    expect(lirePage($this->get('/ecoles'))->querySelector('.niveau')->closest('a'))->toBeNull()
        ->and(lirePage($this->get('/ecoles?vue=carte'))->querySelector('template[data-pastille="tenue"]')->innerHTML)->not->toContain('<a')
        // L'aperçu de l'école est la page elle-même : le lien y mène au site public.
        ->and(lirePage($this->actingAs($this->mandat->user)->get(route('ecole.page.apercu', 700406)))->querySelector('.niveau')->closest('a')?->getAttribute('href'))
        ->toBe(rtrim(route('accueil'), '/').'/methode/#mentions');
});

test('le dossier ne dit que la raison pour laquelle un oui ne compte plus', function () {
    ($this->noter)()->assertSessionHasNoErrors();
    $this->site->forceFill(['landmark' => 'Face au marché'])->save();
    ($this->interne)()->get(($this->dossier)())->assertSeeText('La page a changé depuis')->assertDontSeeText('accès');

    ($this->confirmer)();
    app(SuspendreMandat::class)->handle($this->mandat, 'Vérification en cours', $this->fondateur);
    ($this->interne)()->get(($this->dossier)())->assertSeeText('n’a plus accès à cette page')->assertDontSeeText('La page a changé depuis');
});

test('chaque colonne d’une page publique est suivie, ou écartée en connaissance de cause', function (string $table) {
    $connues = [...EmpreinteDePage::SUIVIES[$table], ...EmpreinteDePage::ECARTEES[$table]];

    expect(array_diff(Schema::getColumnListing($table), $connues))->toBe([])
        ->and(array_intersect(EmpreinteDePage::SUIVIES[$table], EmpreinteDePage::ECARTEES[$table]))->toBe([]);
})->with(array_keys(EmpreinteDePage::SUIVIES));

test('le temps qui passe ne retire pas le oui de l’école', function () {
    $this->site->forceFill(['show_openings_public' => true, 'openings' => [['cycle' => 'primaire', 'level_label' => 'CM2', 'state' => 'peu', 'said_on' => $this->jour, 'expires_on' => $this->jour]]])->save();
    ($this->confirmer)();
    $this->get($this->site->adressePublique().'/')->assertSeeText('Peu de places');
    $this->travel(3)->days();

    $this->get($this->site->adressePublique().'/')->assertDontSeeText('Peu de places');
    expect(($this->pastille)())->toBe('Tenue par l’école');
});

test('cacher un numéro ou retirer une photo laisse la pastille, et l’école est prévenue', function (string $rubrique) {
    $this->site->forceFill(['public_phone' => '242060000031', 'public_phone_agreed_on' => '2026-12-20', 'signboard_phone' => '242060000031'])->save();
    $photo = CampusMedia::factory()->for($this->site)->create(['kind' => 'gallery']);
    ($this->confirmer)();

    $cible = $rubrique === 'photos' ? $photo->id : '242060000031';
    ($this->interne)()->post(route('admin.rubriques.retrait-urgent', $this->site), ['rubrique' => $rubrique, 'cible' => $cible, 'motif' => 'Motif gardé en privé'])->assertSessionHasNoErrors();
    expect(($this->pastille)())->toBe('Tenue par l’école');
    Notification::assertSentToTimes($this->mandat->user, RetraitSurLaPage::class, 1);
    Notification::assertSentTo($this->mandat->user, RetraitSurLaPage::class, function (RetraitSurLaPage $courriel) use ($rubrique): bool {
        $texte = json_encode($courriel->toMail($this->mandat->user)->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return str_contains($texte, $rubrique === 'photos' ? 'une photo' : 'un numéro de téléphone')
            && ! str_contains($texte, '060000031') && ! str_contains($texte, 'Motif gardé');
    });

    ($this->publier)(CampusSectionProposal::sole());
    expect(($this->pastille)())->toBe('Tenue par l’école');
    $page = $this->get($this->site->adressePublique().'/');
    $rubrique === 'photos' ? $page->assertDontSee($photo->public_code, false) : $page->assertDontSee('060000031', false);
    // Un seul courriel pour un seul retrait.
    Notification::assertSentToTimes($this->mandat->user, RetraitSurLaPage::class, 1);
})->with(['telephone', 'photos']);

test('un accord que NTanova retire quitte la page sans toucher la pastille, et l’école le sait', function () {
    ($this->ouvrirCompte)();
    $accords = app(AccordDePublication::class);
    $item = $accords->donner($this->mandat->user, $this->mandat->id, $this->site->id, RubriquePublique::Telephone,
        ['accord' => '1', 'numero' => '+242 06 000 00 32', 'preuve' => $accords->preuve($this->site->fresh(), $this->mandat, RubriquePublique::Telephone)]);
    $accords->traiter(agentInterne('decideur'), $item->id, 'verifier', 1);
    $accords->traiter(agentInterne('publication'), $item->id, 'publier', 2);
    ($this->confirmer)();
    $accords->traiter(agentInterne('publication'), $item->id, 'retirer', 3, 'Numéro réattribué');

    $this->get($this->site->adressePublique().'/')->assertDontSee('242060000032', false);
    expect(($this->pastille)())->toBe('Tenue par l’école');
    Notification::assertSentToTimes($this->mandat->user, RetraitSurLaPage::class, 1);
});

test('la fin d’un mandat retire « Tenue par l’école », et seul un départ normal laisse le oui', function (Closure $fin, string $niveau) {
    ($this->confirmer)();
    $fin->call($this);

    expect(($this->pastille)())->toBe($niveau);
    $this->get('/partage/affiche/700406/')->assertNotFound();
})->with([
    'mandat échu' => [fn () => $this->mandat->forceFill(['ends_at' => now()->subMinute()])->save(), 'Vérifiée avec l’école'],
    'départ volontaire' => [function () {
        $quitter = app(QuitterEcole::class);
        $vue = $quitter->handle($this->mandat->user, $this->site->institution_id, null);
        $quitter->handle($this->mandat->user, $this->site->institution_id, null, $vue['preuve']);
        expect($this->mandat->fresh()->revoked_at)->not->toBeNull();
    }, 'Vérifiée avec l’école'],
    'retrait par NTanova' => [fn () => app(RetirerMandat::class)->handle($this->mandat, 'Cette personne ne dirige pas l’école.', $this->fondateur), 'Ajoutée par NTanova'],
    'suspension' => [fn () => app(SuspendreMandat::class)->handle($this->mandat, 'Vérification en cours', $this->fondateur), 'Ajoutée par NTanova'],
]);

test('une nouvelle direction confirme à son tour, et un mandat rétabli retrouve son oui', function () {
    ($this->confirmer)();
    app(SuspendreMandat::class)->handle($this->mandat, 'Vérification en cours', $this->fondateur);
    app(RetablirMandat::class)->handle($this->mandat, $this->fondateur);
    expect(($this->pastille)())->toBe('Tenue par l’école');

    $this->mandat->forceFill(['ends_at' => now()->subMinute()])->save();
    $suivante = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    expect(($this->pastille)())->toBe('Vérifiée avec l’école');
    ($this->confirmer)($suivante);
    expect(($this->pastille)())->toBe('Tenue par l’école')->and(PageConfirmation::count())->toBe(2);
});

test('le oui prolongé par une direction écartée ne vaut plus rien', function () {
    ($this->noter)()->assertSessionHasNoErrors();
    ($this->ouvrirCompte)();
    ($this->parEcole)('equipements', ($this->equipement)());
    expect(($this->pastille)())->toBe('Vérifiée avec l’école');
    app(RetirerMandat::class)->handle($this->mandat, 'Cette personne ne dirige pas l’école.', $this->fondateur);

    expect(($this->pastille)())->toBe('Ajoutée par NTanova');
});

test('le fondateur note le oui d’une école sans compte : une preuve privée, une date publique', function () {
    $vide = lirePage(($this->interne)()->get(($this->dossier)())->assertOk()->assertSeeText('Ajoutée par NTanova')->assertSeeText('Pour passer au niveau'));
    expect($vide->querySelector('input[name="oui_le"]')->getAttribute('value'))->toBeEmpty()
        ->and($vide->querySelector('input[name="relue"]')->hasAttribute('checked'))->toBeFalse();
    ($this->noter)()->assertRedirect()->assertSessionHasNoErrors();

    $oui = PageConfirmation::sole();
    expect($oui->only(['source', 'membership_id', 'author_id']))->toBe(['source' => 'ntanova', 'membership_id' => null, 'author_id' => $this->fondateur->id])
        ->and($oui->evidence)->toBe(['fonction' => 'directeur', 'canal' => 'appel', 'nom' => 'Madame Exemple', 'trace' => 'Rappel à 16 h'])
        ->and(DB::table('page_confirmations')->value('evidence'))->not->toContain('Exemple');
    expect(($this->pastille)())->toBe('Vérifiée avec l’école')->and(($this->ligne)())->toContain('23 décembre 2026');
    $this->get($this->site->adressePublique().'/')->assertDontSeeText('Madame Exemple')->assertDontSeeText('Rappel à 16 h')->assertDontSeeText('Téléphone,')->assertDontSeeText('Vue sur place')
        ->assertDontSeeText('Tenue par l’école');
    // Un oui donné au téléphone n'imprime pas l'affiche : elle reste à la direction qui a son compte.
    $this->get('/partage/affiche/700406/')->assertNotFound();
    ($this->interne)()->get(($this->dossier)())->assertSeeText('Vérifiée avec l’école')->assertSeeText('Direction')->assertSeeText('Téléphone')
        ->assertSeeText('Madame Exemple')->assertSeeText('Rappel à 16 h')->assertSeeText('ouvrir son compte');
    expect(Activity::query()->get()->toJson())->not->toContain('Madame Exemple')->not->toContain('Rappel à 16 h');
});

test('un oui incomplet, daté de demain ou donné sur une autre version est refusé', function (array $champs, string $erreur) {
    ($this->noter)($champs)->assertSessionHasErrors($erreur);
    expect(PageConfirmation::count())->toBe(0)->and(($this->pastille)())->toBe('Ajoutée par NTanova');
})->with([
    'demain' => [['oui_le' => '2026-12-25'], 'oui_le'],
    'sans date' => [['oui_le' => ''], 'oui_le'],
    'sans moyen' => [['oui_canal' => 'pigeon'], 'oui_canal'],
    'sans personne' => [['oui_qui' => ''], 'oui_qui'],
    'sans relecture' => [['relue' => null], 'relue'],
    'page changée entre-temps' => [['preuve' => str_repeat('a', 64)], 'oui'],
]);

test('noter le oui reste au fondateur habilité, et jamais à la place d’une école qui a un compte', function () {
    $adresse = route('admin.catalogue.oui.noter', $this->site);
    ($this->interne)(agentInterne('decideur'))->post($adresse, $this->oui)->assertForbidden();
    ($this->interne)(agentInterne('decideur'))->get(($this->dossier)())->assertOk()->assertDontSee('name="oui_le"', false)->assertDontSeeText('Madame Exemple');
    ($this->ouvrirCompte)();
    ($this->interne)()->get(($this->dossier)())->assertOk()->assertDontSee('name="oui_le"', false)->assertSeeText('confirmer sa page');
    $this->from(($this->dossier)())->post($adresse, $this->oui + ['preuve' => str_repeat('0', 64)])->assertSessionHasErrors('oui');
    expect(PageConfirmation::count())->toBe(0);
});

test('un oui noté deux fois ne s’écrit qu’une fois, et s’annule avec une raison', function () {
    $preuve = lirePage(($this->interne)()->get(($this->dossier)()))->querySelector('input[name="preuve"]')->getAttribute('value');
    foreach ([1, 2] as $appui) {
        $this->post(route('admin.catalogue.oui.noter', $this->site), ['preuve' => $preuve] + $this->oui)->assertSessionHasNoErrors();
    }
    $oui = PageConfirmation::sole();
    $annuler = route('admin.catalogue.oui.annuler', [$this->site, $oui]);
    $this->from(($this->dossier)())->post($annuler, ['motif' => ''])->assertSessionHasErrors('motif');
    expect(($this->pastille)())->toBe('Vérifiée avec l’école');
    ($this->interne)()->post($annuler, ['motif' => 'Mauvaise école notée'])->assertSessionHasNoErrors()->assertRedirect(($this->dossier)());

    expect(($this->pastille)())->toBe('Ajoutée par NTanova')->and($oui->fresh()->closed_at)->not->toBeNull();
});

test('une confirmation d’avant ce calcul n’accorde aucun niveau', function () {
    ($this->ouvrirCompte)();
    PageConfirmation::factory()->create(['campus_id' => $this->site->id, 'membership_id' => $this->mandat->id, 'page_fingerprint' => null]);

    expect(($this->pastille)())->toBe('Ajoutée par NTanova');
});

test('un changement commun suit tous les sites quand il vient de l’école, et les fait tous redescendre sinon', function () {
    $voisin = Campus::factory()->for($this->site->institution)->publiee()->enRelecture()->create(['public_slug' => 'manguiers-rive', 'public_number' => 700407, 'label' => 'Rive', 'origin' => 'administration']);
    $this->mandat = SchoolMembership::factory()->directeurEtablissement($this->site->institution)->create();
    ($this->confirmer)();
    PageConfirmation::factory()->create(['campus_id' => $voisin->id, 'membership_id' => $this->mandat->id, 'fingerprint' => app(EmpreinteDePage::class)->pour([$voisin->id])[$voisin->id]]);
    ($this->parEcole)('mot_direction', ['statement_body' => 'Bienvenue à toutes les familles.', 'statement_stated_on' => $this->jour]);
    expect(($this->pastille)())->toBe('Tenue par l’école')->and(($this->pastille)($voisin))->toBe('Tenue par l’école');

    $this->site->institution->update(['website_url' => 'https://ecole.exemple.test']);
    expect(($this->pastille)())->toBe('Ajoutée par NTanova')->and(($this->pastille)($voisin))->toBe('Ajoutée par NTanova');
});

test('la liste, la carte, la page d’un lieu et l’aperçu de l’école montrent la même pastille', function () {
    ($this->confirmer)();
    $this->actingAs($this->mandat->user)->get(route('ecole.page.apercu', 700406))->assertOk()->assertSeeText('Tenue par l’école');
    foreach (['/ecoles', '/ecoles/ouesso'] as $liste) {
        $page = lirePage($this->get($liste)->assertOk());
        expect($page->querySelectorAll('#site-700406 .niveau'))->toHaveCount(1)
            ->and(trim($page->querySelector('#site-700406 .niveau')->textContent))->toBe('Tenue par l’école');
    }
    $this->get('/carte/ecoles.geojson')->assertOk()
        ->assertJsonPath('features.0.properties.niveau', 'tenue');
    // La carte clone le modèle dessiné par la page : mêmes mots, même dessin.
    expect(trim(lirePage($this->get('/ecoles?vue=carte'))->querySelector('template[data-pastille="tenue"]')->innerHTML))->toContain('Tenue par l’école');
});

test('la liste et la carte ne lisent pas la base une fois par école', function (string $adresse) {
    $compter = function () use ($adresse): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($adresse)->assertOk()->assertSee('tenue', false);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $ajouter = function (int $numero): void {
        $site = Campus::factory()->publiee()->enRelecture()->create(['public_slug' => 'ecole-'.$numero, 'public_number' => $numero, 'city' => 'Ouesso', 'latitude' => 1.6, 'longitude' => 16.0]);
        $empreinte = app(EmpreinteDePage::class)->pour([$site->id])[$site->id];
        PageConfirmation::factory()->create(['campus_id' => $site->id, 'fingerprint' => $empreinte]);
    };
    ($this->confirmer)();
    $ajouter(700500);
    $avant = $compter();
    foreach (range(700501, 700508) as $numero) {
        $ajouter($numero);
    }

    expect($compter())->toBe($avant);
})->with(['/ecoles', '/carte/ecoles.geojson', '/ecoles/ouesso']);

test('avant d’écrire, NTanova lit ce que deviendra la pastille', function () {
    ($this->noter)()->assertSessionHasNoErrors();
    $avis = 'la pastille redescendra à « Ajoutée par NTanova »';
    // Juste au-dessus du bouton qui publie, une fois par écran, et seulement quand ce bouton est là.
    $collee = function (TestResponse $ecran, string $bouton) use ($avis): void {
        expect(substr_count($ecran->assertOk()->getContent(), $avis))->toBe(1);
        $boutons = array_filter(iterator_to_array(lirePage($ecran)->querySelectorAll('button')), fn ($b): bool => trim($b->textContent) === $bouton);
        expect(array_values($boutons)[0]->previousElementSibling->textContent)->toContain($avis);
    };
    $rubrique = route('admin.rubriques.site', [$this->site, 'equipements']);
    $this->get($rubrique)->assertOk()->assertDontSeeText($avis);
    $this->post(route('admin.rubriques.enregistrer', [$this->site, 'equipements']), ($this->equipement)())->assertSessionHasNoErrors();
    $collee($this->get($rubrique), 'Publier');
    $this->post(route('admin.rubriques.enregistrer', [$this->site, 'equipements']), ($this->equipement)('cantine'))->assertSessionHasNoErrors();
    $collee($this->get($rubrique), 'Publier');
    $collee($this->get(route('admin.rubriques.index')), 'Publier');

    $adresse = route('admin.formations.preparer', [$this->site, 'creer']);
    $preuve = lirePage($this->get($adresse)->assertOk()->assertDontSeeText($avis))->querySelector('input[name="preuve"]')->getAttribute('value');
    $collee($this->post($adresse, ['geste' => 'apercu', 'preuve' => $preuve, 'cycle' => 'primaire', 'titre' => 'Initiation', 'source_origin' => 'declaration_ecole',
        'date' => $this->jour, 'source_reference' => 'Appel de la direction']), 'Publier');

    ($this->confirmer)();
    ($this->interne)()->get(route('admin.rubriques.site', [$this->site, 'equipements']))->assertOk()
        ->assertSeeText('Tenue par l’école')->assertSeeText('attend le oui de l’école')->assertDontSeeText('redescendra');
    $this->actingAs($this->mandat->user)->get(route('ecole.page.rubrique', [700406, 'equipements']))->assertOk()->assertDontSeeText('redescendra');
});

test('la page « Méthode » explique les quatre niveaux, sans en faire un agrément', function () {
    $this->get('/methode/')->assertOk()
        ->assertSeeTextInOrder(['Ajoutée par NTanova', 'Vue sur place', 'Vérifiée avec l’école', 'Tenue par l’école'])
        ->assertSeeText('Déclarée par l’école')->assertDontSeeText('fficielle par')->assertDontSeeText('n’a encore rien confirmé');
});

test('noter puis annuler un oui rouvre le haut du dossier, avec la phrase, la pastille et le chemin du retour', function () {
    $depart = ($this->dossier)().'?'.http_build_query(['ecoles' => ['recherche' => 'Exemple']]);
    $formulaire = fn (string $adresse, string $fin) => array_find(iterator_to_array(lirePage(($this->interne)()->get($adresse)->assertOk())->querySelectorAll('#niveau form')), fn ($f): bool => str_contains($f->getAttribute('action'), $fin));
    $noter = $formulaire($depart, '/oui');
    $champs = ['preuve' => $noter->querySelector('input[name="preuve"]')->getAttribute('value')] + $this->oui;
    $cible = $this->post($noter->getAttribute('action'), $champs)->assertSessionHasNoErrors()->headers->get('Location');
    expect($cible)->not->toContain('#');
    $page = lirePage($this->get($cible)->assertOk()->assertSeeText('C’est noté.'));
    expect($page->querySelector('.niveau-dossier')->textContent)->toContain('Vérifiée avec l’école')->and($page->querySelector('.retour-a-traiter a')->getAttribute('href'))->toContain('recherche=Exemple');

    $annuler = $formulaire($cible, '/annuler')->getAttribute('action');
    $cible = $this->post($annuler, ['motif' => 'Mauvaise école notée'])->assertSessionHasNoErrors()->headers->get('Location');
    expect($cible)->not->toContain('#')->and(lirePage($this->get($cible)->assertOk()->assertSeeText('Ce oui ne compte plus. La page dit maintenant « Ajoutée par NTanova ».'))->querySelector('.retour-a-traiter a')->getAttribute('href'))->toContain('recherche=Exemple');
});

test('les signes publics distinguent une confirmation de la gestion, sans attribuer un signe à une simple visite', function () {
    $ligne = fn () => lirePage($this->get('/ecoles/')->assertOk())->querySelector('#site-700406');
    expect($ligne()->querySelector('.signe-page'))->toBeNull();
    $this->site->forceFill(['surveyed_at' => '2026-12-22 09:00:00'])->save();
    expect($ligne()->querySelector('.signe-page'))->toBeNull();

    ($this->noter)()->assertSessionHasNoErrors();
    $livre = $ligne()->querySelector('.signe-page');
    expect($livre->getAttribute('popovertarget'))->toBe('mention-verifiee')
        ->and($livre->querySelector('img')->getAttribute('src'))->toEndWith('/livre.svg');

    ($this->confirmer)();
    $page = lirePage($this->get('/ecoles/')->assertOk());
    $papillon = $page->querySelector('#site-700406 .signe-page');
    expect($papillon->querySelector('img')->getAttribute('src'))->toEndWith('/papillon.svg')
        ->and($page->getElementById($papillon->getAttribute('popovertarget'))->textContent)->toContain('Page gérée par l’école')
        ->and($page->querySelectorAll('#site-700406 .signe-page'))->toHaveCount(1);
});
