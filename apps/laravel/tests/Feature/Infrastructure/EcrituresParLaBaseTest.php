<?php

declare(strict_types=1);

use App\Infrastructure\Supabase\DataApi;
use App\Infrastructure\Supabase\ErreurDeLaBase;
use App\Metier\Acces\JetonDAcces;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Str;
use Tests\Support\PileJetable;

/*
 * Lot 09 : les écritures passent par les fonctions existantes de la base, appelées au nom de la personne par la Data
 * API. Aucune migration : le schéma suffit (règles des mandats, doublon actif interdit par l'index unique
 * `page_proposals_une_ouverte`, journal dans la même transaction, schéma `prive` fermé).
 *
 * À la racine : `node outils/recette/donnees-laravel.mjs --garder`, puis dans apps/laravel :
 * `NTANOVA_RECETTE_JETON=<jeton affiché> php artisan test --filter=EcrituresParLaBase`. Sans ce jeton, sautés.
 * Données fictives : Rose est responsable du site des Palmiers (école A) et tient la page de Mpita (école B) ; Rémi est
 * relais ; Ada administre. L'école « Exemple » (C) ne leur doit rien.
 */

beforeEach(function () {
    if (! PileJetable::disponible()) {
        $this->markTestSkipped('Pile éphémère absente : node outils/recette/donnees-laravel.mjs --garder');
    }
    PileJetable::brancher();
});

afterEach(function () {
    if (! PileJetable::disponible()) {
        return;
    }
    // Chaque essai repart sans proposition ouverte de Rose : la pile reste celle des données fictives.
    $api = app(DataApi::class);
    foreach ([PileJetable::SITES['palmiers'], PileJetable::SITES['mpita']] as $site) {
        foreach ((array) $api->appeler('my_page_proposals', ['p_campus' => $site], PileJetable::jetonDe('rose')) as $p) {
            if (is_array($p) && in_array($p['status'], ['envoyee', 'precision_demandee'], true)) {
                $api->appeler('withdraw_page_proposal', ['p_id' => $p['proposal_id'], 'p_row_version' => $p['row_version']], PileJetable::jetonDe('rose'));
            }
        }
    }
});

/** La page d'un site telle que la personne la lit, base de sa proposition. */
function baseDesHoraires(string $site, JetonDAcces $jeton): mixed
{
    $lignes = (array) app(DataApi::class)->appeler('my_campus_page', ['p_campus' => $site, 'p_rubric' => 'horaires'], $jeton);

    return is_array($lignes[0] ?? null) ? $lignes[0]['base'] : null;
}

/** @param  list<string>  $rythmes */
function proposerHoraires(string $site, array $rythmes, JetonDAcces $jeton, ?string $id = null): mixed
{
    return app(DataApi::class)->appeler('submit_page_proposal', [
        'p_id' => $id ?? Str::uuid()->toString(),
        'p_campus' => $site,
        'p_rubric' => 'horaires',
        'p_base' => baseDesHoraires($site, $jeton),
        'p_proposed' => ['shifts' => $rythmes],
    ], $jeton);
}

function erreurDe(Closure $appel): ErreurDeLaBase
{
    try {
        $appel();
    } catch (ErreurDeLaBase $e) {
        return $e;
    }
    throw new RuntimeException('La base a accepté un appel qu’elle devait refuser.');
}

it('fait reconnaître la personne par la base, et personne sans jeton', function () {
    $api = app(DataApi::class);
    $mandats = collect((array) $api->appeler('my_school_memberships', [], PileJetable::jetonDe('rose')));

    expect($mandats)->toHaveCount(2)
        ->and($mandats->pluck('role', 'institution_id')->all())->toEqual([
            PileJetable::ECOLES['palmiers'] => 'responsable',
            PileJetable::ECOLES['manguiers'] => 'tient_la_page',
        ])
        ->and($api->appeler('my_school_memberships', [], PileJetable::jetonDe('remi')))->toBe([])
        ->and(erreurDe(fn () => $api->appeler('my_school_memberships'))->estUnRefus())->toBeTrue();
});

it('écrit dans le mandat de la personne et refuse hors de son école ou de son site', function () {
    $rose = PileJetable::jetonDe('rose');

    $envoi = (array) proposerHoraires(PileJetable::SITES['palmiers'], ['matin'], $rose);
    expect($envoi[0] ?? null)->toMatchArray(['status' => 'envoyee', 'replayed' => false]);

    $autreEcole = erreurDe(fn () => app(DataApi::class)->appeler('submit_page_proposal', [
        'p_id' => Str::uuid()->toString(), 'p_campus' => PileJetable::SITES['quartier'], 'p_rubric' => 'horaires',
        'p_base' => [], 'p_proposed' => ['shifts' => ['matin']],
    ], $rose));
    $autreSite = erreurDe(fn () => app(DataApi::class)->appeler('submit_page_proposal', [
        'p_id' => Str::uuid()->toString(), 'p_campus' => PileJetable::SITES['centre'], 'p_rubric' => 'horaires',
        'p_base' => [], 'p_proposed' => ['shifts' => ['matin']],
    ], $rose));

    expect($autreEcole->estUnRefus())->toBeTrue()
        ->and($autreSite->estUnRefus())->toBeTrue()
        ->and($autreEcole->getMessage())->not->toContain($rose->valeur());
});

it('n’ouvre qu’une proposition par site et par rubrique, et rejoue le même envoi sans doublon', function () {
    $rose = PileJetable::jetonDe('rose');
    $id = Str::uuid()->toString();

    proposerHoraires(PileJetable::SITES['palmiers'], ['matin'], $rose, $id);
    $rejoue = (array) proposerHoraires(PileJetable::SITES['palmiers'], ['matin'], $rose, $id);
    $seconde = erreurDe(fn () => proposerHoraires(PileJetable::SITES['palmiers'], ['soir'], $rose));

    expect($rejoue[0] ?? null)->toMatchArray(['proposal_id' => $id, 'replayed' => true])
        ->and($seconde->estUnConflit())->toBeTrue()
        ->and($seconde->codeSql)->toBe('23505');
});

it('départage deux envois simultanés : un seul est écrit', function () {
    $etat = PileJetable::etat();
    $jeton = PileJetable::jetonDe('rose')->valeur();
    $site = PileJetable::SITES['mpita'];
    $base = baseDesHoraires($site, PileJetable::jetonDe('rose'));

    $envoi = fn (string $rythme) => PileJetable::envoiDansUnAutreProcessus($etat, $jeton, [
        'p_id' => Str::uuid()->toString(), 'p_campus' => $site, 'p_rubric' => 'horaires',
        'p_base' => $base, 'p_proposed' => ['shifts' => [$rythme]],
    ]);

    $resultats = Concurrency::driver('process')->run([$envoi('matin'), $envoi('apres_midi')]);
    sort($resultats);

    expect($resultats)->toBe(['23505', 'écrit']);
});

it('ne laisse rien quand la base refuse : aucune proposition à moitié écrite', function () {
    $rose = PileJetable::jetonDe('rose');
    $avant = count((array) app(DataApi::class)->appeler('my_page_proposals', ['p_campus' => PileJetable::SITES['mpita']], $rose));

    $perimee = erreurDe(fn () => app(DataApi::class)->appeler('submit_page_proposal', [
        'p_id' => Str::uuid()->toString(), 'p_campus' => PileJetable::SITES['mpita'], 'p_rubric' => 'horaires',
        'p_base' => ['shifts' => ['nuit_inventee'], 'languages' => []], 'p_proposed' => ['shifts' => ['matin']],
    ], $rose));

    expect($perimee->estUnConflit() || $perimee->estInvalide())->toBeTrue()
        ->and(count((array) app(DataApi::class)->appeler('my_page_proposals', ['p_campus' => PileJetable::SITES['mpita']], $rose)))->toBe($avant);
});

it('ne laisse publier ni un relais ni une école : l’administration seule', function () {
    $api = app(DataApi::class);
    $publier = fn (string $qui) => erreurDe(fn () => $api->appeler('publish_campus', ['p_campus' => PileJetable::SITES['brouillon']], PileJetable::jetonDe($qui)));

    expect($publier('remi')->estUnRefus())->toBeTrue()
        ->and($publier('rose')->estUnRefus())->toBeTrue()
        ->and(erreurDe(fn () => $api->appeler('publish_campus', ['p_campus' => PileJetable::SITES['brouillon']]))->estUnRefus())->toBeTrue();
});

it('garde fermé le schéma privé : ses fonctions sont introuvables par la Data API', function () {
    $erreur = erreurDe(fn () => app(DataApi::class)->appeler('aal2_exige', [], PileJetable::jetonDe('ada')));

    expect($erreur->estIntrouvable())->toBeTrue();
});
