<?php

use App\Actions\Formations\ContenuFormation;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\ProgramProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->enRelecture()->create(['public_slug' => 'test', 'public_number' => 523489, 'label' => 'Site Centre']);
    CampusCycle::factory()->for($this->site)->create();
    $this->formation = CampusProgram::factory()->for($this->site)->create(['title' => 'Anglais', 'public_code' => 'anglais']);
    $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->accueil = route('ecole.page.formations', $this->site->public_number);
    $this->url = route('ecole.page.formations.preparer', [$this->site->public_number, 'creer']);
    $this->champs = [
        'geste' => 'apercu', 'cycle' => 'autre_formation', 'titre' => 'Portugais', 'date' => ContenuFormation::jour(),
        'duree' => '4', 'unite' => 'mois', 'rythmes' => ['soir'],
    ];
    $this->actingAs($this->mandat->user);
});

test('la direction prévisualise une proposition liée à son site, sans publication immédiate', function () {
    $this->get(route('ecole.page.hub', $this->site->public_number))->assertOk()->assertSee($this->accueil);
    $this->get($this->accueil)->assertOk()->assertSeeText('Anglais')->assertSee($this->url);
    $initiale = preuveDeFormation($this->get($this->url));
    $this->post($this->url, ['geste' => 'envoyer', 'preuve' => $initiale, 'accord' => 1])->assertConflict();
    $apercu = $this->post($this->url, ['preuve' => $initiale] + $this->champs)->assertOk()->assertSeeText('4 mois')->assertSeeText('Le soir');
    $this->assertDatabaseCount('program_proposals', 0);
    $envoi = ['preuve' => preuveDeFormation($apercu), 'geste' => 'envoyer', 'accord' => 1, 'titre' => 'Substitution'];
    $this->post($this->url, $envoi)->assertRedirect($this->accueil);
    $this->post($this->url, $envoi)->assertRedirect($this->accueil);
    $this->get($this->accueil)->assertOk()->assertSeeText('Envoyée à NTanova')->assertDontSee('Substitution');
    $proposition = ProgramProposal::sole();
    expect($proposition->status)->toBe('envoyee')->and($proposition->payload['apres']['title'])->toBe('Portugais')
        ->and($proposition->membership_id)->toBe($this->mandat->id)->and($proposition->base_version)->toBe(0);
    $this->get($this->site->adressePublique().'/')->assertOk()->assertDontSeeText('Portugais');
    $this->assertDatabaseCount('campus_programs', 1);
});

test('les modifications restent attachées au site, au programme et au mandat ouverts', function () {
    $autre = Campus::factory()->for($this->site->institution)->publiee()->enRelecture()->create(['public_slug' => 'autre', 'public_number' => 523490]);
    $autreMandat = SchoolMembership::factory()->directeurDuSite($autre)->for($this->mandat->user)->create();
    $this->get(route('ecole.formations.site', [$this->mandat, $autre]))->assertNotFound();
    $this->get(route('ecole.formations.preparer', [$autreMandat, $autre, 'corriger', $this->formation]))->assertNotFound();
    $this->get(route('ecole.formations.preparer', [$this->mandat, $this->site, 'modifier_groupe', $this->formation, 'inconnu']))->assertNotFound();
    $token = preuveDeFormation($this->get($this->url));
    $this->post(route('ecole.formations.preparer', [$autreMandat, $autre, 'creer']), ['preuve' => $token] + $this->champs)->assertConflict();
    $this->actingAs(User::factory()->create())->get($this->accueil)->assertNotFound();
    $this->actingAs($this->mandat->user);
    $apercu = preuveDeFormation($this->post($this->url, ['preuve' => $token] + $this->champs));
    $this->mandat->forceFill(['revision' => 2])->save();
    $this->post($this->url, ['geste' => 'envoyer', 'accord' => 1, 'preuve' => $apercu])->assertConflict();
    $this->mandat->update(['status' => 'suspendu']);
    $this->post($this->url, ['geste' => 'envoyer', 'accord' => 1, 'preuve' => $apercu])->assertNotFound();
    $this->assertDatabaseCount('program_proposals', 0);
});

test('les erreurs de saisie d’une formation restent privées', function (array $invalide) {
    $champs = ['preuve' => preuveDeFormation($this->get($this->url))] + $invalide + $this->champs;
    $this->post($this->url, $champs)->assertUnprocessable()->assertSessionMissing('_old_input');
    $this->assertDatabaseCount('program_proposals', 0);
})->with([
    'cycle absent' => [['cycle' => 'superieur']], 'titre vide' => [['titre' => '   ']],
    'sans unité' => [['unite' => '']], 'durée nulle' => [['duree' => 0]], 'rythme inconnu' => [['rythmes' => ['faux']]],
    'frais sans accord' => [['application_fee_xaf' => 2000]], 'date future' => [['date' => '2100-01-01']],
]);

test('les séances incomplètes ou superposées ne sont pas publiables', function (array $lignes) {
    $url = route('ecole.formations.preparer', [$this->mandat, $this->site, 'ajouter_groupe', $this->formation]);
    $champs = ['preuve' => preuveDeFormation($this->get($url)), 'groupe' => 'Mardi', 'etat' => 'inconnu', 'seances' => $lignes] + $this->champs;
    $this->post($url, $champs)->assertUnprocessable();
})->with([
    'jour manquant' => [[['debut' => '18:00', 'fin' => '19:00']]],
    'heure inversée' => [[['jour' => 2, 'debut' => '18:00', 'fin' => '17:00']]],
    'chevauchement' => [[['jour' => 2, 'debut' => '18:00', 'fin' => '20:00'], ['jour' => 2, 'debut' => '19:00', 'fin' => '21:00']]],
]);

test('l’agent suit un manque précis sans transmettre les notes de contact ni obtenir de mandat', function () {
    $agent = agentInterne('relecteur');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    $this->get(route('admin.groupe', 'publications'))->assertOk()->assertSee(route('admin.formations.index'));
    $this->get(route('admin.formations.index').'?recherche=523489')->assertOk()->assertSee(route('admin.formations.site', $this->site));
    $url = route('admin.formations.preparer', [$this->site, 'ajouter_groupe', $this->formation]);
    $this->get(route('admin.formations.site', $this->site))->assertOk()->assertSee($url);
    $url .= '?question=1';
    $formulaire = [
        'geste' => 'demander', 'manque' => 'horaires', 'question' => 'Question privée de suivi', 'origine' => 'relecture', 'suivi' => ContenuFormation::jour(),
    ];
    $this->post($url, ['preuve' => preuveDeFormation($this->get($url))] + $formulaire)->assertRedirect();
    $this->post($url, ['preuve' => preuveDeFormation($this->get($url))] + $formulaire)->assertUnprocessable()->assertSeeText('Une demande est déjà en cours');
    $item = ProgramProposal::sole();
    $suivi = route('admin.formations.agir', [$this->site, $item]);
    $completer = route('admin.formations.completer', [$this->site, $item]);
    $this->get($completer)->assertConflict();
    $this->post($suivi, ['geste' => 'recueillir', 'revision' => 1])->assertConflict();
    $this->post($suivi, ['geste' => 'contacter', 'revision' => 1, 'date' => ContenuFormation::jour(), 'canal' => 'appel'])->assertSessionHasErrors('effectue');
    $this->post($suivi, ['geste' => 'contacter', 'revision' => 1, 'date' => ContenuFormation::jour(), 'canal' => 'appel', 'effectue' => 1])->assertRedirect();
    $this->post($suivi, ['geste' => 'recueillir', 'revision' => 2, 'date' => ContenuFormation::jour(), 'reponse' => 'Note confidentielle de confirmation', 'origine_confirmee' => 1])->assertRedirect();
    $this->get(route('admin.formations.site', $this->site))->assertOk()->assertSee($completer);
    $correction = ['geste' => 'apercu', 'groupe' => 'Débutants du soir', 'date' => ContenuFormation::jour(), 'etat' => 'inconnu',
        'source_origin' => 'declaration_ecole', 'source_reference' => 'Référence confidentielle',
        'seances' => [['jour' => 2, 'debut' => '18:30', 'fin' => '20:00'], ['jour' => 4, 'debut' => '18:30', 'fin' => '20:00']]];
    $formulaire = preuveDeFormation($this->get($completer));
    $apercu = $this->post($completer, ['preuve' => $formulaire] + $correction)->assertOk()->assertSeeText('Mardi de 18 h 30 à 20 h 00');
    $this->post(route('admin.formations.envoyer-ecole', $this->site), ['preuve' => preuveDeFormation($apercu)])->assertRedirect()->assertSessionHasNoErrors();
    // L'école a un compte : la réponse notée par NTanova part chez elle, qui la confirme.
    expect($item->fresh()->status)->toBe('a_confirmer')->and($item->fresh()->membership_id)->toBeNull();
    $this->assertDatabaseMissing('school_memberships', ['user_id' => $agent->id]);
    $this->actingAs($this->mandat->user)->get($this->accueil)->assertOk()->assertSeeText('Débutants du soir')
        ->assertDontSee('Note confidentielle')->assertDontSee('Question privée')->assertDontSee('Référence confidentielle')->assertDontSee($agent->email);
    $brut = json_encode(DB::table('program_proposals')->sole(), JSON_THROW_ON_ERROR);
    expect($brut)->not->toContain('Note confidentielle', 'Question privée', 'Débutants du soir');
});
