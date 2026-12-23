<?php

use App\Models\ProgramProposal;
use App\Models\SchoolMembership;

it('sépare la décision et la publication et rend le deuxième clic inoffensif', function () {
    $item = ProgramProposal::factory()->create();
    $decideur = agentInterne('decideur');
    $publier = agentInterne('publication');
    $url = route('admin.formations.agir', [$item->campus_id, $item]);
    $publication = route('admin.formations.publier', [$item->campus_id, $item]);
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur));
    $this->get(route('admin.formations.index'))->assertOk()->assertSeeText('Anglais du soir');
    $this->post($url, ['geste' => 'approuver', 'revision' => 1])->assertRedirect();
    expect($item->refresh()->status)->toBe('acceptee');
    $this->post($publication, ['revision' => 2])->assertForbidden();
    $this->assertDatabaseCount('campus_programs', 0);
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier));
    $this->post($publication, ['revision' => 1])->assertSessionHasErrors('demande');
    $this->assertDatabaseCount('campus_programs', 0);
    $this->post($publication, ['revision' => 2])->assertRedirect();
    $this->post($publication, ['revision' => 2])->assertRedirect();
    $this->assertDatabaseCount('campus_programs', 1);
    expect($item->refresh()->status)->toBe('diffusee');
    $this->get($item->campus->adressePublique())->assertOk()->assertSeeText('Anglais du soir');
});

it('bloque la publication si le mandat de l’auteur est suspendu', function () {
    $item = ProgramProposal::factory()->create();
    $decideur = agentInterne('decideur');
    $publier = agentInterne('publication');
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.formations.agir', [$item->campus_id, $item]), ['geste' => 'approuver', 'revision' => 1])->assertRedirect();
    SchoolMembership::findOrFail($item->membership_id)->update(['status' => 'suspendu']);
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.formations.publier', [$item->campus_id, $item]), ['revision' => 2])->assertSessionHasErrors('mandat');
    $this->assertDatabaseCount('campus_programs', 0);
});
