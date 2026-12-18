<?php

declare(strict_types=1);

use App\Infrastructure\Supabase\DataApi;
use App\Infrastructure\Supabase\ErreurDeLaBase;
use App\Metier\Acces\JetonDAcces;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * Le client de la Data API, sans base : ce qu'il envoie, ce qu'il refuse et comment il rend les refus de la base.
 * Les mêmes règles contre la vraie base : EcrituresParLaBaseTest (pile éphémère locale).
 */

const URL_LOCALE = 'http://127.0.0.1:56421';

beforeEach(function () {
    config(['ntanova.donnees.url' => URL_LOCALE, 'ntanova.donnees.cle_publique' => 'cle-publique-fictive']);
});

it('transmet le jeton de la personne, la clé publique et le seul schéma public', function () {
    Http::fake([URL_LOCALE.'/rest/v1/rpc/*' => Http::response([['membership_id' => 'm1']])]);

    $lignes = app(DataApi::class)->appeler('my_school_memberships', [], new JetonDAcces('jeton.de.rose'));

    expect($lignes)->toBe([['membership_id' => 'm1']]);
    Http::assertSent(fn (Request $r) => $r->url() === URL_LOCALE.'/rest/v1/rpc/my_school_memberships'
        && $r->method() === 'POST'
        && $r->hasHeader('Authorization', 'Bearer jeton.de.rose')
        && $r->hasHeader('apikey', 'cle-publique-fictive')
        && $r->hasHeader('Content-Profile', 'public')
        && $r->hasHeader('Accept-Profile', 'public')
        && $r->body() === '{}');
});

it('appelle comme un visiteur quand personne n’est connecté', function () {
    Http::fake([URL_LOCALE.'/*' => Http::response(null, 204)]);

    expect(app(DataApi::class)->appeler('withdraw_page_proposal', ['p_id' => 'x', 'p_row_version' => 2]))->toBeNull();
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer cle-publique-fictive')
        && $r->body() === '{"p_id":"x","p_row_version":2}');
});

it('rend le refus de la base avec son code, sans jamais le jeton', function (int $statut, string $code, string $nature) {
    Http::fake([URL_LOCALE.'/*' => Http::response(['code' => $code, 'message' => 'Message de la base.'], $statut)]);

    try {
        app(DataApi::class)->appeler('submit_page_proposal', ['p_campus' => 'c'], new JetonDAcces('jeton.secret.de.rose'));
        $this->fail('La base a refusé : une erreur était attendue.');
    } catch (ErreurDeLaBase $e) {
        expect($e->getMessage())->toBe('submit_page_proposal : Message de la base.')
            ->not->toContain('jeton.secret')
            ->and($e->statutHttp)->toBe($statut)
            ->and($e->codeSql)->toBe($code)
            ->and([
                'refus' => $e->estUnRefus(),
                'conflit' => $e->estUnConflit(),
                'introuvable' => $e->estIntrouvable(),
                'invalide' => $e->estInvalide(),
            ])->toBe(array_merge(
                ['refus' => false, 'conflit' => false, 'introuvable' => false, 'invalide' => false],
                [$nature => true],
            ));
    }
})->with([
    'hors mandat' => [403, '42501', 'refus'],
    'jeton expiré' => [401, 'PGRST303', 'refus'],
    'doublon actif' => [409, '23505', 'conflit'],
    'version périmée' => [409, 'PT409', 'conflit'],
    'fonction absente du schéma public' => [404, 'PGRST202', 'introuvable'],
    'entrée refusée' => [400, '22023', 'invalide'],
]);

it('dit que la base ne répond pas, sans autre détail', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 7'));

    expect(fn () => app(DataApi::class)->appeler('my_school_memberships'))
        ->toThrow(fn (ErreurDeLaBase $e) => expect($e->estIndisponible())->toBeTrue()
            ->and($e->getMessage())->toBe('my_school_memberships : la base ne répond pas'));
});

it('n’appelle qu’une fonction nommée simplement', function (string $nom) {
    Http::fake();

    expect(fn () => app(DataApi::class)->appeler($nom))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with(['prive.aal2_exige', '../auth/v1/admin/users', 'Fonction', '', 'my_page?select=*']);

it('refuse toute Data API qui n’est pas sur cette machine', function (string $url) {
    config(['ntanova.donnees.url' => $url]);

    expect(fn () => app(DataApi::class))->toThrow(RuntimeException::class, 'pile locale');
})->with(['https://abcd.supabase.co', 'http://10.0.0.5:54321', 'https://127.0.0.1:56421', 'http://127.0.0.1.example.com']);

it('refuse de démarrer sans clé publique', function () {
    config(['ntanova.donnees.cle_publique' => '']);

    expect(fn () => app(DataApi::class))->toThrow(InvalidArgumentException::class, 'NTANOVA_DONNEES_CLE_PUBLIQUE');
});

it('masque le jeton au débogage et refuse de le sérialiser', function () {
    $jeton = new JetonDAcces('jeton.secret.de.rose');

    ob_start();
    var_dump($jeton);
    $vidage = (string) ob_get_clean();

    expect(print_r($jeton, true))->not->toContain('jeton.secret')
        ->and($vidage)->not->toContain('jeton.secret')
        ->and(fn () => serialize($jeton))->toThrow(LogicException::class)
        ->and(fn () => new JetonDAcces(' '))->toThrow(InvalidArgumentException::class);
});
