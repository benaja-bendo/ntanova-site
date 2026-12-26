<?php

use App\Http\Middleware\RelireAvantDAgir;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\PublicRequest;

it('réserve le contenu à l’administrateur et protège la version ouverte', function () {
    $demande = PublicRequest::factory()->create();
    $url = route('admin.messages.detail', $demande);
    $autre = agentInterne('relecteur');
    $this->actingAs($autre)->withSession(preuveDeSecondFacteur($autre))->get($url)->assertForbidden();
    $admin = agentInterne();
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))->get(route('admin.messages.index'))
        ->assertOk()->assertSee($demande->id)->assertDontSee('Question fictive');
    $this->get($url)->assertOk()->assertDontSee('Question fictive')->assertSeeText('Ouvrir le message');
    $this->post($url, ['geste' => 'ouvrir', 'version' => 1])->assertRedirect();
    $this->get($url)->assertOk()->assertSeeText('Question fictive');
    // Une version dépassée ne change rien, et l'écran le dit au lieu d'une page d'erreur.
    $this->post($url, ['geste' => 'attendre', 'version' => 1])->assertSessionHasErrors(['demande' => RelireAvantDAgir::CHANGEE]);
    expect($demande->refresh()->state)->toBe('ouverte');
    $this->post($url, ['geste' => 'classer', 'version' => 2, 'decision' => 'fiche_juste'])->assertSessionHasErrors('demande');
    $this->post($url, ['geste' => 'classer', 'version' => 2])->assertSessionHasNoErrors();
    expect($demande->refresh()->state)->toBe('close');
    $this->get($url)->assertOk()->assertSeeText('Rouvrir ce message');
});

it('ne dit une information retirée qu’après la vérification, la relecture et l’absence sur la page', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 700612, 'public_slug' => 'texte']);
    $demande = PublicRequest::factory()->create(['kind' => 'retrait', 'campus_id' => $site->id, 'reply_channel' => 'email', 'reply_state' => 'a_faire']);
    $url = route('admin.messages.detail', $demande);
    $admin = agentInterne();
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin));
    $this->post($url, ['geste' => 'ouvrir', 'version' => 1])->assertRedirect();
    $this->get($url)->assertOk()->assertSeeText('Vérifier qui demande');
    foreach (['fait', 'classer'] as $trop) {
        $this->post($url, ['geste' => $trop, 'version' => 2, 'relu' => 1, 'reponse' => 'faite'])->assertSessionHasErrors('demande');
    }
    $this->post($url, ['geste' => 'verifier', 'version' => 2, 'controle' => 'autre'])->assertSessionHasErrors('demande');
    $this->post($url, ['geste' => 'verifier', 'version' => 2, 'controle' => 'direction'])->assertSessionHasNoErrors();
    $this->post($url, ['geste' => 'fait', 'version' => 3])->assertSessionHasErrors('demande');
    $this->post($url, ['geste' => 'fait', 'version' => 3, 'relu' => 1])->assertSessionHasNoErrors();
    $this->post($url, ['geste' => 'classer', 'version' => 4])->assertSessionHasErrors('demande');
    $this->post($url, ['geste' => 'classer', 'version' => 4, 'reponse' => 'faite', 'jour' => now('Africa/Brazzaville')->addDay()->toDateString()])->assertSessionHasErrors('demande');
    $this->post($url, ['geste' => 'classer', 'version' => 4, 'reponse' => 'faite', 'jour' => now('Africa/Brazzaville')->toDateString()])->assertSessionHasNoErrors();
    expect($demande->refresh()->state)->toBe('close')->and($demande->decision)->toBe('retiree');
});

it('mène d’une demande de retrait à l’écran qui retire le prix ou le numéro en ligne', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 700611, 'public_slug' => 'retrait', 'public_phone' => '242060000051', 'public_phone_agreed_on' => '2026-10-02']);
    $demande = PublicRequest::factory()->create(['kind' => 'retrait', 'campus_id' => $site->id, 'reply_channel' => 'email', 'reply_state' => 'a_faire']);
    $url = route('admin.messages.detail', $demande);
    $numero = route('admin.accords.site', [$site, 'telephone']);
    $prix = route('admin.accords.site', [$site, 'frais']);
    $admin = agentInterne();
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin));
    $this->get($url)->assertOk()->assertDontSee($numero);
    $this->post($url, ['geste' => 'ouvrir', 'version' => 1])->assertRedirect();
    $this->get($url)->assertOk()->assertSeeTextInOrder(['En ligne aujourd’hui, à voir ou à retirer :', 'son numéro'])->assertSee('href="'.$numero.'"', false)->assertDontSee($prix);

    CampusFee::factory()->for($site)->create(['cycle' => CampusCycle::factory()->for($site)->create(['cycle' => 'primaire'])->cycle]);
    $this->get($url)->assertOk()->assertSeeTextInOrder(['En ligne aujourd’hui, à voir ou à retirer :', 'ses prix', 'et', 'son numéro'])->assertSee('href="'.$prix.'"', false);

    $site->forceFill(['publication' => 'retiree', 'retired_at' => now()])->save();
    $this->get($url)->assertOk()->assertDontSeeText('En ligne aujourd’hui');
});
