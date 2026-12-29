<?php

use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;
use Dom\HTMLDocument;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Admin/demandes.php';

/*
 * Le « Mot de la direction » vient de la direction : tant que l'école n'a pas de compte, NTanova ne propose pas de l'écrire.
 * Un mot déjà en ligne reste, et se retire.
 */

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->create(['public_number' => 700710, 'public_slug' => 'sans-compte']);
    $this->fondateur = agentInterne('fondateur');
    $this->actingAs($this->fondateur)->withSession(preuveDeSecondFacteur($this->fondateur));
    $this->mot = ['statement_body' => 'Bienvenue dans notre école fictive.', 'statement_stated_on' => ContenuRubrique::jour(), 'source_reference' => 'Appel fictif'];
    $this->adresse = route('admin.rubriques.site', [$this->site, 'mot_direction']);
});

test('aucun écran ne propose d’écrire le mot d’une école sans compte, et l’envoi direct est refusé', function () {
    $dossierHtml = $this->get(route('admin.catalogue.site', $this->site))->assertOk()->getContent();
    expect(HTMLDocument::createFromString($dossierHtml, LIBXML_NOERROR)->querySelector('[data-bloc="familles"]')->textContent)->not->toContain('Mot de la direction');
    $this->get(route('admin.rubriques.ma-page', $this->site))->assertOk()->assertDontSeeText('Mot de la direction');
    $this->get(route('admin.rubriques.site', [$this->site, 'identite']))->assertOk()->assertDontSeeText('Mot de la direction');
    $this->get($this->adresse)->assertOk()->assertDontSee('name="statement_body"', false)
        ->assertSeeText('Cette école n’a pas encore de compte. Ce mot vient de sa direction : NTanova ne l’écrit pas à sa place.');

    $this->post(route('admin.rubriques.enregistrer', [$this->site, 'mot_direction']), $this->mot)->assertSessionHasErrors('rubrique');
    expect(CampusSectionProposal::query()->count())->toBe(0);
});

test('un mot déjà en ligne reste et se retire, sans pouvoir se réécrire', function () {
    $this->site->forceFill(['statement_body' => 'Un ancien mot fictif.', 'statement_stated_on' => '2026-10-01'])->save();
    $this->get($this->site->adressePublique().'/')->assertOk()->assertSeeText('Un ancien mot fictif.');
    $this->get(route('admin.catalogue.site', $this->site))->assertOk()->assertSeeText('Mot de la direction');
    $this->get($this->adresse)->assertOk()->assertSeeText('Un ancien mot fictif.')->assertSeeText('Demander le retrait')->assertDontSee('name="statement_body"', false);
    $this->post(route('admin.rubriques.enregistrer', [$this->site, 'mot_direction']), $this->mot)->assertSessionHasErrors('rubrique');
    $this->post(route('admin.rubriques.retirer', [$this->site, 'mot_direction']), ['cible' => 'mot'])->assertSessionHasNoErrors();
    expect(CampusSectionProposal::query()->sole()->operation)->toBe('retirer');
    // Demandé : le bouton laisse la place à l'état, il ne se redemande pas.
    $this->get($this->adresse)->assertOk()->assertSeeText('Retrait demandé')->assertDontSee('value="retirer"', false);
});

test('un mot déjà en attente pour une école sans compte ne paraît plus, mais s’annule', function (string $etat) {
    $item = rubriqueATraiter('envoyee', ['site' => $this->site, 'membership_id' => null, 'membership_revision' => null, 'confirmed_by' => null, 'author_id' => $this->fondateur->id, 'target_key' => 'mot']);
    $phrase = 'Cette école n’a pas de compte. Ce mot vient de sa direction : il ne peut pas paraître sans elle. Annule cette demande.';
    $autre = agentInterne();
    if ($etat === 'acceptee') {
        $item->forceFill(['status' => 'acceptee', 'decided_by' => $autre->id, 'decided_at' => now()])->save();
        $refuse = fn () => app(PublierRubrique::class)->handle($autre, $this->site->id, $item->id, 1);
    } else {
        $refuse = fn () => app(SuivreRubrique::class)->agir($autre, $this->site->id, $item->id, null, ['geste' => 'approuver', 'revision' => 1]);
    }
    expect($refuse)->toThrow(ValidationException::class, $phrase)->and($this->site->refresh()->statement_body)->toBeNull();
    // L'écran le dit avant, sans proposer un geste refusé.
    ouvrirEnInterne($autre, $this->adresse)->assertOk()->assertSeeText($phrase)->assertDontSee('value="approuver"', false);
    ouvrirEnInterne($autre, route('admin'))->assertOk()->assertSeeText($phrase)->assertDontSee('value="approuver"', false);

    app(SuivreRubrique::class)->agir($this->fondateur, $this->site->id, $item->id, null, ['geste' => 'annuler', 'revision' => 1]);
    expect($item->refresh()->status)->toBe('retiree');
})->with(['envoyee', 'acceptee']);

test('dès que l’école a un compte, NTanova peut lui préparer ce mot', function () {
    SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->get($this->adresse)->assertOk()->assertSee('name="statement_body"', false);
    $this->post(route('admin.rubriques.enregistrer', [$this->site, 'mot_direction']), $this->mot)->assertSessionHasNoErrors();
    expect(CampusSectionProposal::query()->sole()->status)->toBe('a_confirmer');
});
