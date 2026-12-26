<?php

use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function variante(SchoolMembership $direction, ?SchoolFunction $fonction = null, array $options = []): array
{
    return ['geste' => 'apercu', 'nom' => 'Secrétariat', 'site' => $direction->campus_id, 'fonction' => $fonction?->id,
        'modele' => 'page', 'revision' => $fonction?->revision ?? 0, 'droits' => ['page.consulter', 'page.proposer'], ...$options];
}

function fonctionAttribuee(Campus $site, SchoolFunction $fonction, ?User $user = null): SchoolMembership
{
    return SchoolMembership::factory()->create(['campus_id' => $site->id, 'institution_id' => $site->institution_id,
        'school_function_id' => $fonction->id, 'role' => RoleEcole::Personnel, 'user_id' => $user?->id ?? User::factory()->create()->id]);
}

test('la direction adapte une seule fonction avec aperçu, historique, retour et effet immédiat sur le même compte', function () {
    $a = Campus::factory()->create();
    $b = Campus::factory()->create();
    $direction = SchoolMembership::factory()->directeurDuSite($a)->create();
    $url = route('fonctions.index', $direction);
    $this->actingAs($direction->user)->get($url)->assertOk()->assertSee('Gestes autorisés');
    $champs = variante($direction);
    $preuve = $this->post($url, $champs)->assertOk()->viewData('preuve');
    $this->post($url, [...$champs, 'geste' => 'confirmer', 'preuve' => $preuve])->assertSessionHasNoErrors();
    $fonction = SchoolFunction::sole();
    $agent = fonctionAttribuee($a, $fonction);
    $autre = SchoolFunction::factory()->create(['name' => $fonction->name, 'institution_id' => $b->institution_id]);
    $agentB = fonctionAttribuee($b, $autre, $agent->user);
    $meme = SchoolFunction::factory()->create(['name' => $fonction->name, 'institution_id' => $a->institution_id, 'campus_id' => $a->id]);
    $agent2 = fonctionAttribuee($a, $meme, $agent->user);
    $personne = $agent->user;
    expect($personne->can('propose', [$a, $agent]))->toBeTrue();
    $restreindre = variante($direction, $fonction, ['nom' => 'Accueil', 'droits' => ['page.consulter']]);
    $preuve = $this->post($url, $restreindre)->assertOk()->assertSee($personne->name)->assertSee('Retiré')->viewData('preuve');
    $this->post($url, [...$restreindre, 'geste' => 'confirmer', 'preuve' => $preuve, 'nom' => 'Changement non relu'])->assertConflict();
    $this->post($url, [...$restreindre, 'geste' => 'confirmer', 'preuve' => $preuve])->assertSessionHasNoErrors();
    $this->post($url, [...$restreindre, 'geste' => 'confirmer', 'preuve' => $preuve])->assertConflict();
    expect($personne->can('propose', [$a, $agent]))->toBeFalse()
        ->and($personne->can('view', [$a, $agent]))->toBeTrue()->and($personne->can('propose', [$a, $agent2]))->toBeTrue()
        ->and($personne->can('propose', [$b, $agentB]))->toBeTrue()->and($personne->can('propose', [$b, $agent]))->toBeFalse();
    $this->actingAs($personne)->get(route('ecole.espace', $agent))->assertSee('Accueil');
    $this->post(route('horaires.fiche', [$agent, $a]))->assertForbidden();
    $this->get($url)->assertNotFound();
    $this->actingAs($direction->user)->get(route('fonctions.index', [$direction, 'fonction' => $fonction->id, 'version' => 1]))->assertOk()->assertSeeText('Vous reprenez le réglage du');
    $retour = variante($direction, $fonction->refresh());
    $preuve = $this->post($url, $retour)->viewData('preuve');
    $this->post($url, [...$retour, 'geste' => 'confirmer', 'preuve' => $preuve])->assertSessionHasNoErrors();
    expect($personne->can('propose', [$a, $agent]))->toBeTrue()
        ->and(DB::table('school_function_versions')->where('school_function_id', $fonction->id)->count())->toBe(3);
});

test('un nouveau bénéficiaire impose une nouvelle lecture et un titre ne délègue aucun pouvoir réservé', function () {
    $site = Campus::factory()->create();
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $fonction = SchoolFunction::factory()->create(['institution_id' => $site->institution_id, 'campus_id' => $site->id]);
    $url = route('fonctions.index', $direction);
    $champs = variante($direction, $fonction);
    $this->actingAs($direction->user);
    foreach (['page.inviter', 'interne.publier', 'frais.accord', 'direction.nommer', 'promoteur'] as $droit) {
        $this->post($url, [...$champs, 'droits' => [$droit]])->assertSessionHasErrors('droits.0');
    }
    foreach (['Directrice', 'Directeurs adjoints', 'Administrateurs', 'Promotrices'] as $titre) {
        $this->post($url, [...$champs, 'nom' => $titre])->assertSessionHasErrors('nom');
    }
    $this->post($url, [...$champs, 'site' => null])->assertForbidden();
    $this->post($url, [...$champs, 'droits' => ['page.proposer']])->assertSessionHasErrors('droits');
    $preuve = $this->post($url, $champs)->viewData('preuve');
    $agent = fonctionAttribuee($site, $fonction);
    $this->post($url, [...$champs, 'geste' => 'confirmer', 'preuve' => $preuve])->assertConflict();
    $this->actingAs($agent->user)->get(route('fonctions.index', $agent))->assertNotFound();
    $voisin = Campus::factory()->for($site->institution)->create();
    refuseParLaBase(fn () => fonctionAttribuee($voisin, $fonction));
    refuseParLaBase(fn () => fonctionAttribuee(Campus::factory()->create(), $fonction));
    refuseParLaBase(fn () => fonctionAttribuee($site, $fonction, $agent->user));
    $agent->update(['status' => 'suspendu']);
    refuseParLaBase(fn () => fonctionAttribuee($site, $fonction, $agent->user));
});

test('adapter une fonction pendant la pause des essais garde les droits que le formulaire ne montre pas', function () {
    $site = Campus::factory()->create();
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $fonction = SchoolFunction::factory()->create(['institution_id' => $site->institution_id, 'campus_id' => $site->id,
        'permissions' => ['dossier.preparer', 'page.consulter']]);
    $url = route('fonctions.index', $direction);
    $champs = variante($direction, $fonction);
    $this->actingAs($direction->user)->get(route('fonctions.index', [$direction, 'fonction' => $fonction->id]))->assertSee('essais aujourd’hui en pause');
    $apercu = $this->post($url, $champs)->assertOk()->assertSee('essais aujourd’hui en pause')->assertDontSee('value="dossier.preparer"', false);
    $this->post($url, [...$champs, 'geste' => 'confirmer', 'preuve' => $apercu->viewData('preuve')])->assertSessionHasNoErrors();
    expect($fonction->refresh()->permissions)->toBe(['dossier.preparer', 'page.consulter', 'page.proposer']);
});

test('tous les droits délégables réunis n’ouvrent ni l’équipe, ni les fonctions, ni une autre école', function () {
    activerEssaiScolaire('archives');
    $site = Campus::factory()->create();
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $fonction = SchoolFunction::factory()->create(['institution_id' => $site->institution_id, 'permissions' => array_keys(SchoolFunction::DROITS)]);
    $agent = fonctionAttribuee($site, $fonction);
    foreach (['page.inviter', 'frais.autoriser', 'etablissement.proposer', 'enseignement.affecter'] as $reserve) {
        refuseParLaBase(fn () => SchoolFunction::factory()->create(['permissions' => [$reserve]]));
    }
    $this->actingAs($agent->user)->get(route('equipe.index', $agent))->assertNotFound();
    $this->get(route('fonctions.index', $agent))->assertNotFound();
    $this->get(route('ecole.invitations.index', ['mandat' => $agent->id]))->assertForbidden();
    $this->post(route('equipe.inviter', $agent), ['email' => 'autre@exemple.test', 'site' => $site->id, 'fonction' => $fonction->id, 'version' => 1])->assertNotFound();

    // Une direction de site n'adapte pas la fonction commune, et aucune direction ne touche celle d'une autre école.
    $ailleurs = SchoolFunction::factory()->create(['name' => $fonction->name]);
    $this->actingAs($direction->user);
    foreach ([$fonction, $ailleurs] as $cible) {
        $this->post(route('fonctions.adapter', $direction), variante($direction, $cible))->assertNotFound();
    }
    $this->post(route('equipe.inviter', $direction), ['email' => 'autre@exemple.test', 'site' => $site->id, 'fonction' => $ailleurs->id, 'version' => 1])->assertNotFound();
    $this->assertDatabaseCount('school_invitations', 0);
});
