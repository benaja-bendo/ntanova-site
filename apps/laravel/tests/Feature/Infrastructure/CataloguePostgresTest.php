<?php

declare(strict_types=1);

use App\Infrastructure\Fictif\CatalogueFictif;
use App\Infrastructure\Postgres\Campus;
use App\Infrastructure\Postgres\CataloguePostgres;
use App\Infrastructure\Postgres\Etablissement;
use App\Metier\Annuaire\CataloguePublic;
use App\Metier\Annuaire\FichePublique;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Le catalogue PostgreSQL contre la pile éphémère locale et ses données fictives, avec le rôle de lecture de Laravel.
 * À la racine du dépôt : `node outils/recette/donnees-laravel.mjs --garder`, puis, dans apps/laravel,
 * `NTANOVA_ANNUAIRE_MOT_DE_PASSE=<mot de passe affiché> php artisan test --filter=CataloguePostgres`.
 * Sans ce mot de passe, ces essais sont sautés : `composer test` ne demande aucune base.
 */

beforeEach(function () {
    if ((string) env('NTANOVA_ANNUAIRE_MOT_DE_PASSE', '') === '') {
        $this->markTestSkipped('Pile éphémère absente : node outils/recette/donnees-laravel.mjs --garder');
    }
    config(['ntanova.catalogue' => 'postgres']);
});

/** Une fiche sans son numéro, que la base tire elle-même : le reste doit être identique d'une source à l'autre. */
function sansNumero(FichePublique $fiche): array
{
    $champs = get_object_vars($fiche);
    unset($champs['numero']);

    return $champs;
}

it('lit le catalogue par le rôle de lecture, en lecture seule', function () {
    $base = DB::connection('annuaire');

    expect($base->scalar('select current_user'))->toBe('ntanova_laravel_lecture')
        ->and($base->scalar("select current_setting('transaction_read_only')"))->toBe('on')
        ->and(app(CataloguePublic::class))->toBeInstanceOf(CataloguePostgres::class);
});

it('rend les mêmes fiches que le catalogue fictif, numéros mis à part', function () {
    $postgres = array_values(array_filter(
        app(CataloguePublic::class)->fiches(),
        fn (FichePublique $f) => $f->nom === '[Groupe scolaire Exemple]',
    ));
    $fictif = (new CatalogueFictif)->fiches();

    expect(array_map(sansNumero(...), $postgres))->toEqual(array_map(sansNumero(...), $fictif));
});

it('retrouve chaque fiche par son numéro, et rien pour un numéro inconnu', function () {
    $catalogue = app(CataloguePublic::class);
    $fiches = $catalogue->fiches();
    $numeros = array_map(fn (FichePublique $f) => $f->numero, $fiches);

    foreach ($fiches as $fiche) {
        expect($catalogue->parNumero($fiche->numero))->toEqual($fiche);
    }
    $inconnu = (string) collect(range(100000, 100100))->first(fn (int $n) => ! in_array((string) $n, $numeros, true));
    expect($catalogue->parNumero($inconnu))->toBeNull();
});

it('sert la fiche et le contrat JSON depuis PostgreSQL', function () {
    $fiche = collect(app(CataloguePublic::class)->fiches())->firstWhere('etiquette', 'Campus du quartier');

    $this->get("/ecoles/groupe-scolaire-exemple-{$fiche->numero}/")->assertOk()->assertSee('Campus du quartier');

    $json = $this->get("/api/v1/ecoles/{$fiche->numero}")->assertOk()->json('data');
    config(['ntanova.catalogue' => 'fictif']);
    $reference = $this->get('/api/v1/ecoles/158427')->assertOk()->json('data');

    expect(array_keys($json))->toBe(array_keys($reference))
        ->and(array_diff_key($json, ['numero' => 1, 'chemin' => 1]))->toBe(array_diff_key($reference, ['numero' => 1, 'chemin' => 1]));
});

it('charge les relations sans une requête par fiche', function () {
    $base = DB::connection('annuaire');
    $base->enableQueryLog();

    $fiches = app(CataloguePublic::class)->fiches();

    // Les campus, leurs établissements, leurs niveaux, leurs rythmes : quatre requêtes pour toutes les fiches.
    expect($fiches)->toHaveCount(5)->and($base->getQueryLog())->toHaveCount(4);

    $base->flushQueryLog();
    $etablissements = Etablissement::with('campus')->get();
    expect($etablissements)->toHaveCount(3)
        ->and($etablissements->sum(fn (Etablissement $e) => $e->campus->count()))->toBe(5)
        ->and($base->getQueryLog())->toHaveCount(2);
});

it('refuse de lire une relation qui n’a pas été chargée', function () {
    Campus::query()->get()->first()?->etablissement;
})->throws(LazyLoadingViolationException::class);

it('ne montre ni campus en brouillon ni établissement sans campus publié', function () {
    $fiches = app(CataloguePublic::class)->fiches();

    expect(array_map(fn (FichePublique $f) => $f->etiquette, $fiches))->not->toContain('Campus en préparation')
        ->and(Campus::query()->where('label', 'Campus en préparation')->exists())->toBeFalse()
        ->and(Etablissement::query()->pluck('institution_name')->all())
        ->toEqualCanonicalizing(['[Exemple] École des Palmiers', '[Exemple] Lycée les Manguiers', '[Groupe scolaire Exemple]']);
});

/** Le refus de la base, avec son code : 42501 est un droit refusé, pas une faute de frappe dans la requête. */
function refusDeLaBase(string $requete): string
{
    try {
        DB::connection('annuaire')->unprepared("begin; set transaction read write; {$requete}; rollback;");
    } catch (QueryException $e) {
        DB::connection('annuaire')->unprepared('rollback');

        return (string) $e->getCode();
    }

    return 'accepté';
}

it('ne lit que les colonnes publiques choisies, et aucune table', function (string $requete) {
    if ($requete === 'select id from auth.users' && env('NTANOVA_RECETTE_AUTONOME') === 'oui') {
        expect(DB::connection('annuaire')->scalar("select to_regnamespace('auth')"))->toBeNull();
        $requete = 'select id from identite.comptes';
    }
    expect(refusDeLaBase($requete))->toBe('42501');
})->with([
    'toutes les colonnes de la projection' => 'select * from public_campuses',
    'le numéro de l’enseigne' => 'select signboard_phone from public_campuses',
    'le contact autorisé' => 'select public_phone from public_campuses',
    'la table des campus' => 'select id from campuses',
    'la table des établissements' => 'select id from institutions',
    'les mandats' => 'select id from school_memberships',
    'le schéma privé' => 'select id from prive.admins',
    'les comptes' => 'select id from auth.users',
]);

it('ne peut pas écrire dans une projection, qui n’est pas modifiable', function () {
    // PostgreSQL refuse d'abord la forme (vue avec jointures, 55000) ; le droit manque aussi (lecture de colonnes seule).
    expect(refusDeLaBase('insert into public_campuses (label) values (null)'))->toBe('55000')
        ->and(DB::connection('annuaire')->scalar("select has_table_privilege('public.public_campuses', 'INSERT, UPDATE, DELETE')"))->toBeFalse();
});

it('ne peut rien écrire, même en demandant une transaction en écriture', function (string $requete) {
    expect(refusDeLaBase($requete))->toBe('42501');
})->with([
    'une table' => "update campuses set label = 'x'",
    'une insertion' => "insert into institutions (name) values ('x')",
    'un effacement' => 'delete from campus_cycles',
    'une fonction de l’administration' => 'select publish_campus(gen_random_uuid())',
    'le tirage d’un numéro' => 'select draw_campus_public_number()',
    'un formulaire public' => "select send_public_request('{}'::json)",
    'une table à soi' => 'create table essai (id int)',
]);

it('n’exécute que les fonctions prévues, aucune qui écrive', function () {
    $fonctions = DB::connection('annuaire')->table('pg_catalog.pg_proc as p')
        ->join('pg_catalog.pg_namespace as n', 'n.oid', '=', 'p.pronamespace')
        ->whereIn('n.nspname', ['public', 'prive', 'supabase_layer', 'identite'])
        ->whereRaw("has_function_privilege(current_user, p.oid, 'EXECUTE')")
        ->orderBy('p.proname')
        ->pluck('p.proname')->all();

    // Un déclencheur (inutilisable seul) et deux calculs sans effet, ouverts à tous par PostgreSQL : rien de l'API.
    expect($fonctions)->toBe(env('NTANOVA_RECETTE_AUTONOME') === 'oui'
       ? ['photo_role_is_public', 'school_name_core']
       : ['campus_media_avant_ecriture', 'photo_role_is_public', 'school_name_core']);
});

it('refuse d’écrire un modèle avant même d’appeler la base', function () {
    $campus = Campus::query()->firstOrFail();
    $campus->setRawAttributes(['label' => 'Autre'] + $campus->getAttributes());
    $campus->save();
})->throws(LogicException::class, 'ne s’écrivent pas depuis Laravel');
