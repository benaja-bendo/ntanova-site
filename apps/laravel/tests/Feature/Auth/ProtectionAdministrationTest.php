<?php

use App\Http\Middleware\ExigerAdministration;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

test('chaque route interne impose authentification, adresse vérifiée et second facteur', function () {
    $internes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'admin'));
    expect($internes->count())->toBeGreaterThan(30);
    foreach ($internes as $route) {
        $controles = $route->gatherMiddleware();
        expect($controles)->toContain('auth', 'verified')
            ->and(collect($controles)->contains(fn ($controle) => Str::before($controle, ':') === 'administration'))->toBeTrue($route->uri());
    }
});

test('la date manquante, dépassée ou incohérente du second facteur oblige à se reconnecter', function (string $etat) {
    $compte = agentInterne();
    $session = preuveDeSecondFacteur($compte);
    $session[ExigerAdministration::CLE_SESSION]['a'] = match ($etat) {
        'depassee' => now()->subMinutes(config('session.lifetime'))->timestamp,
        'future' => now()->addMinute()->timestamp,
        default => null,
    };
    $this->actingAs($compte)->withSession($session)->get(route('admin'))->assertRedirect(route('login'));
    $this->assertGuest();
})->with(['depassee', 'future', 'absente']);

test('les actions de décision et publication refusent un simple relecteur avant toute consultation', function () {
    $lecteur = agentInterne('relecteur');
    $this->actingAs($lecteur)->withSession(preuveDeSecondFacteur($lecteur));
    foreach (['approuver', 'refuser'] as $geste) {
        $this->post(route('admin.relecture.agir', Str::uuid()), ['geste' => $geste, 'revision' => 1, 'message' => 'Motif de test'])->assertForbidden();
    }
    foreach (['publier', 'verifier', 'retirer'] as $geste) {
        $this->post(route('admin.accords.traiter', Str::uuid()), ['geste' => $geste])->assertForbidden();
    }
});
