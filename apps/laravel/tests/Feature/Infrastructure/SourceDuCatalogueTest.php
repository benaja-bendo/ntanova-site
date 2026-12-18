<?php

declare(strict_types=1);

use App\Infrastructure\Fictif\CatalogueFictif;
use App\Infrastructure\Postgres\CataloguePostgres;
use App\Metier\Annuaire\CataloguePublic;

// Le choix de la source est explicite et ne tombe jamais sur une base distante. Aucun de ces essais ne lit de base réelle.

it('lit le catalogue fictif par défaut', function () {
    expect(app(CataloguePublic::class))->toBeInstanceOf(CatalogueFictif::class);
});

it('lit PostgreSQL seulement quand on le demande', function () {
    config(['ntanova.catalogue' => 'postgres']);

    expect(app(CataloguePublic::class))->toBeInstanceOf(CataloguePostgres::class);
});

it('refuse une source inconnue plutôt que de choisir à sa place', function () {
    config(['ntanova.catalogue' => 'supabase']);

    app(CataloguePublic::class);
})->throws(InvalidArgumentException::class, 'NTANOVA_CATALOGUE vaut fictif ou postgres.');

it('refuse une base qui n’est pas sur cette machine', function (string $hote) {
    config(['ntanova.catalogue' => 'postgres', 'database.connections.annuaire.host' => $hote]);

    app(CataloguePublic::class);
})->with(['db.exemple.invalid', '10.0.0.5', 'aws-0-eu-west-3.pooler.supabase.com'])
    ->throws(RuntimeException::class, 'ne lit qu’une base locale');

it('ne fait pas passer une base injoignable pour une fiche absente', function () {
    // Un port local où rien n'écoute : la connexion échoue tout de suite, sans quitter la machine.
    config(['ntanova.catalogue' => 'postgres', 'database.connections.annuaire.port' => '1']);

    $this->get('/api/v1/ecoles/158427')->assertServerError()->assertExactJson(['erreur' => 'indisponible']);
});

it('n’interroge pas la base pour un numéro qui ne peut pas exister', function () {
    config(['ntanova.catalogue' => 'postgres', 'database.connections.annuaire.port' => '1']);

    foreach (['000000', '1584277', '15842', 'essai-inconnu', '158427 or 1=1'] as $numero) {
        expect(app(CataloguePublic::class)->parNumero($numero))->toBeNull();
    }
});
