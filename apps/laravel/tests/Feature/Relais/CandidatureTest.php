<?php

use App\Models\Campus;
use App\Models\RelayApplication;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

test('le compte confirmé suit sa seule candidature et un double envoi ne crée pas deux demandes', function () {
    $compte = User::factory()->create();
    $this->get(route('candidature.index'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())->post(route('candidature.demander'), ['accord' => 1])->assertRedirect(route('verification.notice'));
    $this->actingAs($compte)->get(route('mon-compte'))->assertSee('Devenir relais');
    $this->get(route('candidature.index'))->assertSee('Présenter ma candidature');
    $this->post(route('candidature.demander'))->assertSessionHasErrors('accord');
    foreach ([1, 2] as $i) {
        $this->post(route('candidature.demander'), ['accord' => 1])->assertRedirect(route('candidature.index'));
    }
    $item = RelayApplication::sole();
    $this->get(route('candidature.index'))->assertSee('En attente');
    $this->get(route('relais'))->assertForbidden();
    $this->actingAs(User::factory()->create())->get(route('candidature.index'))->assertDontSee('En attente');
    $this->post(route('candidature.retirer', $item), ['revision' => 1])->assertNotFound();
    $this->actingAs($compte)->post(route('candidature.retirer', $item), ['revision' => 1])->assertRedirect();
    $agent = agentInterne('gestionnaire_acces');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post(route('admin.relais.traiter', $item), ['revision' => 1, 'geste' => 'accepter'])->assertSessionHasErrors('demande');
    expect($compte->estRelais())->toBeFalse();
});

test('refus, nouvel examen, suspension en pleine collecte et retour laissent le mandat scolaire intact', function () {
    $mandat = SchoolMembership::factory()->gestionnaire(Campus::factory()->publiee()->create())->create();
    $compte = $mandat->user;
    $agent = agentInterne('gestionnaire_acces');
    $demande = RelayApplication::factory()->for($compte)->create();
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('admin.relais'))->assertSee($compte->email);
    $this->post(route('admin.relais.traiter', $demande), ['revision' => 1, 'geste' => 'refuser'])->assertSessionHasErrors('message');
    $this->post(route('admin.relais.traiter', $demande), ['revision' => 1, 'geste' => 'refuser', 'message' => 'Entretien manquant'])->assertSessionHasNoErrors();
    $this->actingAs($compte)->get(route('candidature.index'))->assertSee('Entretien manquant');
    $this->get(route('ecole.espace', $mandat))->assertOk();
    $this->post(route('candidature.demander'), ['accord' => 1])->assertRedirect();
    $item = RelayApplication::where('status', 'attente')->sole();
    $url = route('admin.relais.traiter', $item);
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post($url, ['revision' => 1, 'geste' => 'accepter'])->assertRedirect();
    $this->post($url, ['revision' => 1, 'geste' => 'accepter'])->assertSessionHasErrors('demande');
    $this->actingAs($compte)->get(route('relais'))->assertOk();
    $this->get(route('admin'))->assertForbidden();
    $corps = ['proprietaire' => $compte->id, 'id' => (string) Str::uuid(), 'nomEnseigne' => 'École fictive', 'typeEcole' => 'publique', 'repere' => 'Rond-point', 'prisLe' => now()->toIso8601String()];
    $this->post(route('relais.relever'), [...$corps, 'proprietaire' => $agent->id])->assertForbidden();
    $this->post(route('relais.relever'), $corps)->assertRedirect(route('relais'));
    $this->get(route('relais'))->assertSee('École fictive');
    $releve = SchoolReport::sole();
    $compte->load('roles');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    relireEtConfirmer($url, ['revision' => 2, 'geste' => 'suspendre', 'message' => 'Téléphone égaré'])->assertSessionHasNoErrors();
    $this->actingAs($compte)->get(route('relais'))->assertForbidden();
    $this->post(route('relais.relever'), [...$corps, 'id' => (string) Str::uuid()])->assertForbidden();
    $this->post(route('signalements.reagir', $releve), ['geste' => 'retirer', 'revision' => 1])->assertForbidden();
    $this->post(route('candidature.demander'), ['accord' => 1])->assertConflict();
    $this->get(route('mon-compte'))->assertDontSee('Espace relais');
    $this->get(route('ecole.espace', $mandat))->assertOk();
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    relireEtConfirmer($url, ['revision' => 3, 'geste' => 'retablir'])->assertSessionHasNoErrors();
    $this->actingAs($compte)->get(route('relais'))->assertOk();
    expect($compte->schoolMemberships()->sole()->id)->toBe($mandat->id)
        ->and($compte->peutEnInterne('publier'))->toBeFalse()
        ->and(Activity::where('log_name', 'relais')->get()->toJson())->not->toContain('Entretien manquant', 'Téléphone égaré');
    $this->assertDatabaseCount('school_reports', 1);
});

test('ni un relecteur ni un agent sur sa propre candidature ne peut activer le rôle', function () {
    $agent = agentInterne('gestionnaire_acces');
    $autre = agentInterne('relecteur');
    $item = RelayApplication::factory()->for($agent)->create();
    foreach ([$autre, $agent] as $acteur) {
        $this->actingAs($acteur)->withSession(preuveDeSecondFacteur($acteur))->post(route('admin.relais.traiter', $item), ['geste' => 'accepter', 'revision' => 1])->assertForbidden();
    }
    expect($agent->estRelais())->toBeFalse();
});

test('un relais importé sans candidature peut être suspendu et rétabli sans inventer une demande passée', function () {
    $compte = agentInterne('relais');
    $agent = agentInterne('gestionnaire_acces');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('admin.relais'))->assertSee($compte->name)->assertSee(route('admin.relais.voir', $compte));
    $this->get(route('admin.relais.voir', $compte))->assertSee($compte->email)->assertSee('Suspendre la collecte');
    relireEtConfirmer(route('admin.relais.suspendre', $compte), ['message' => 'Téléphone perdu'])->assertSessionHasNoErrors();
    expect($compte->estRelais())->toBeFalse();
    $item = RelayApplication::sole();
    relireEtConfirmer(route('admin.relais.traiter', $item), ['revision' => 1, 'geste' => 'retablir'])->assertSessionHasNoErrors();
    expect($compte->estRelais())->toBeTrue();
});
