<?php

use App\Enums\Role;
use App\Http\Middleware\LierSession;
use App\Models\User;
use Illuminate\Support\Facades\Route;

it('l’espace relais ne connaît plus les missions ni la paie, et ouvre toujours la collecte', function () {
    config([
        'app.url' => 'https://ntanova.test', 'espaces.relais' => $dossier = sys_get_temp_dir().'/relais-'.uniqid(),
        'espaces.hotes' => ['site' => 'ntanova.test', 'ecole' => 'ecole.ntanova.test', 'relais' => 'relais.ntanova.test'],
    ]);
    mkdir($dossier);
    file_put_contents($dossier.'/index.html', '<!doctype html><title>Collecte</title>');
    Route::middleware('web')->group(base_path('routes/web.php'));
    Route::getRoutes()->refreshNameLookups();
    Role::Relais->preparer();
    $relais = User::factory()->create();
    $relais->assignRole(Role::Relais->value);
    // La liaison de la session à son espace a ses propres tests ; le compte et le rôle restent exigés ici.
    $this->withoutMiddleware(LierSession::class)->actingAs($relais);

    foreach (['/missions', '/missions/abc', '/mission/abc', '/paie'] as $adresse) {
        $this->get('https://relais.ntanova.test'.$adresse)->assertNotFound();
    }
    foreach (['/', '/ajouter/1', '/fiches', '/compte', '/aide'] as $adresse) {
        $this->get('https://relais.ntanova.test'.$adresse)->assertOk();
    }
    unlink($dossier.'/index.html');
    rmdir($dossier);
});
