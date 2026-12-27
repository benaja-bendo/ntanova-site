<?php

use App\Actions\Relais\GererMissions;
use App\Actions\Relais\GererPaieRelais;
use App\Models\Campus;
use App\Models\RelayMission;
use App\Models\RelayPayoutCredit;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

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
        expect($lu)->not->toContain('mission', $nom)->and($page->getContent())->not->toContain('/admin/missions', $nom);
    }
});

it('l’adresse directe des missions répond comme une page absente, et ce qu’elles ont fait gagner reste dû', function () {
    Route::domain('relais.exemple.test')->middleware('web')->group(base_path('routes/terrain.php'));
    $agent = agentInterne('fondateur');
    $relais = agentInterne('relais');
    $champs = ['relay_id' => $relais->id, 'city' => 'Pointe-Noire', 'title' => 'Relever l’enseigne', 'amount_xaf' => 1000];
    $faite = app(GererMissions::class)->confier($agent, $champs);
    app(GererMissions::class)->clore($agent, $faite->id, 'terminee', null);
    $ouverte = app(GererMissions::class)->confier($agent, $champs);

    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    $this->get('/admin/missions')->assertNotFound();
    $this->post('/admin/missions', $champs)->assertNotFound();
    $this->post('/admin/missions/'.$ouverte->id.'/clore', ['status' => 'terminee'])->assertNotFound();
    // Ni l'appel direct du geste de paie, ni son formulaire ne notent plus un gain de mission.
    expect(fn () => app(GererPaieRelais::class)->ajouterGain($agent, ['relay_id' => $relais->id, 'kind' => 'mission', 'amount_xaf' => 500, 'earned_on' => '2026-12-01', 'reason' => 'Visite']))->toThrow(ValidationException::class);

    // Rien n'est effacé : la visite ouverte reste ouverte, la visite faite reste comptée et lisible.
    expect(RelayMission::query()->orderBy('created_at')->pluck('status')->sort()->values()->all())->toBe(['ouverte', 'terminee'])
        ->and(RelayPayoutCredit::sole())->kind->toBe('mission')->source_id->toBe($faite->id)
        ->and(app(GererPaieRelais::class)->solde($relais->id)['solde'])->toBe(1000);
    $this->get(route('admin.relais.voir', $relais))->assertOk()->assertSeeText('Visite : Relever l’enseigne');

    // Ce que le téléphone interroge ne connaît ni mission ni paie.
    $this->actingAs($relais)->withHeader('X-Relais-Auteur', $relais->id);
    foreach (['missions', 'paie', 'numero-de-paie'] as $adresse) {
        $this->getJson('http://relais.exemple.test/api/v1/moi/'.$adresse)->assertNotFound();
    }
    $this->postJson('http://relais.exemple.test/api/v1/moi/missions/'.$ouverte->id.'/pas-pu')->assertNotFound();
    $this->getJson('http://relais.exemple.test/api/v1/moi')->assertOk();
});
