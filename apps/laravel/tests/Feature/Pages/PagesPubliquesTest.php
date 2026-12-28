<?php

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\Institution;
use App\Models\PublicRequest;
use App\Models\SchoolMembership;
use App\Models\User;
use Dom\HTMLDocument;

it('ne crée pas de session, même si le visiteur possède un compte, et écarte les options de l’adresse canonique', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 812345, 'public_slug' => 'les-manguiers']);
    $url = $site->adressePublique().'/';
    $this->actingAs($personne = User::factory()->create());
    $reponse = $this->get($url.'?depuis=prive&lat=42')
        ->assertOk()->assertHeaderMissing('Set-Cookie')->assertDontSee($personne->email)
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertSee('<link rel="canonical" href="'.$url.'">', false)
        ->assertDontSee('depuis=prive')->assertDontSee('lat=42');

    expect($reponse->headers->get('Cache-Control'))->toContain('no-store');
    $this->get('/ecoles/')->assertOk()->assertHeaderMissing('Set-Cookie');
    $this->get('/')->assertOk()->assertHeaderMissing('Set-Cookie');
});

it('présente le repère avant un trajet incertain et ne fabrique ni visite ni tarif', function () {
    $ecole = Institution::factory()->create(['name' => 'École <script>alert("essai")</script>']);
    $site = Campus::factory()->for($ecole)->publiee()->create([
        'public_slug' => 'les-rives', 'public_number' => 812346, 'district' => 'Moungali',
        'city' => 'Brazzaville', 'landmark' => 'Face au marché fictif',
        'latitude' => -4.25, 'longitude' => 15.28, 'position_source' => 'carte_en_ligne',
    ]);
    $html = $this->get($site->adressePublique().'/')->assertOk()
        ->assertSeeText($ecole->name)->assertDontSee('<script>alert(', false)
        ->assertSeeText('Face au marché fictif')->assertSeeInOrder(['Entrée à confirmer', 'Voir le repère'])
        ->assertDontSee('Horaires non renseignés')->assertDontSee('FCFA')->assertDontSee('tel:', false)
        ->assertDontSeeText('Tenue par l’école')->getContent();
    $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    expect($doc->querySelectorAll('h1'))->toHaveCount(1);
    $donnees = json_decode($doc->querySelector('script[type="application/ld+json"]')->textContent, true, flags: JSON_THROW_ON_ERROR);
    expect($donnees['name'])->toBe($ecole->name);
});

it('relie les implantations publiées du même établissement sans transférer un repère', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 812347, 'public_slug' => 'centre', 'label' => 'Site Centre']);
    $autre = Campus::factory()->for($site->institution)->publiee()->create(['public_number' => 812348, 'public_slug' => 'rive', 'label' => 'Site Rive', 'landmark' => 'Repère distinct']);
    Campus::factory()->for($site->institution)->create(['label' => 'Implantation confidentielle']);
    $this->get($site->adressePublique().'/')->assertOk()->assertSee($autre->adressePublique().'/')
        ->assertSee('Site Rive')->assertDontSee('Implantation confidentielle')->assertDontSee('Repère distinct');
    $this->get('/ecoles/812347/?formation=anglais-1&lat=3')->assertFound()
        ->assertRedirect($site->adressePublique().'/?formation=anglais-1');
});

it('met en haut de la page une seule action pleine, la meilleure qui existe', function (string $cas, string $principale, array $autres, bool $sansContact) {
    $ecole = Institution::factory()->create(['website_url' => $cas === 'site web' ? 'https://ecole.exemple.test' : null]);
    $avecNumero = $cas === 'numéro et question';
    $site = Campus::factory()->for($ecole)->publiee()->create([
        'public_number' => 812351, 'public_slug' => 'les-sources',
        'public_phone' => $avecNumero ? '242060000001' : null,
        'public_phone_agreed_on' => $avecNumero ? '2026-12-01' : null,
        'signboard_phone' => null,
        'landmark' => in_array($cas, ['rien', 'position'], true) ? null : 'Face au marché fictif',
        'latitude' => $cas === 'position' ? -4.25 : null, 'longitude' => $cas === 'position' ? 15.28 : null, 'position_source' => $cas === 'position' ? 'carte_en_ligne' : null,
    ]);
    if (in_array($cas, ['numéro et question', 'question'], true)) {
        SchoolMembership::factory()->directeurEtablissement($ecole)->create();
    }

    $reponse = $this->get($site->adressePublique().'/')->assertOk()
        ->assertDontSeeText('pas encore l’accord');
    $doc = HTMLDocument::createFromString($reponse->getContent(), LIBXML_NOERROR);
    $texte = fn (string $selecteur): array => array_map(
        fn ($lien): string => trim($lien->textContent),
        iterator_to_array($doc->querySelectorAll($selecteur)),
    );

    expect($texte('.fiche-entete a.bouton:not(.secondaire)'))->toBe([$principale])
        ->and($texte('.fiche-entete .actions a'))->toBe($autres);
    $phrase = 'Aucun numéro de cette école n’est publié sur NTanova.';
    $sansContact ? $reponse->assertSeeText($phrase) : $reponse->assertDontSeeText($phrase);
})->with([
    'numéro et direction joignable' => ['numéro et question', 'Appeler', ['Appeler', 'Poser une question à l’école', 'Voir le repère'], false],
    'direction joignable' => ['question', 'Poser une question à l’école', ['Poser une question à l’école', 'Voir le repère'], false],
    'site web seul' => ['site web', 'Voir le site web', ['Voir le site web', 'Voir le repère'], false],
    'repère seul' => ['repère', 'Voir le repère', ['Voir le repère', 'Prévenir NTanova'], true],
    'position sans repère' => ['position', 'Voir sur la carte', ['Voir sur la carte', 'Prévenir NTanova'], true],
    'rien du tout' => ['rien', 'Prévenir NTanova', ['Prévenir NTanova'], true],
]);

it('garde la formation et le groupe choisis jusqu’au message adressé à NTanova', function () {
    config(['contributions.ouvertes' => true]);
    $site = Campus::factory()->publiee()->create(['public_number' => 812352, 'public_slug' => 'les-langues', 'signboard_phone' => null]);
    CampusCycle::factory()->for($site)->create(['cycle' => 'autre_formation']);
    CampusProgram::factory()->for($site)->create([
        'cycle' => 'autre_formation', 'title' => 'Anglais', 'public_code' => 'anglais',
        'sessions' => [['code' => 'soir', 'title' => 'Débutants du soir', 'days' => [2], 'starts_at' => '18:30', 'ends_at' => '20:00']],
    ]);

    $html = $this->get($site->adressePublique().'/?formation=anglais&groupe=soir')->assertOk()->getContent();
    $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $liens = array_map(
        fn ($lien): string => (string) $lien->getAttribute('href'),
        iterator_to_array($doc->querySelectorAll('a[href^="/contact/fiche/812352/"]')),
    );
    expect($liens)->toHaveCount(2)->each->toContain('formation=anglais&groupe=soir');

    // Une famille écrit : le sujet proposé n'est pas celui d'une école.
    $formulaire = $this->get($liens[0])->assertOk()->assertSeeText('Votre choix : Anglais · Débutants du soir')->assertViewHas('valeurs.sujet', 'donnees')
        ->assertSee('name="formation" value="anglais"', false)->assertSee('name="groupe" value="soir"', false);

    $this->post('/contact', [
        'envoi' => $formulaire->viewData('cle'), 'nature' => 'contact', 'revision' => 1, 'origine' => 'fiche', 'reponse' => 'non',
        'fiche' => '812352', 'formation' => 'anglais', 'groupe' => 'soir', 'message' => 'Question fictive',
    ])->assertOk();
    $contenu = PublicRequest::query()->sole()->contenu();
    expect($contenu['selection'])->toBe('Anglais · Débutants du soir')->and($contenu)->not->toHaveKeys(['formation', 'groupe']);

    // Un choix inconnu n'est ni affiché tel quel, ni une raison de bloquer l'envoi.
    $this->get('/contact/fiche/812352/?formation=texte-injecte&classe[]=x')->assertOk()
        ->assertDontSee('texte-injecte')->assertDontSee('name="formation"', false)->assertDontSeeText('Votre choix');
});
