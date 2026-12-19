<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli' || getenv('NTANOVA_JEU') !== 'fictif') {
    exit(1);
}
umask(0077);
$racine = getcwd();
if (!$racine || !str_ends_with($racine,'/apps/laravel')) {
    throw new LogicException('Racine du serveur requise.');
}
require $racine.'/vendor/autoload.php';
$app = require $racine.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$dossier = getenv('DB_HOST');
if (! $app->environment('local') || config('espaces.hotes.site') !== 'ntanova.test'
    || ! in_array(basename($dossier), ['atelier', 'recette', 'demonstration','reprise'], true)
    || dirname($dossier) !== getenv('HOME').'/.local/share/ntanova-espaces'
    || realpath($dossier) !== $dossier || config('database.default') !== 'pgsql'
    || DB::connection()->getConfig('host') !== $dossier || DB::connection()->getConfig('database') !== 'ntanova_fictive'
    || DB::scalar("select current_database() = 'ntanova_fictive' and current_user = 'espaces' and inet_server_addr() is null and current_setting('data_directory') = ?", [$dossier.'/pg']) !== true) {
    throw new LogicException('Instance locale dédiée requise.');
}
