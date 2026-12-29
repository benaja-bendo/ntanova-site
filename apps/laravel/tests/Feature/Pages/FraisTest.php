<?php

use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\ConfirmerFiche;
use App\Actions\Pages\FraisPublics;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

function ligneDeFrais(array $champs = []): array
{
    return [...['cycle' => 'superieur', 'annee' => '2026-2027', 'classe' => 'Licence 2', 'mode' => 'exact', 'montant' => 24000, 'periode' => 'mois', 'mois' => 9,
        'inscription' => 0, 'reinscription' => 1000, 'cantine' => 500, 'periode_cantine' => 'jour', 'conditions' => 'Hors transport'], ...$champs];
}

test('la direction approuve une grille complète datée, une ancienne réponse ne confirme pas de nouvelles conditions', function () {
    $site = Campus::factory()->publiee()->enRelecture()->create(['label' => 'Centre', 'public_number' => 615932, 'public_slug' => 'les-palmiers']);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    $decideur = agentInterne('decideur');
    $publication = agentInterne('publication');
    $public = '/ecoles/les-palmiers-615932/';
    $confirmation = app(ConfirmerFiche::class);
    $confirmation->handle($mandat->user, $mandat->id, $site->id, $confirmation->empreinte($site));
    $this->get($public)->assertSeeText('Tenue par l’école');
    $url = route('ecole.page.accords.index', [$site->public_number, 'frais']);
    $action = app(AccordDePublication::class);
    $this->actingAs($mandat->user)->get($url)->assertOk()->assertSee('prix[montant]')->assertSee('prix[cantine]');
    $champs = ['accord' => 1, 'preuve' => $action->preuve($site, $mandat, RubriquePublique::Frais),
        'tarifs' => [ligneDeFrais(), ligneDeFrais(['mode' => 'fourchette', 'classe' => 'Licence 3', 'maximum' => 35000])]];
    $this->post($url, [...$champs, 'accord' => '0'])->assertSessionHasErrors('accord');
    $this->post($url, $champs)->assertSessionHasNoErrors();
    $item = PublicationAgreement::sole();
    expect($item->agreed_at)->not->toBeNull()->and($item->source)->toBe('espace_ecole');
    $this->get($public)->assertDontSee('Frais de scolarité');
    $action->traiter($decideur, $item->id, 'verifier', 1);
    $this->get($public)->assertDontSee('Hors transport');
    $action->traiter($publication, $item->id, 'publier', 2);
    $html = $this->get($public)->assertOk()->assertSee(fcfa('24 000 FCFA par mois'))->assertSee('9 mois facturés')
        ->assertSee(fcfa('Inscription 0 FCFA'))->assertSee(fcfa('Réinscription 1 000 FCFA'))->assertSee(fcfa('Cantine 500 FCFA par jour'))
        ->assertSee(fcfa('De 24 000 FCFA à 35 000 FCFA'))->assertSee('Hors transport')->assertDontSee($mandat->user->email)->getContent();
    $champs['tarifs'][0]['conditions'] = 'Transport compris';
    $this->post($url, $champs)->assertConflict();
    $champs['preuve'] = $action->preuve($site, $mandat, RubriquePublique::Frais);
    $this->post($url, $champs)->assertSessionHasNoErrors();
    $nouvelle = PublicationAgreement::query()->where('edition', 2)->sole();
    $this->get($public)->assertDontSee('Transport compris');
    $action->traiter($decideur, $nouvelle->id, 'verifier', 1);
    $action->traiter($publication, $nouvelle->id, 'publier', 2);
    expect($item->refresh()->status)->toBe('remplace');
    $actuelle = $this->get($public)->assertSee('Transport compris')->getContent();
    config(['app.url' => 'http://localhost']);
    Http::fake(['*' => Http::sequence()->push($html)->push($actuelle)]);
    $this->artisan('pages:constater')->assertSuccessful();
    expect($nouvelle->refresh()->status)->toBe('diffuse')->and($nouvelle->check_attempts)->toBe(1);
    $this->travel(5)->minutes();
    $this->artisan('pages:constater')->assertSuccessful();
    expect($nouvelle->refresh()->status)->toBe('constate');
    $this->post(route('accords.retirer', [$mandat, $site, 'frais', $nouvelle]), ['retrait' => 1, 'revision' => $nouvelle->revision])->assertRedirect();
    $this->get($public)->assertDontSee('Frais de scolarité')->assertDontSee('Hors transport')->assertSeeText('Tenue par l’école');
    expect(PublicationAgreement::query()->affiches()->count())->toBe(0);
    $this->assertDatabaseCount('publication_agreements', 2);
});

test('la délégation téléphone, une page et un accord de la direction sur le site voisin ne valent aucun accord tarifaire', function () {
    $site = Campus::factory()->publiee()->enRelecture()->create();
    $voisin = Campus::factory()->for($site->institution)->publiee()->enRelecture()->create();
    $mandat = SchoolMembership::factory()->directeurEtablissement($site->institution)->create();
    $page = SchoolMembership::factory()->for($mandat->user)->gestionnaire($site)->create(['can_authorize_public_phone' => true]);
    $this->actingAs($mandat->user);
    $champs = ['preuve' => app(AccordDePublication::class)->preuve($site, $mandat, RubriquePublique::Frais), 'tarifs' => [ligneDeFrais()], 'accord' => 1];
    $url = route('accords.index', [$page, $site, 'frais']);
    $this->get($url)->assertNotFound();
    $this->post($url, $champs)->assertNotFound();
    $this->post(route('accords.index', [$mandat, $voisin, 'frais']), $champs)->assertConflict();
    $this->assertDatabaseCount('publication_agreements', 0);
});

test('une ligne ambiguë ou hors limites ne part pas en vérification', function (array $champs) {
    expect(fn () => FraisPublics::valider(['tarifs' => [ligneDeFrais($champs)]]))->toThrow(ValidationException::class);
})->with([
    'prix négatif' => [['montant' => -1]],
    'pas de plafond' => [['mode' => 'fourchette']],
    'plafond inférieur' => [['mode' => 'fourchette', 'maximum' => 15]],
    'prix hors limites' => [['montant' => 50000001]],
    'cantine sans période' => [['periode_cantine' => null]],
    'mois avec année' => [['periode' => 'annee']],
    'année absente' => [['annee' => '']],
    'facturation excessive' => [['mois' => 13]],
    'élément non prévu' => [['privé' => 'hors cadre']],
    'période autre sans texte' => [['periode' => 'autre', 'mois' => null]],
]);

test('zéro explicite, montant minimal et montant absent ont des sens différents', function () {
    $grille = FraisPublics::valider(['tarifs' => [ligneDeFrais(['montant' => 0, 'inscription' => null]), ligneDeFrais(['mode' => 'minimum', 'montant' => 12300])]]);
    [$zero,$minimum] = RubriquePublique::Frais->lignes($grille);
    expect($zero)->toContain(fcfa('0 FCFA par mois'))->not->toContain(fcfa('Inscription 0 FCFA'))
        ->and($minimum)->toContain(fcfa('À partir de 12 300 FCFA'));
});
