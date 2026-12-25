<?php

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
    $this->get($url)->assertOk()->assertDontSee('Question fictive')->assertSeeText('Ouvrir la demande');
    $this->post($url, ['geste' => 'ouvrir', 'version' => 1])->assertRedirect();
    $this->get($url)->assertOk()->assertSeeText('Question fictive');
    $this->post($url, ['geste' => 'attendre', 'version' => 1])->assertConflict();
    $this->post($url, ['geste' => 'clore', 'version' => 2])->assertSessionHasErrors('demande');
    $this->post($url, ['geste' => 'decider', 'version' => 2, 'decision' => 'traitee'])->assertRedirect();
    $this->post($url, ['geste' => 'clore', 'version' => 3])->assertRedirect();
    expect($demande->refresh()->state)->toBe('close');
    $this->get($url)->assertOk()->assertSeeText('Rouvrir la demande');
});

it('n’enregistre aucun retrait avant vérification et constat', function () {
    $demande = PublicRequest::factory()->create(['kind' => 'retrait', 'reply_channel' => 'email', 'reply_state' => 'a_faire']);
    $url = route('admin.messages.detail', $demande);
    $admin = agentInterne();
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin));
    $this->post($url, ['geste' => 'ouvrir', 'version' => 1])->assertRedirect();
    $this->get($url)->assertOk()->assertSeeText('Suivi du retrait');
    $this->post($url, ['geste' => 'base', 'version' => 2])->assertSessionHasErrors('demande');
    $this->post($url, ['geste' => 'verifier', 'version' => 2, 'controle' => 'direction'])->assertRedirect();
    $this->post($url, ['geste' => 'cibler', 'version' => 3, 'cibles' => ['texte']])->assertRedirect();
    $this->post($url, ['geste' => 'base', 'version' => 4])->assertSessionHasErrors('demande');
    $this->post($url, ['geste' => 'base', 'version' => 4, 'texteRelu' => 1])->assertRedirect();
    $this->post($url, ['geste' => 'publier', 'version' => 5])->assertRedirect();
    $jour = now('Africa/Brazzaville')->toDateString();
    $this->post($url, ['geste' => 'constater', 'version' => 6, 'essai' => $jour, 'production' => $jour])->assertRedirect();
    $this->post($url, ['geste' => 'clore', 'version' => 7])->assertSessionHasErrors('demande');
    $this->post($url, ['geste' => 'repondre', 'version' => 7, 'jour' => $jour])->assertRedirect();
    $this->post($url, ['geste' => 'clore', 'version' => 8])->assertRedirect();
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
