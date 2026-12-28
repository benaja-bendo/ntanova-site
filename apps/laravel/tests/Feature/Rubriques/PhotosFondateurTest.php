<?php

use App\Actions\Rubriques\ConstaterRubrique;
use App\Actions\Rubriques\PhotoRetiree;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusMedia;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\SchoolReportPhoto;
use App\Models\User;
use App\Support\AdressesEcole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * Une école sans compte : le fondateur habilité publie une photo seul, après avoir vu son cadrage.
 * Une photo de relevé reste privée tant que personne ne la choisit.
 */

beforeEach(function () {
    Storage::fake('local');
    config(['espaces.disque' => 'local']);
    $this->site = Campus::factory()->publiee()->create(['public_slug' => 'atelier', 'public_number' => 700306, 'city' => 'Ouesso']);
    $this->site->institution->update(['name' => 'Atelier des métiers fictif']);
    $this->fondateur = agentInterne('fondateur');
    $this->actingAs($this->fondateur)->withSession(preuveDeSecondFacteur($this->fondateur));
    $this->rubrique = route('admin.rubriques.site', [$this->site, 'photos']);
    $this->page = $this->site->adressePublique().'/';
    $this->photo = ['kind' => 'cover', 'droit' => 'ecole', 'source' => 'Envoyée par le directeur', 'controle_personnes' => '1'];
    $this->envoyer = fn (array $champs = []): TestResponse => $this->from($this->rubrique)
        ->post(route('admin.rubriques.enregistrer', [$this->site, 'photos']), $champs + $this->photo + ['fichier' => creerImageTest()]);
    $this->retirer = fn (CampusMedia $media): TestResponse => $this->post(route('admin.rubriques.retirer', [$this->site, 'photos']), ['cible' => $media->id]);
    $this->publier = fn (CampusSectionProposal $item, array $champs = []): TestResponse => $this->from($this->rubrique)
        ->post(route('admin.rubriques.publier-fondateur', [$this->site, $item]), $champs + ['revision' => $item->revision, 'motif' => 'Photo reçue', 'confirmer' => '1']);
    $this->enAttente = fn (): CampusSectionProposal => CampusSectionProposal::query()->where('status', 'envoyee')->sole();
});

/** Un relevé rattaché au site, avec ses photos privées. */
function releveAvecPhotos(?Campus $site, array $roles = ['signboard'], array $releve = []): SchoolReport
{
    $rapport = SchoolReport::factory()->create($releve + ['origin' => 'relais', 'status' => 'rattache', 'campus_id' => $site?->id, 'school_name' => 'Atelier des métiers', 'evidence' => ['numeroEnseigne' => '066000001']]);
    foreach ($roles as $role) {
        $octets = file_get_contents(creerImageTest()->getPathname());
        $chemin = 'releves/'.Str::uuid().'.png';
        Storage::disk('local')->put($chemin, $octets);
        (new SchoolReportPhoto)->forceFill([
            'id' => (string) Str::uuid(), 'school_report_id' => $rapport->id, 'role' => $role, 'path' => $chemin, 'sha256' => hash('sha256', $octets),
            'mime' => 'image/png', 'size' => strlen($octets), 'width' => 640, 'height' => 480, 'taken_at' => '2026-12-05T09:30:00.000Z', 'subjects' => [],
        ])->save();
    }

    return $rapport->load('photos');
}

it('publie seul une couverture : cadrage d’abord, puis la fiche, la liste et le partage, et plus rien après le retrait', function () {
    $this->get($this->page)->assertOk()->assertSee('/partage/ecoles/atelier-700306.png')->assertDontSee('photo-couverture', false);
    $reponse = ($this->envoyer)()->assertSessionHasNoErrors();
    $item = CampusSectionProposal::sole();
    $reponse->assertRedirect($this->rubrique.'#cadrage-'.$item->id);

    // Rien n'est public avant que le cadrage soit relu.
    $this->assertDatabaseCount('campus_media', 0);
    $this->get($this->rubrique)->assertOk()->assertSee('id="cadrage-'.$item->id.'"', false)
        ->assertSeeTextInOrder(['À publier', 'Sur la page, à l’ordinateur', 'Sur la page, au téléphone', 'Donnée par l’école pour sa page', 'Envoyée par le directeur', 'Publier', 'Annuler']);
    ($this->publier)($item)->assertRedirect($this->rubrique)->assertSessionHasNoErrors();

    $media = CampusMedia::sole();
    expect($item->refresh()->only(['status', 'founder_exception', 'decided_by', 'published_by']))
        ->toBe(['status' => 'diffusee', 'founder_exception' => true, 'decided_by' => $this->fondateur->id, 'published_by' => $this->fondateur->id])
        ->and($media->only(['kind', 'source', 'taken_at']))->toBe(['kind' => 'cover', 'source' => 'assistee', 'taken_at' => null])
        ->and(Storage::disk('local')->allFiles('media/propositions'))->toBe([]);

    $images = collect(['grand', 'apercu', 'vignette'])->mapWithKeys(fn (string $taille): array => [$taille => route('annuaire.media', [700306, $media->public_code, $taille], false)]);
    $partage = '/partage/photos/700306/'.$media->public_code.'.jpg';
    $html = $this->get($this->page)->assertOk()->assertSee('photo-couverture', false)->assertSee($images['apercu'])
        ->assertSee('property="og:image" content="'.url($partage).'"', false)->assertDontSee('Envoyée par le directeur')->getContent();
    // Une façade se lit sur la fiche ; la liste garde un seul repère, le logo ou le dessin de la famille.
    $this->get('/ecoles/?q=atelier')->assertOk()->assertDontSee($media->public_code);
    foreach (['grand' => [640, 480], 'apercu' => [640, 480], 'vignette' => [144, 144]] as $taille => $dimensions) {
        $octets = $this->get($images[$taille])->assertOk()->assertHeader('Content-Type', 'image/webp');
        $lu = $taille === 'vignette' ? $octets->getContent() : file_get_contents($octets->baseResponse->getFile()->getPathname());
        expect(array_slice(getimagesizefromstring($lu), 0, 2))->toBe($dimensions);
    }
    expect(array_slice(getimagesizefromstring($this->get($partage)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->getContent()), 0, 2))->toBe([1200, 630]);

    // Le contrôle automatique lit la vraie page : « En ligne ».
    Http::fake([$this->page => Http::response($html), '*' => Http::response('', 200, ['Content-Type' => 'image/webp'])]);
    expect(app(ConstaterRubrique::class)->handle($item))->toBeTrue();

    ($this->retirer)($media)->assertSessionHas('status', 'Retrait prêt, pas encore fait. Confirme-le plus bas.');
    $this->get($this->rubrique)->assertOk()->assertSeeTextInOrder(['Retrait à confirmer', 'Retirer de la page', 'Annuler']);
    $this->get($this->page)->assertOk()->assertSee($media->public_code);
    ($this->publier)(($this->enAttente)(), ['motif' => 'Photo ancienne'])->assertSessionHasNoErrors();
    foreach ([...$images->values(), $partage] as $adresse) {
        $this->get($adresse)->assertNotFound();
    }
    $this->get($this->page)->assertOk()->assertDontSee($media->public_code)->assertSee('/partage/ecoles/atelier-700306.png');
    $this->get('/ecoles/?q=atelier')->assertOk()->assertDontSee($media->public_code);
});

it('publie seul une photo de galerie ou un logo, puis le retire', function (string $genre) {
    ($this->envoyer)(['kind' => $genre])->assertSessionHasNoErrors();
    ($this->publier)(($this->enAttente)())->assertSessionHasNoErrors();
    $media = CampusMedia::sole();
    $this->get($this->page)->assertOk()->assertSee($media->public_code)->assertDontSee('photo-couverture', false)->assertSee('/partage/ecoles/atelier-700306.png');
    ($this->retirer)($media)->assertSessionHasNoErrors();
    ($this->publier)(($this->enAttente)())->assertSessionHasNoErrors();
    $this->get($this->page)->assertOk()->assertDontSee($media->public_code);
})->with(['gallery', 'logo']);

it('n’ouvre ce droit qu’au fondateur, et seulement tant que personne ne représente l’école', function (Closure $changer, int $statut) {
    ($this->envoyer)()->assertSessionHasNoErrors();
    $item = CampusSectionProposal::sole();
    $changer->call($this, $this->site);
    $reponse = ($this->publier)($item);
    $statut === 302 ? $reponse->assertSessionHasErrors('representation') : $reponse->assertStatus($statut);
    $this->assertDatabaseCount('campus_media', 0);
    expect($item->refresh()->status)->toBe('envoyee')->and(Storage::disk('local')->allFiles('media/propositions'))->toHaveCount(2);
})->with([
    'un compte d’école' => [fn (Campus $site) => SchoolMembership::factory()->directeurDuSite($site)->create(), 302],
    'une invitation' => [fn (Campus $site) => SchoolInvitation::factory()->directeurDuSite($site)->create(), 302],
    'un administrateur' => [function () {
        $admin = agentInterne('administrateur');
        $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin));
    }, 403],
    'un autre fondateur' => [function () {
        $autre = agentInterne('fondateur');
        $this->actingAs($autre)->withSession(preuveDeSecondFacteur($autre));
    }, 403],
]);

it('demande le droit et l’origine d’une photo, et refuse une image floue ou déjà envoyée', function (array $champs, string $message) {
    $this->followingRedirects();
    ($this->envoyer)($champs)->assertOk()->assertSeeText($message)->assertSee('<option value="cover" selected>', false);
    $this->assertDatabaseCount('campus_section_proposals', 0);
    expect(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'droit absent' => [['droit' => ''], 'Il manque la raison pour laquelle cette photo peut paraître.'],
    'droit inventé' => [['droit' => 'google'], 'Il manque la raison pour laquelle cette photo peut paraître.'],
    'origine absente' => [['source' => ' '], 'Il manque l’origine de cette photo'],
    'contrôle oublié' => [['controle_personnes' => ''], 'Il manque la confirmation : aucun enfant ni personne reconnaissable n’apparaît'],
    'image minuscule' => [fn () => ['fichier' => creerImageTest('petite.png', 120, 90)], 'Cette image est trop petite (120 × 90 pixels)'],
]);

it('ne prépare ni ne publie deux fois la même photo', function () {
    $octets = creerImageTest()->getPathname();
    $meme = fn (): array => ['fichier' => tap(creerImageTest(), fn ($f) => copy($octets, $f->getPathname()))];
    ($this->envoyer)($meme())->assertSessionHasNoErrors();
    ($this->envoyer)($meme())->assertSessionHasErrors(['fichier' => 'Cette photo est déjà envoyée : elle attend plus bas, dans le suivi.']);
    $item = CampusSectionProposal::sole();
    ($this->publier)($item)->assertSessionHasNoErrors();
    ($this->publier)($item)->assertSessionHasNoErrors();
    ($this->envoyer)($meme())->assertSessionHasErrors(['fichier' => 'Cette photo est déjà sur la page.']);
    $this->assertDatabaseCount('campus_media', 1);
    expect(Storage::disk('local')->allFiles())->toHaveCount(2);
});

it('garde les fichiers quand la publication échoue en route, et les retrouve au deuxième essai', function () {
    ($this->envoyer)()->assertSessionHasNoErrors();
    $item = CampusSectionProposal::sole();
    CampusSectionProposal::updating(fn () => throw new RuntimeException('coupure'));
    ($this->publier)($item)->assertServerError();
    CampusSectionProposal::flushEventListeners();
    $this->assertDatabaseCount('campus_media', 0);
    ($this->publier)($item)->assertSessionHasNoErrors();
    $this->get(route('annuaire.media', [700306, CampusMedia::sole()->public_code, 'grand']))->assertOk();
});

it('propose les photos d’un relevé rattaché, sans en publier une seule sans choix', function () {
    $releve = releveAvecPhotos($this->site, ['signboard', 'building', 'brochure']);
    [$enseigne, $batiment, $prospectus] = collect(['signboard', 'building', 'brochure'])->map(fn (string $r) => $releve->photos->firstWhere('role', $r))->all();
    $choisir = fn (SchoolReportPhoto $photo, array $champs): TestResponse => $this->post(route('admin.rubriques.photo-releve', [$this->site, $photo]), $champs);
    $this->get($this->rubrique)->assertOk()->assertSeeText('Photos prises par le relais')->assertSeeText('Prise sur place le 5 décembre 2026')
        ->assertSee(route('admin.rubriques.photo-releve', [$this->site, $batiment]))->assertDontSee(route('admin.rubriques.photo-releve', [$this->site, $prospectus]));
    $this->get($this->page)->assertOk()->assertDontSee('photo-couverture', false);

    $choisir($batiment, ['kind' => 'gallery'])->assertRedirect($this->rubrique.'#releve-'.$batiment->id)->assertSessionHasErrors('releve-'.$batiment->id);
    $choisir($prospectus, ['kind' => 'cover', 'controle_personnes' => '1'])->assertNotFound();
    $this->assertDatabaseCount('campus_section_proposals', 0);

    $choisir($enseigne, ['kind' => 'cover', 'controle_personnes' => '1'])->assertSessionHasNoErrors();
    $item = ($this->enAttente)();
    // Choisie, puis en ligne, elle n'est plus offerte ; un deuxième appui sur le bouton ne fait pas deux demandes.
    $offre = route('admin.rubriques.photo-releve', [$this->site, $enseigne]);
    $this->get($this->rubrique)->assertOk()->assertSeeText('Regarde l’enseigne.')->assertSeeText('Prise par NTanova ou par un relais · Relevé sur place du 5 décembre 2026')->assertDontSee($offre);
    $choisir($enseigne, ['kind' => 'cover', 'controle_personnes' => '1'])->assertSessionHasErrors(['releve-'.$enseigne->id => 'Cette photo est déjà envoyée : elle attend plus bas, dans le suivi.']);
    ($this->publier)($item)->assertSessionHasNoErrors();
    $this->get($this->rubrique)->assertOk()->assertDontSee($offre);
    expect(CampusMedia::sole()->only(['source', 'kind']))->toBe(['source' => 'terrain', 'kind' => 'cover'])
        ->and($enseigne->refresh()->octets())->not->toBeNull();
    $this->get($this->page)->assertOk()->assertSeeText('Photo prise sur place le 5 décembre 2026.')->assertDontSee($releve->id)->assertDontSee('066000001');

    // Le bâtiment n'a pas de numéro lisible : aucun avertissement.
    $choisir($batiment, ['kind' => 'gallery', 'controle_personnes' => '1'])->assertSessionHasNoErrors();
    $this->get($this->rubrique)->assertOk()->assertDontSeeText('Regarde l’enseigne.')->assertDontSeeText('Photos prises par le relais');

    // Retirée de la page, la photo de l'enseigne redevient libre.
    ($this->retirer)(CampusMedia::sole())->assertSessionHasNoErrors();
    ($this->publier)(CampusSectionProposal::query()->where('operation', 'retirer')->sole())->assertSessionHasNoErrors();
    $this->get($this->rubrique)->assertOk()->assertSee($offre);
});

it('ne montre jamais la photo d’un relevé qui n’est pas rattaché à ce site', function (Closure $releve) {
    $photo = $releve->call($this)->photos->sole();
    $this->get($this->rubrique)->assertOk()->assertDontSeeText('Photos prises par le relais');
    $this->post(route('admin.rubriques.photo-releve', [$this->site, $photo]), ['kind' => 'cover', 'controle_personnes' => '1'])->assertNotFound();
    $this->assertDatabaseCount('campus_section_proposals', 0);
})->with([
    'autre site' => [fn () => releveAvecPhotos(Campus::factory()->publiee()->create())],
    'à examiner' => [fn () => releveAvecPhotos(null, releve: ['status' => 'soumis'])],
    'le mien' => [fn () => releveAvecPhotos($this->site, releve: ['author_id' => $this->fondateur->id])],
]);

it('fait paraître la photo choisie avec la première publication de la page', function () {
    $brouillon = Campus::factory()->create(['city' => 'Ouesso', 'public_number' => null, 'public_slug' => null]);
    CampusCycle::factory()->for($brouillon)->create(['cycle' => 'technique']);
    $photo = releveAvecPhotos($brouillon)->photos->sole();
    $rubrique = route('admin.rubriques.site', [$brouillon, 'photos']);
    $voir = route('admin.catalogue.publier.voir', $brouillon);
    $this->get($rubrique)->assertOk()->assertSeeText('Utiliser comme couverture');
    $this->post(route('admin.rubriques.photo-releve', [$brouillon, $photo]), ['kind' => 'cover', 'controle_personnes' => '1'])
        ->assertSessionHas('status', 'Photo prête. Elle paraîtra avec la première publication de la page.');
    $item = ($this->enAttente)();
    $this->get($rubrique)->assertOk()->assertDontSeeText('Publier')
        ->assertSeeInOrder(['Paraîtra avec la page', 'Cette photo paraîtra avec la première publication de la page.', $voir, 'Préparer la première publication', 'Annuler']);
    $this->get($voir)->assertOk()->assertSee(route('admin.rubriques.apercu', [$brouillon, $item]))->assertDontSeeText('Aucune photographie publique autorisée');
    $this->post(route('admin.catalogue.publier.preparer', $brouillon), [
        'source_origin' => 'relais', 'source_label' => 'Relevé accepté', 'scope_note' => 'Page du site', 'reason' => 'Première page', 'propositions' => [$item->id],
    ])->assertSessionHasNoErrors();
    $this->get($voir)->assertOk()->assertSeeTextInOrder(['Ce que dira la page', 'Photo de couverture', 'Regarde l’enseigne.', 'Publier cette page', 'Les photos du relevé que tu n’as pas choisies.']);
    $this->post(route('admin.catalogue.publier.decider', [$brouillon, CampusPublicationProposal::sole()]), ['revision' => 1, 'confirmer' => '1', 'mode_fondateur' => '1'])->assertSessionHasNoErrors();
    expect($brouillon->refresh()->publication)->toBe(Publication::Publiee);
    $this->get($brouillon->adressePublique().'/')->assertOk()->assertSeeText('Photo prise sur place le 5 décembre 2026.');
});

it('cache aussitôt une photo partout quand son retrait est urgent', function () {
    ($this->envoyer)()->assertSessionHasNoErrors();
    ($this->publier)(($this->enAttente)())->assertSessionHasNoErrors();
    $media = CampusMedia::sole();
    $adresses = [route('annuaire.media', [700306, $media->public_code, 'vignette']), '/partage/photos/700306/'.$media->public_code.'.jpg'];
    array_map(fn (string $a) => $this->get($a)->assertOk(), $adresses);

    app(ProposerRubrique::class)->retirerEnUrgence($this->fondateur, $this->site->id, 'photos', $media->id, 'Un enfant se voit', null);
    array_map(fn (string $a) => $this->get($a)->assertNotFound(), $adresses);
    $this->get('/ecoles/?q=atelier')->assertOk()->assertDontSee($media->public_code);
    $this->get($this->page)->assertOk()->assertDontSee($media->public_code);
});

it('ne remet pas seul en ligne une photo retirée en urgence, même avec d’autres zones cachées', function (bool $masquee) {
    $image = file_get_contents(creerImageTest()->getPathname());
    $envoyer = function () use ($image): CampusSectionProposal {
        $fichier = UploadedFile::fake()->createWithContent('photo.png', $image);
        ($this->envoyer)(['fichier' => $fichier])->assertSessionHasNoErrors();

        return ($this->enAttente)();
    };
    ($this->publier)($envoyer())->assertSessionHasNoErrors();
    $media = CampusMedia::sole();
    $retrait = app(ProposerRubrique::class)->retirerEnUrgence($this->fondateur, $this->site->id, 'photos', $media->id, 'Un enfant se voit', null);
    $autre = agentInterne();
    app(SuivreRubrique::class)->agir($autre, $this->site->id, $retrait->id, null, ['geste' => 'approuver', 'revision' => 1]);
    app(PublierRubrique::class)->handle($autre, $this->site->id, $retrait->id, 2);

    $revient = $envoyer();
    if ($masquee) {
        $this->post(route('admin.rubriques.masques', [$this->site, $revient]), ['revision' => 1, 'zones' => '[[0.1,0.1,0.5,0.5]]'])->assertSessionHasNoErrors();
    }
    ($this->publier)($revient->refresh())->assertSessionHasErrors(['demande' => PhotoRetiree::A_DEUX]);
    expect(CampusMedia::query()->actifs()->count())->toBe(0);
    // Une autre personne la relit et la publie.
    app(SuivreRubrique::class)->agir($autre, $this->site->id, $revient->id, null, ['geste' => 'approuver', 'revision' => $revient->revision]);
    app(PublierRubrique::class)->handle($autre, $this->site->id, $revient->id, $revient->refresh()->revision);
    expect(CampusMedia::query()->actifs()->count())->toBe(1);
})->with(['telle quelle' => false, 'avec une zone cachée' => true]);

it('avertit l’école puis NTanova quand une photo retirée à la demande d’une personne revient', function (bool $surDemande) {
    $image = file_get_contents(creerImageTest()->getPathname());
    $envoyer = function () use ($image): void {
        ($this->envoyer)(['fichier' => UploadedFile::fake()->createWithContent('photo.png', $image)])->assertSessionHasNoErrors();
    };
    $envoyer();
    ($this->publier)(($this->enAttente)())->assertSessionHasNoErrors();
    $retrait = app(ProposerRubrique::class)->retirerEnUrgence($this->fondateur, $this->site->id, 'photos', CampusMedia::sole()->id, $surDemande ? CampusSectionProposal::SUR_DEMANDE.' La direction l’a confirmé.' : 'Photo floue', null);
    $autre = agentInterne();
    app(SuivreRubrique::class)->agir($autre, $this->site->id, $retrait->id, null, ['geste' => 'approuver', 'revision' => 1]);
    app(PublierRubrique::class)->handle($autre, $this->site->id, $retrait->id, 2);
    $phrase = 'Cette photo a été retirée à la demande d’une personne.';

    $mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $envoyer();
    $revient = CampusSectionProposal::query()->where('status', 'a_confirmer')->sole();
    $voir = fn (User $qui, string $adresse, bool $interne) => $this->actingAs($qui)->withSession($interne ? preuveDeSecondFacteur($qui) : [])->get($adresse)->assertOk()->{$surDemande ? 'assertSeeText' : 'assertDontSeeText'}($phrase);
    $voir($mandat->user, AdressesEcole::maPage($this->site, $mandat), false);
    $voir($this->fondateur, $this->rubrique, true);
    // Seule, la personne qui l'a écrite ne la publie pas.
    expect(fn () => app(PublierRubrique::class)->handle($this->fondateur, $this->site->id, $revient->id, 1))->toThrow(ValidationException::class);

    // L'école avec son compte, puis NTanova : deux personnes.
    app(SuivreRubrique::class)->agir($mandat->user, $this->site->id, $revient->id, $mandat->id, ['geste' => 'confirmer', 'revision' => 1]);
    $voir($this->fondateur, $this->rubrique, true);
    app(PublierRubrique::class)->handle($this->fondateur, $this->site->id, $revient->id, 2);
    expect(CampusMedia::query()->actifs()->count())->toBe(1);
})->with(['demande d’une personne' => true, 'autre raison' => false]);

it('refuse la même personne seule, même si la demande est déjà acceptée', function () {
    $image = file_get_contents(creerImageTest()->getPathname());
    $fichier = fn (): UploadedFile => UploadedFile::fake()->createWithContent('photo.png', $image);
    ($this->envoyer)(['fichier' => $fichier()])->assertSessionHasNoErrors();
    ($this->publier)(($this->enAttente)())->assertSessionHasNoErrors();
    app(ProposerRubrique::class)->retirerEnUrgence($this->fondateur, $this->site->id, 'photos', CampusMedia::sole()->id, 'Un enfant se voit', null);
    CampusSectionProposal::query()->where('operation', 'retirer')->sole()->forceFill(['status' => 'diffusee', 'decided_by' => agentInterne()->id, 'decided_at' => now(), 'published_by' => agentInterne()->id, 'published_at' => now()])->save();
    CampusMedia::sole()->forceFill(['retired_at' => now()])->save();

    ($this->envoyer)(['fichier' => $fichier()])->assertSessionHasNoErrors();
    $revient = ($this->enAttente)();
    expect(fn () => app(SuivreRubrique::class)->agir($this->fondateur, $this->site->id, $revient->id, null, ['geste' => 'approuver', 'revision' => 1]))->toThrow(HttpException::class);
    ($this->publier)($revient)->assertSessionHasErrors(['demande' => PhotoRetiree::A_DEUX]);
    // Acceptée par une autre personne : l'auteur ne publie toujours pas.
    app(SuivreRubrique::class)->agir(agentInterne(), $this->site->id, $revient->id, null, ['geste' => 'approuver', 'revision' => 1]);
    expect(fn () => app(PublierRubrique::class)->handle($this->fondateur, $this->site->id, $revient->id, 2))->toThrow(HttpException::class)
        ->and(CampusMedia::query()->actifs()->count())->toBe(0);
});

it('cache une zone d’une photo de relevé sans toucher au relevé', function () {
    $releve = releveAvecPhotos($this->site);
    $photo = $releve->photos->first();
    $avant = Storage::disk('local')->get($photo->path);
    $this->post(route('admin.rubriques.photo-releve', [$this->site, $photo->id]), ['kind' => 'cover', 'controle_personnes' => '1'])->assertSessionHasNoErrors();

    $item = CampusSectionProposal::query()->sole();
    $this->post(route('admin.rubriques.masques', [$this->site, $item]), ['revision' => 1, 'zones' => '[[0.1,0.1,0.5,0.5]]'])->assertSessionHasNoErrors();
    expect($item->refresh()->payload['masques'])->toHaveCount(1);

    expect(Storage::disk('local')->get($photo->path))->toBe($avant);
});
