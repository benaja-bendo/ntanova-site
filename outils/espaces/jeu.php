<?php

// Outil de construction locale. Il n'entre ni dans le serveur HTTP ni dans la livraison.
use App\Actions\Reprise\ReprendreDepuisSupabase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

if (PHP_SAPI !== 'cli' || getenv('NTANOVA_JEU') !== 'fictif') {
    exit(1);
}
umask(0077);
$racine = dirname(__DIR__, 2).'/apps/laravel';
require $racine.'/vendor/autoload.php';
$app = require $racine.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$dossier = getenv('DB_HOST');
if (! $app->environment('local') || config('espaces.hotes.site') !== 'ntanova.test'
    || ! in_array(basename($dossier), ['atelier', 'recette', 'demonstration'], true)
    || dirname($dossier) !== getenv('HOME').'/.local/share/ntanova-espaces'
    || realpath($dossier) !== $dossier || config('database.default') !== 'pgsql'
    || DB::connection()->getConfig('host') !== $dossier || DB::connection()->getConfig('database') !== 'ntanova_fictive'
    || DB::scalar("select current_database() = 'ntanova_fictive' and current_user = 'espaces' and inet_server_addr() is null and current_setting('data_directory') = ?", [$dossier.'/pg']) !== true) {
    throw new LogicException('Instance locale dédiée requise.');
}
if (DB::table('import_snapshots')->exists() || DB::table('users')->exists()
    || DB::scalar("select exists(select 1 from pg_database where datname='ntanova_source_test')")) {
    throw new LogicException('Jeu déjà chargé ou cible occupée. Aucune réinitialisation implicite.');
}
$secret = bin2hex(random_bytes(9)).'Aa!';
$hash = Hash::make($secret);
file_put_contents($dossier.'/acces', $secret."\n", LOCK_EX);
$source = Source::preparer();
$comptes = [];
foreach ([
    'alex' => 'Alex Atelier', 'admin' => 'Camille Administration', 'page' => 'Morgan Page',
    'relais' => 'Lou Terrain', 'visite' => 'Noa Visite', 'prof' => 'Sacha Professeur',
    'famille' => 'Claude Parent', 'eleve' => 'Eli Élève', 'ancien' => 'Ariel Ancien',
    'direction' => 'Ange Direction', 'collegue' => 'Ari Collègue', 'suspendu' => 'Sam Suspendu',
    'depart' => 'Jo Départ', 'seconde' => 'Charlie Atelier', 'google' => 'Alix Simulation',
] as $alias => $nom) {
    $comptes[$alias] = Source::compte($source, ['email' => $alias.'@exemple.test', 'encrypted_password' => $hash], $nom);
}
$source->table('auth.identities')->insert([
    'provider' => 'google', 'provider_id' => 'simulation-001', 'user_id' => $comptes['google'],
    'identity_data' => json_encode(['sub' => 'simulation-001', 'email' => 'google@exemple.test', 'email_verified' => true], JSON_THROW_ON_ERROR),
]);
Source::administrateur($source, $comptes['admin']);
Source::relais($source, $comptes['alex']);
Source::relais($source, $comptes['relais']);
Source::relais($source, $comptes['suspendu'], 'suspendu');

$lieux = [];
foreach ([
    ['Congo', 'country', null],
    ['Brazzaville', 'department', 0], ['Brazzaville', 'city', 1], ['Bacongo', 'arrondissement', 2], ['Jardins fictifs', 'quarter', 3],
    ['Pointe-Noire', 'department', 0], ['Pointe-Noire', 'city', 5], ['Tié-Tié', 'arrondissement', 6], ['Palmiers fictifs', 'quarter', 7],
    ['Makélékélé', 'arrondissement', 2], ['Rive fictive', 'quarter', 9],
] as $index => [$nom, $genre, $parent]) {
    $lieux[$index] = [
        'id' => (string) Str::uuid(), 'name' => $nom, 'slug' => Str::slug($nom), 'kind' => $genre, 'country_code' => 'CG',
        'level' => $parent === null ? 0 : $lieux[$parent]['level'] + 1,
        'path' => ($parent === null ? '' : $lieux[$parent]['path'].'.').Str::slug($nom, '_'),
        'parent_id' => $lieux[$parent]['id'] ?? null,
    ];
    $source->table('geo_divisions')->insert($lieux[$index]);
}

$noms = [
    'École des Pirogues', 'École des Pirogues',
    'Complexe scolaire et technique des Jardins du fleuve et des métiers de la construction',
    'École des Roseaux', 'Institut du Grand Marché', 'Collège de la Lagune',
];
$ecoles = $sites = [];
foreach ($noms as $i => $nom) {
    $ecoles[$i] = Source::etablissement($source, ['name' => $nom, 'kind' => $i === 1 ? 'publique' : 'privee']);
}
foreach ([
    458201 => [0, 4, 'Jardins', 'ecole-des-pirogues'],
    458202 => [0, 10, 'Rive', 'ecole-des-pirogues-rive'],
    458203 => [1, 8, 'Palmiers', 'ecole-des-pirogues'],
    458204 => [2, 8, 'Ateliers', 'jardins-du-fleuve'],
    458205 => [3, 10, 'Ancien site', 'ecole-des-roseaux'],
    458206 => [4, 4, 'Marché', 'grand-marche'],
    458207 => [5, 10, 'Lagune', 'college-lagune'],
] as $numero => [$i, $lieu, $nom, $slug]) {
    $source->table('campus_public_numbers')->insert(['number' => $numero]);
    $sites[$numero] = Source::site($source, $ecoles[$i], [
        'public_number' => $numero, 'slug' => $slug, 'label' => $nom, 'division_id' => $lieux[$lieu]['id'],
        'neighbourhood' => $lieux[$lieu]['name'], 'landmark' => 'Près du square témoin',
        'publication' => match ($numero) {
            458205 => 'retiree', 458207 => 'prete', default => 'publiee'
        },
        'retired_at' => $numero === 458205 ? '2026-03-10 14:25:00+00' : null,
        'origin' => $i === 1 ? 'field' : 'admin', 'position_source' => $i === 1 ? 'relais' : 'ecole',
        'position' => $lieu === 8 ? '(11.88944,-4.8812)' : '(15.2671,-4.2953)',
        'surveyed_at' => '2026-03-10 14:25:00+00', 'shifts' => $lieu === 4 ? '{matin,apres_midi}' : '{journee}',
    ]);
}
$source->table('campus_public_numbers')->insert(['number' => 458208]);
foreach ([
    ['congo/brazzaville/bacongo/pirogues', 458201],
    ['ancienne-ecole-458201', 458201],
    ['congo/pirogues', 458201],
    ['congo/pirogues', 458203],
] as [$chemin, $numero]) {
    $source->table('public_campus_address_resolutions')->insert([
        'address_path' => $chemin, 'kind' => str_contains($chemin, '/') ? 'geographique' : 'numerotee',
        'lookup_slug' => 'pirogues', 'target_slug' => 'ecole-des-pirogues', 'target_number' => $numero,
    ]);
}
$source->table('field_submissions')->insert([
    'id' => (string) Str::uuid(), 'relay_id' => $comptes['relais'], 'campus_id' => $sites[458203],
    'status' => 'accepte', 'sign_name' => 'Les Pirogues • enseigne observée', 'levels' => '{primaire}',
    'school_kind' => 'publique', 'position' => '(11.88941,-4.8811)', 'accuracy_m' => 8.5,
    'taken_at' => '2026-03-10 14:25:00+00', 'received_at' => '2026-03-10 15:10:00+00',
]);
Source::mandat($source, $comptes['alex'], $ecoles[2], $sites[458204], 'tient_la_page');
Source::mandat($source, $comptes['page'], $ecoles[0]);
Source::mandat($source, $comptes['depart'], $ecoles[0], $sites[458201], 'tient_la_page', 'retire');
Source::mandat($source, $comptes['depart'], $ecoles[2], $sites[458204], 'tient_la_page', 'suspendu');

$preuve = Source::instantane($source);
$action = app(ReprendreDepuisSupabase::class);
foreach (['blanc' => [false, false], 'reprise' => [true, false], 'rejeu' => [true, true]] as $etape => [$ecrire, $rejouer]) {
    $rapport = $action->handle($ecrire, $rejouer, false, fn () => null);
    if ($preuve !== Source::instantane($source) || ($etape === 'blanc' && DB::table('institutions')->exists())) {
        throw new LogicException('Impact inattendu de la reprise.');
    }
    echo $etape.' '.json_encode($rapport->bilan(), JSON_THROW_ON_ERROR).PHP_EOL;
}

DB::purge('source');
DB::statement('alter database ntanova_source_test allow_connections false');
try {
    DB::connection('source')->select('select 1');
    throw new LogicException('La source reste accessible.');
} catch (QueryException $erreur) {
    if (! str_contains($erreur->getMessage(), 'not currently accepting connections')) {
        throw $erreur;
    }
}
echo "Source coupée et refus vérifié.\n";
