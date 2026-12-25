<?php

use App\Actions\Pages\AccordDePublication;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use Illuminate\Testing\TestResponse;

/* Un retrait urgent cache aussitôt. Quand il prend fin, chacun lit ce que les familles voient vraiment. */

beforeEach(function () {
    $this->travelTo(now('Africa/Brazzaville')->setTime(10, 0));
    $this->site = Campus::factory()->publiee()->create(['public_number' => 700630, 'public_slug' => 'baobabs', 'city' => 'Brazzaville', 'signboard_phone' => '242060000022', 'public_phone' => '242060000011', 'public_phone_agreed_on' => '2026-12-01']);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->decideur = agentInterne('decideur');
    $this->publieur = agentInterne('publication');
    $this->urgence = function (string $rubrique = 'telephone', string $cible = '242060000011'): CampusSectionProposal {
        $this->travel(1)->minutes();
        $item = app(ProposerRubrique::class)->retirerEnUrgence($this->direction->user, $this->site->id, $rubrique, $cible, 'Raison fictive', $this->direction->id);
        $this->travel(1)->minutes();

        return $item;
    };
    // Un numéro donné par l'école, déjà vérifié : il ne reste qu'à le publier.
    $this->verifie = fn (string $numero, int $edition = 1): PublicationAgreement => PublicationAgreement::factory()->for($this->site)->create([
        'membership_id' => $this->direction->id, 'membership_revision' => $this->direction->fresh()->revision, 'author_id' => $this->direction->user_id, 'section' => RubriquePublique::Telephone,
        'edition' => $edition, 'status' => 'verifie', 'verified_by' => $this->decideur->id, 'verified_at' => now(), 'payload' => ['numero' => $numero],
    ]);
    $this->publier = function (PublicationAgreement $accord): PublicationAgreement {
        $accord = $accord->fresh();
        $accord->forceFill(['fingerprint' => $accord->empreinte()])->save();
        app(AccordDePublication::class)->traiter($this->publieur, $accord->id, 'publier', $accord->revision);

        return $accord->fresh();
    };
    $this->photo = fn (string $genre = 'cover'): CampusMedia => CampusMedia::factory()->for($this->site)->create(['institution_id' => null, 'kind' => $genre]);
    $this->refuser = fn (CampusSectionProposal $item): TestResponse => ouvrirEnInterne($this->decideur, route('admin.rubriques.index'))
        && $this->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'refuser', 'revision' => $item->revision, 'message' => 'Le numéro est juste.', 'retour' => 'index'])
            ->assertSessionHasNoErrors() ? $this->get(route('admin.rubriques.index')) : null;
    $this->ecole = fn (string $route): TestResponse => $this->flushSession()->actingAs($this->direction->user)->get(route($route, 700630))->assertOk();
});

test('refuser le retrait d’un numéro dit avant, après et à l’école que les familles le revoient', function () {
    $item = ($this->urgence)();
    ouvrirEnInterne($this->decideur, route('admin.rubriques.index'))->assertOk()
        ->assertSeeText('Si tu refuses, le numéro +242 06 000 00 11 est de nouveau visible des familles, tout de suite.');

    ($this->refuser)($item)->assertSeeText('Retrait refusé. Le numéro +242 06 000 00 11 est de nouveau visible des familles.')
        ->assertDontSeeText('La page publique ne change pas');

    $this->get($this->site->adressePublique().'/')->assertSee('tel:+242060000011', false);
    foreach (['ecole.page.hub', 'ecole.page.espace'] as $ecran) {
        ($this->ecole)($ecran)->assertSeeText('Le numéro +242 06 000 00 11 est de nouveau visible des familles.')->assertDontSeeText('n’a pas publié ce changement');
    }
    // Une demande plus pressante prend la tête de l'accueil : la phrase se lit encore, plus bas.
    SchoolEnquiry::factory()->for($this->site)->create();
    ($this->ecole)('ecole.page.espace')->assertSeeText('Une question attend votre réponse')->assertSeeText('Le numéro +242 06 000 00 11 est de nouveau visible des familles.');
});

test('la même règle vaut pour une photo, et pour un retrait que l’école reprend', function () {
    $photo = ($this->photo)();
    $item = ($this->urgence)('photos', $photo->id);
    ouvrirEnInterne($this->decideur, route('admin.rubriques.index'))->assertSeeText('Si tu refuses, la photo est de nouveau visible des familles, tout de suite.');
    ($this->refuser)($item)->assertSeeText('Retrait refusé. La photo est de nouveau visible des familles.');
    ($this->ecole)('ecole.page.hub')->assertSeeText('La photo est de nouveau visible des familles.');

    $repris = ($this->urgence)('photos', $photo->id);
    $rubrique = route('ecole.page.rubrique', [700630, 'photos-et-logo']);
    $this->flushSession()->actingAs($this->direction->user)->get($rubrique)->assertSeeText('Si vous retirez cette demande, la photo est de nouveau visible des familles, tout de suite.');
    $this->from($rubrique)->followingRedirects()->post(route('ecole.page.rubrique.agir', [700630, $repris]), ['geste' => 'annuler', 'revision' => $repris->revision])
        ->assertSeeText('Demande retirée. La photo est de nouveau visible des familles.');
});

test('rien n’est annoncé quand rien ne revient', function () {
    $photo = ($this->photo)();
    $item = ($this->urgence)('photos', $photo->id);
    $photo->forceFill(['retired_at' => now()])->save();

    ouvrirEnInterne($this->decideur, route('admin.rubriques.index'))->assertDontSeeText('de nouveau visible');
    ($this->refuser)($item)->assertSeeText('La page publique ne change pas.')->assertDontSeeText('de nouveau visible');
});

test('un nouveau numéro publié ferme le retrait encore ouvert, avec sa trace', function (string $etat) {
    $item = ($this->urgence)();
    if ($etat === 'acceptee') {
        app(SuivreRubrique::class)->agir($this->decideur, $this->site->id, $item->id, null, ['geste' => 'approuver', 'revision' => $item->revision]);
    }
    $nouveau = ($this->publier)(($this->verifie)('242060000033'));

    expect($item->refresh()->status)->toBe('remplacee')->and($item->etat())->toBe('Remplacée par le nouveau numéro publié')
        ->and($item->etat(true))->toBe('Remplacée par le nouveau numéro publié');
    ($this->ecole)('ecole.page.hub')->assertSeeText('+242 06 000 00 33')->assertDontSeeText('Attend NTanova')->assertDontSeeText('attend NTanova');
    ($this->ecole)('ecole.page.historique')->assertSeeText('Remplacée par le nouveau numéro publié');
    ouvrirEnInterne($this->decideur, route('admin.historique', ['circuit' => 'rubriques']))->assertSeeText('Remplacée par le nouveau numéro publié');

    // Une décision prise trop tard ne rouvre rien.
    expect(fn () => app(SuivreRubrique::class)->agir($this->decideur, $this->site->id, $item->id, null, ['geste' => 'refuser', 'revision' => $item->revision, 'message' => 'Trop tard.']))->toThrow(Exception::class);
    $this->get($this->site->adressePublique().'/')->assertSee('tel:+242060000033', false)->assertDontSee(['06 000 00 11', '242060000011', '06 000 00 22', '242060000022']);
    expect($nouveau->status)->toBe('diffuse');
})->with(['pas encore relu' => 'envoyee', 'déjà accepté' => 'acceptee']);

test('le numéro retiré en urgence ne revient jamais par l’enseigne, même quand le nouveau s’arrête', function () {
    $this->site->forceFill(['signboard_phone' => '242060000011'])->save();
    ($this->urgence)();
    $nouveau = ($this->publier)(($this->verifie)('242060000033'));

    app(AccordDePublication::class)->retirer($this->direction->user, $this->direction->id, $this->site->id, RubriquePublique::Telephone, $nouveau->id, $nouveau->revision);
    $this->get($this->site->adressePublique().'/')->assertOk()->assertDontSee(['tel:', '242060000011', '06 000 00 11'], false);
});

test('un autre numéro donné avant le retrait le ferme aussi ; un retrait de photo reste ouvert', function () {
    $avant = ($this->verifie)('242060000033');
    $numero = ($this->urgence)();
    $photo = ($this->urgence)('photos', ($this->photo)()->id);

    ($this->publier)($avant);

    expect($numero->refresh()->status)->toBe('remplacee')->and($photo->refresh()->status)->toBe('envoyee');
});
