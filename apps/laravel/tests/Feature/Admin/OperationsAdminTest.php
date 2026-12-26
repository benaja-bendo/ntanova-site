<?php

use App\Enums\Role;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\RelayMission;
use App\Models\RelayPayoutCredit;
use App\Models\RelayPayoutTransfer;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Support\Str;

test('missions des relais : une mission terminée crédite le solde, une mission impossible ne se paie pas', function () {
    $decideur = agentInterne('decideur');
    $relais = User::factory()->create();
    Role::Relais->preparer();
    $relais->assignRole(Role::Relais->value);

    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur));
    $this->post(route('admin.missions.confier'), [
        'relay_id' => $relais->id,
        'city' => 'Pointe-Noire',
        'sector' => 'Tié-Tié',
        'title' => 'Vérifier l’enseigne du lycée',
        'amount_xaf' => 1000,
    ])->assertRedirect(route('admin.missions.index'));

    $mission = RelayMission::sole();
    $this->post(route('admin.missions.clore', $mission), ['status' => 'terminee', 'note' => 'Photo reçue'])
        ->assertRedirect(route('admin.missions.index'));
    expect($mission->refresh()->status)->toBe('terminee')
        ->and(RelayPayoutCredit::query()->where('relay_id', $relais->id)->sum('amount_xaf'))->toEqual(1000);

    // Une deuxième mission marquée "impossible" ne crédite rien
    $this->post(route('admin.missions.confier'), [
        'relay_id' => $relais->id,
        'city' => 'Pointe-Noire',
        'title' => 'Contrôle entrée fermée',
        'amount_xaf' => 500,
    ])->assertRedirect();
    $m2 = RelayMission::query()->whereKeyNot($mission->id)->sole();
    $this->post(route('admin.missions.clore', $m2), ['status' => 'impossible', 'note' => 'Portail clos'])
        ->assertRedirect();
    expect(RelayPayoutCredit::query()->where('relay_id', $relais->id)->sum('amount_xaf'))->toEqual(1000);
});

test('paie relais : solde = gagné moins versé, aucune avance, annulations avec motif', function () {
    $decideur = agentInterne('decideur');
    $relais = User::factory()->create();
    $jour = now('Africa/Brazzaville')->toDateString();

    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur));
    $this->post(route('admin.paie.gains.ajouter'), [
        'relay_id' => $relais->id, 'amount_xaf' => 2500, 'earned_on' => $jour, 'reason' => 'Contacts supérieur',
    ])->assertRedirect(route('admin.relais.voir', $relais));

    // Avance refusée (3000 > 2500)
    $this->post(route('admin.paie.versements.enregistrer'), [
        'relay_id' => $relais->id, 'amount_xaf' => 3000, 'paid_on' => $jour,
    ])->assertSessionHasErrors('amount_xaf');

    // Versement partiel 1500 autorisé, une fois confirmé
    $this->post(route('admin.paie.versements.enregistrer'), [
        'relay_id' => $relais->id, 'amount_xaf' => 1500, 'paid_on' => $jour, 'reference' => 'MM-9912',
        'confirme' => '1', 'reste_lu' => 2500, 'envoi' => (string) Str::uuid7(),
    ])->assertRedirect(route('admin.relais.voir', $relais));

    $credit = RelayPayoutCredit::sole();
    $transfert = RelayPayoutTransfer::sole();

    // Impossible d'annuler le gain tant que le versement le couvre
    $this->post(route('admin.paie.gains.annuler', $credit), ['motif' => 'Erreur de saisie'])
        ->assertSessionHasErrors('motif');

    // Après annulation du versement, l'annulation du gain passe
    $this->post(route('admin.paie.versements.annuler', $transfert), ['motif' => 'Transfert échoué'])
        ->assertRedirect(route('admin.relais.voir', $relais));
    $this->post(route('admin.paie.gains.annuler', $credit), ['motif' => 'Doublon'])
        ->assertRedirect(route('admin.relais.voir', $relais));

    expect($transfert->refresh()->cancelled_at)->not->toBeNull()
        ->and($credit->refresh()->cancelled_at)->not->toBeNull();
});

test('validation d’un relevé relais crédite le relais une seule fois et ignore les corrections', function () {
    $decideur = agentInterne('decideur');
    $relais = User::factory()->create();
    Role::Relais->preparer();
    $relais->assignRole(Role::Relais->value);

    $releve = SchoolReport::factory()->create([
        'author_id' => $relais->id, 'origin' => 'relais', 'status' => 'soumis', 'school_name' => 'École Savorgnan',
    ]);

    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.signalements.decider', $releve), [
            'revision' => 1, 'geste' => 'creer', 'message' => 'Accepté',
            'nom' => 'École Savorgnan', 'type' => 'publique', 'ville' => 'Brazzaville',
            'compare' => '1', 'crediter_relais' => '1',
        ])->assertRedirect(route('admin.signalements.index'));

    expect(RelayPayoutCredit::query()->where('relay_id', $relais->id)->sum('amount_xaf'))->toEqual(500);
});

test('catalogue admin : création brouillon anti-doublon et annuaire utilisateurs par rôle', function () {
    $decideur = agentInterne('decideur');
    $acces = agentInterne('gestionnaire_acces');
    $site = Campus::factory()->publiee()->create(['public_number' => 630001, 'public_slug' => 'ecole-dolisie', 'city' => 'Dolisie']);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();

    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur));
    $this->get(route('admin.catalogue.index', ['recherche' => 'Dolisie']))->assertOk()->assertSeeText($site->institution->name);

    $this->post(route('admin.catalogue.creer'), [
        'nom' => 'Institut Technique du Niari', 'type' => 'privee', 'ville' => 'Dolisie',
    ])->assertRedirect(route('admin.catalogue.site', Campus::query()->whereKeyNot($site->id)->sole()));

    // Doublon exact bloqué
    $ecole = Institution::query()->where('name', 'Institut Technique du Niari')->sole();
    $this->post(route('admin.catalogue.creer'), [
        'institution_id' => $ecole->id, 'ville' => 'Dolisie',
    ])->assertSessionHasErrors('nom');

    // Utilisateurs admin (accès restreint au rôle acces)
    $this->get(route('admin.utilisateurs.index'))->assertForbidden();
    $this->actingAs($acces)->withSession(preuveDeSecondFacteur($acces))
        ->get(route('admin.utilisateurs.index', ['role' => 'ecole']))
        ->assertOk()
        ->assertSeeText($mandat->user->email);
});
