<?php

use App\Actions\Relais\GererMissions;
use App\Models\Campus;

it('aucun écran de l’administration ne parle des visites confiées, même quand il en reste une en base', function () {
    $agent = agentInterne('fondateur');
    $relais = agentInterne('relais');
    $site = Campus::factory()->publiee()->create(['public_number' => 750301, 'public_slug' => 'ecole-visitee']);
    $confier = fn () => app(GererMissions::class)->confier($agent, ['relay_id' => $relais->id, 'campus_id' => $site->id, 'city' => 'Pointe-Noire', 'title' => 'Relever l’enseigne', 'amount_xaf' => 500]);
    app(GererMissions::class)->clore($agent, $confier()->id, 'terminee', null);
    $confier();

    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    foreach (['admin' => [], 'admin.relais' => [], 'admin.relais.voir' => $relais, 'admin.signalements.index' => [], 'admin.groupe' => 'relais', 'admin.catalogue.site' => $site, 'admin.historique' => []] as $nom => $cible) {
        $page = $this->get(route($nom, $cible))->assertOk();
        $lu = mb_strtolower(strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', ' ', $page->getContent())));
        expect($lu)->not->toContain('mission', $nom)->and($page->getContent())->not->toContain(route('admin.missions.index'), $nom);
    }
});
