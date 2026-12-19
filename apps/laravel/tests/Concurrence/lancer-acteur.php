<?php

/**
 * Point d'entrée d'un acteur de test de concurrence : `php tests/Concurrence/lancer-acteur.php <geste> <json> <barrière 0|1>`.
 * Réservé aux tests : jamais appelé par l'application.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concurrence\ActeurConcurrent;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $geste, $json, $parBarriere] = $argv;

if (DB::connection()->getDatabaseName() !== 'ntanova_concurrence') {
    fwrite(STDERR, "Cet acteur ne tourne que sur ntanova_concurrence.\n");
    exit(2);
}

DB::statement("set lock_timeout = '30s'");

if ($parBarriere === '1') {
    // Le test tient le verrou exclusif ; chaque acteur le demande en partagé, donc tous attendent, puis tous partent ensemble.
    DB::select('select pg_advisory_lock_shared(7310, 1)');
    DB::select('select pg_advisory_unlock_shared(7310, 1)');
}

$arguments = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

try {
    $resultat = ['ok' => true, 'valeur' => $app->make(ActeurConcurrent::class)->jouer($geste, $arguments)];
} catch (Throwable $erreur) {
    $resultat = [
        'ok' => false,
        'classe' => $erreur::class,
        'message' => $erreur->getMessage(),
        'sqlstate' => $erreur instanceof QueryException ? ($erreur->errorInfo[0] ?? null) : null,
    ];
}

echo "\nRESULTAT:".json_encode($resultat, JSON_THROW_ON_ERROR)."\n";
