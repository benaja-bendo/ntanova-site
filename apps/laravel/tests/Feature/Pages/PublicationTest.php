<?php

use App\Actions\Pages\ChangerPublication;
use App\Models\Campus;
use App\Models\PageProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Models\Activity;

beforeEach(fn () => $this->seed(RoleSeeder::class));

test('seule la dernière version approuvée est servie puis constatée, un retrait prime sur tout rejeu', function () {
    $site = Campus::factory()->publiee()->create(['label' => 'Site Centre', 'public_slug' => 'les-palmiers', 'public_number' => 615932, 'shifts' => ['matin']]);
    $url = '/ecoles/les-palmiers-615932/';
    $temoin = Campus::factory()->publiee()->create(['public_slug' => 'les-plateaux', 'public_number' => 615931, 'shifts' => ['soir']]);
    $auteur = User::factory()->withTwoFactor()->create();
    $auteur->assignRole('publication');
    $mandat = SchoolMembership::factory()->gestionnaire($site)->for($auteur)->create();
    $item = PageProposal::factory()->create(['membership_id' => $mandat->id, 'shifts' => ['journee'],
        'dialogue' => [['geste' => 'repondre', 'texte' => 'Information confidentielle']]]);
    $lecteur = User::factory()->withTwoFactor()->create();
    $lecteur->assignRole('relecteur');
    $publicateur = User::factory()->withTwoFactor()->create();
    $publicateur->assignRole('publication');
    $publier = route('admin.publication.publier', $item);
    $this->get($url)->assertOk()->assertSee('Le matin seulement')->assertDontSee('Toute la journée');
    $this->actingAs($lecteur)->withSession(preuveDeSecondFacteur($lecteur))->post($publier, ['revision' => 1])->assertForbidden();
    $this->actingAs($publicateur)->withSession(preuveDeSecondFacteur($publicateur))->post($publier, ['revision' => 1])->assertSessionHasErrors('demande');
    $decideur = User::factory()->withTwoFactor()->create();
    $decideur->assignRole('decideur');
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))->post(route('admin.relecture.agir', $item), ['revision' => 1, 'geste' => 'approuver'])->assertRedirect();
    $this->actingAs($auteur)->withSession(preuveDeSecondFacteur($auteur))->post($publier, ['revision' => 2])->assertForbidden();
    $this->actingAs($publicateur)->withSession(preuveDeSecondFacteur($publicateur))->post($publier, ['revision' => 1])->assertSessionHasErrors('demande');
    $this->post($publier, ['revision' => 2])->assertRedirect();
    $this->post($publier, ['revision' => 2])->assertRedirect();
    expect(Activity::where('event', 'publier')->count())->toBe(1);
    expect($item->refresh()->status)->toBe('diffusee');
    $html = $this->get($url)->assertOk()->assertSee('Toute la journée')->assertDontSee('Information confidentielle')
        ->assertDontSee($auteur->email)->assertDontSee($auteur->id)->assertDontSee($item->id)->getContent();
    $this->get('/ecoles/les-plateaux-615931/')->assertSee('Le soir');
    $this->get('/ecoles/615932/')->assertRedirect(url($url).'/');
    config(['app.url' => 'http://127.0.0.1:8120']);
    Http::preventStrayRequests();
    Http::fake(['http://127.0.0.1:8120'.$url => Http::sequence()
        ->push('Indisponible', 503)->push(str_replace('Toute la journée', 'Le soir', $html))->push($html)]);
    foreach ([1, 2] as $essai) {
        // Une panne ne fait plus échouer le passage ; la demande attend son prochain essai, pas avant l'heure dite.
        $this->artisan('pages:constater')->assertSuccessful();
        expect($item->refresh()->status)->toBe('diffusee')->and($item->check_attempts)->toBe($essai)->and($item->observed_at)->toBeNull();
        $this->artisan('pages:constater')->assertSuccessful();
        Http::assertSentCount($essai);
        $this->travel(15)->minutes();
    }
    $this->artisan('pages:constater')->assertSuccessful();
    expect($item->refresh()->status)->toBe('constatee');
    Http::assertSentCount(3);
    $this->post(route('admin.publication.retirer', $site), ['version' => 1, 'motif' => 'Décision fictive'])->assertRedirect();
    $this->get($url)->assertNotFound();
    $this->get('/ecoles/615932/')->assertNotFound();
    $this->get('/ecoles/')->assertDontSee('Site Centre');
    $this->post($publier, ['revision' => 2])->assertSessionHasErrors('demande');
    expect($site->refresh()->private_status)->toBe('ouvert');
    expect($auteur->can('entrer', [$site, $mandat]))->toBeTrue();
    $this->actingAs($auteur)->get(route('ecole.page.espace', $site->public_number))->assertOk();
    expect($temoin->refresh()->shifts)->toBe(['soir']);
});

test('la suspension interne seule ne retire aucune fiche et ne rend publique aucune autre page', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 521223, 'public_slug' => 'universite', 'private_status' => 'suspendu']);
    $this->get('/ecoles/universite-521223/')->assertOk();
    $this->get('/ecoles/ancienne-521223/')->assertNotFound();
    $site->delete();
    $this->get('/ecoles/universite-521223/')->assertNotFound();
});

test('la reprise exige une nouvelle décision et conserve le numéro réservé', function () {
    $compte = User::factory()->withTwoFactor()->create();
    $compte->assignRole('publication');
    $site = Campus::factory()->create();
    $droit = SchoolMembership::factory()->gestionnaire($site)->create();
    $creer = fn (int $version) => PageProposal::factory()->create(['membership_id' => $droit->id, 'decided_by' => User::factory()->create()->id, 'decided_at' => now(), 'status' => 'acceptee', 'base_version' => $version]);
    $ancien = $creer(0);
    $this->actingAs($compte)->withSession(preuveDeSecondFacteur($compte))->post(route('admin.publication.publier', $ancien), ['revision' => 1])->assertRedirect();
    $url = $site->refresh()->adressePublique();
    $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $this->post(route('admin.publication.retirer', $site), ['version' => 1, 'motif' => 'Attente de vérification'])->assertRedirect();
    $this->post(route('admin.publication.reprendre', $site), ['version' => 2, 'motif' => 'Reprise sans les anciens horaires'])->assertRedirect();
    $this->get($url)->assertNotFound();
    $this->post(route('admin.publication.publier', $ancien), ['revision' => 1])->assertSessionHasErrors('demande');
    $nouveau = $creer(3);
    $this->post(route('admin.publication.publier', $nouveau), ['revision' => 1])->assertRedirect();
    $this->get($url)->assertOk()->assertSee('Le matin seulement');
    expect($site->refresh()->adressePublique())->toBe($url);
    refuseParLaBase(fn () => Campus::query()->whereKey($site->id)->update(['public_number' => $site->public_number === 655130 ? 655131 : 655130]));
});

test('la vérification locale refuse un hôte externe et perd devant un retrait en cours de lecture', function () {
    $site = Campus::factory()->publiee()->create(['public_slug' => 'test', 'public_number' => 615932, 'page_version' => 1, 'shifts' => ['matin']]);
    $droit = SchoolMembership::factory()->gestionnaire($site)->create();
    $item = PageProposal::factory()->create(['membership_id' => $droit->id, 'status' => 'diffusee']);
    $html = $this->get('/ecoles/test-615932/')->getContent();
    $agent = User::factory()->create();
    $agent->assignRole('publication');
    Http::preventStrayRequests();
    Http::fake(function () use ($site, $html, $agent) {
        app(ChangerPublication::class)->handle($agent, $site->id, 1, 'Retrait', true);

        return Http::response($html);
    });
    config(['app.url' => 'http://localhost.exemple.test']);
    $this->artisan('pages:constater')->assertFailed();
    Http::assertNothingSent();
    config(['app.url' => 'http://localhost']);
    $this->artisan('pages:constater')->assertSuccessful();
    expect($item->refresh()->status)->toBe('remplacee');
});

test('une version acceptée attend tant que l’espace privé du site est suspendu', function () {
    $site = Campus::factory()->publiee()->create(['public_slug' => 'test', 'public_number' => 615932, 'shifts' => ['matin']]);
    $droit = SchoolMembership::factory()->gestionnaire($site)->create();
    $item = PageProposal::factory()->create(['membership_id' => $droit->id, 'shifts' => ['soir'], 'status' => 'acceptee',
        'decided_by' => User::factory()->create()->id, 'decided_at' => now()]);
    $agent = agentInterne('publication');
    $site->forceFill(['private_status' => 'suspendu'])->save();

    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('admin.publication.index'))->assertOk()
        ->assertSee('Espace de l’école suspendu')->assertDontSee('Publier les horaires');
    $this->post(route('admin.publication.publier', $item), ['revision' => 1])->assertConflict();
    expect($site->refresh()->shifts)->toBe(['matin'])->and($item->refresh()->status)->toBe('acceptee');

    $site->forceFill(['private_status' => 'ouvert'])->save();
    $this->post(route('admin.publication.publier', $item), ['revision' => 1])->assertRedirect();
    expect($site->refresh()->shifts)->toBe(['soir']);
});
