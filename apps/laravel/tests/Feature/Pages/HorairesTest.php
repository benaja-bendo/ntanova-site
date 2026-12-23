<?php

use App\Models\Campus;
use App\Models\PageProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

function acteurPage(string $role): User
{
    $compte = User::factory()->withTwoFactor()->create();
    $compte->assignRole($role);

    return $compte;
}

beforeEach(fn () => $this->seed(RoleSeeder::class));

test('prévisualiser, envoyer, répondre et faire approuver la version exacte sans la publier', function () {
    $site = Campus::factory()->publiee()->create(['shifts' => ['matin']]);
    $mandat = SchoolMembership::factory()->gestionnaire($site)->create();
    $url = route('horaires.fiche', [$mandat, $site]);
    $agent = acteurPage('relecteur');
    $decideur = acteurPage('decideur');
    $contenu = ['horaires' => ['soir', 'apres_midi'], 'envoi' => (string) Str::uuid(), 'version' => 0];
    $this->actingAs($mandat->user)->get($url)->assertOk()->assertSee('Le matin seulement');
    $this->post($url, ['geste' => 'apercu'] + $contenu)->assertOk()->assertSeeInOrder(['L’après-midi', 'Le soir']);
    $this->assertDatabaseCount('page_proposals', 0);
    $this->post($url, ['geste' => 'envoyer'] + $contenu)->assertRedirect($url);
    $this->post($url, ['geste' => 'envoyer'] + $contenu)->assertRedirect($url);
    $this->post($url, ['geste' => 'envoyer', 'horaires' => ['journee']] + $contenu)->assertConflict();
    $proposition = PageProposal::sole();
    $avis = route('admin.relecture.agir', $proposition);
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('admin.relecture'))->assertOk()->assertSee('Le soir');
    $this->post($avis, ['geste' => 'approuver', 'revision' => 1])->assertForbidden();
    $this->post($avis, ['geste' => 'preciser', 'revision' => 1, 'message' => 'Le soir aussi ?'])->assertRedirect();
    $this->actingAs($mandat->user)->get($url)->assertSee('Le soir aussi ?');
    $this->post(route('horaires.reagir', [$mandat, $site, $proposition]), ['geste' => 'repondre', 'revision' => 2, 'message' => 'Confirmation privée.'])->assertRedirect($url);
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))->post($avis, ['geste' => 'approuver', 'revision' => 1])->assertSessionHasErrors('demande');
    $this->post($avis, ['geste' => 'approuver', 'revision' => 3])->assertRedirect();
    expect($proposition->refresh()->status)->toBe('acceptee');
    expect($site->refresh()->shifts)->toBe(['matin']);
    $this->actingAs($mandat->user)->get($url)->assertSee('Acceptée, en attente de mise en ligne');
    expect(Activity::where('log_name', 'page')->count())->toBe(4);
    expect(Activity::all()->toJson())->not->toContain('Confirmation privée.');
});

test('la proposition reste liée à son auteur et à son périmètre, refus motivé et nouvel envoi possibles', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 610060, 'public_slug' => 'horaires']);
    $autre = Campus::factory()->publiee()->create();
    $auteur = acteurPage('decideur');
    $mandat = SchoolMembership::factory()->gestionnaire($site)->for($auteur)->create();
    $collegue = SchoolMembership::factory()->gestionnaire($site)->create();
    $url = route('horaires.fiche', [$mandat, $site]);
    $envoi = ['geste' => 'envoyer', 'horaires' => ['matin'], 'version' => 0, 'envoi' => (string) Str::uuid()];
    $this->actingAs($auteur)->withSession(preuveDeSecondFacteur($auteur));
    $this->get(route('horaires.fiche', [$mandat, $autre]))->assertNotFound();
    $this->post($url, ['horaires' => ['inconnu']] + $envoi)->assertSessionHasErrors('horaires.0');
    $this->post($url, $envoi)->assertRedirect();
    $proposition = PageProposal::sole();
    $avis = route('admin.relecture.agir', $proposition);
    $this->post($avis, ['geste' => 'approuver', 'revision' => 1])->assertForbidden();
    $this->actingAs($collegue->user)->post(route('horaires.reagir', [$collegue, $site, $proposition]), ['geste' => 'retirer', 'revision' => 1])->assertForbidden();
    $admin = acteurPage('decideur');
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))->post($avis, ['geste' => 'refuser', 'revision' => 1])->assertSessionHasErrors('message');
    $this->post($avis, ['geste' => 'refuser', 'revision' => 1, 'message' => 'Vérifiez la période.'])->assertRedirect();
    $this->actingAs($auteur)->get($url)->assertSee('Vérifiez la période.');
    $this->get(route('ecole.page.hub', $site->public_number))->assertOk()->assertSeeText('Vérifiez la période.')->assertSee($url, false);
    $this->post($url, ['envoi' => (string) Str::uuid()] + $envoi)->assertRedirect();
    $seconde = PageProposal::where('status', 'envoyee')->sole();
    $this->post(route('horaires.reagir', [$mandat, $site, $seconde]), ['geste' => 'retirer', 'revision' => 1])->assertRedirect();
    expect($seconde->refresh()->status)->toBe('retiree');
    $mandat->update(['status' => 'suspendu']);
    $this->post($url, $envoi)->assertNotFound();
    expect($autre->fresh()->shifts)->toBe([]);
});
