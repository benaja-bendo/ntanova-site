<?php

declare(strict_types=1);

use App\Http\Auth\PersonneConnectee;
use App\Metier\Acces\Identite;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as RequeteHttp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\FauxServiceDIdentite as Faux;

/*
 * Lot 10 bis : Supabase Auth branché sur l'authentification native de Laravel (garde `web`, pilote `ntanova`).
 * Auth::check(), Auth::user(), $request->user(), Gate, @auth, @guest et @can voient la même personne, confirmée une
 * seule fois par requête. Contre un faux service d'identité qui compte les appels ; contre la vraie pile :
 * ConnexionParSupabaseTest et SessionsSurServeurTest.
 */

/** Les appels au service d'identité et à la Data API, dans l'ordre : méthode et chemin. @return list<string> */
function appelsFaits(): array
{
    return Http::recorded()
        ->map(fn (array $paire) => $paire[0]->method().' '.parse_url($paire[0]->url(), PHP_URL_PATH))
        ->values()
        ->all();
}

beforeEach(function () {
    config(['ntanova.donnees.url' => Faux::AUTH, 'ntanova.donnees.cle_publique' => 'cle-publique-fictive']);

    // Une règle d'essai, pas une règle du produit : les Policies et Gates de NTanova viennent au lot 11.
    Gate::define('essai-rose', fn (PersonneConnectee $personne) => $personne->identite->compte === Faux::ROSE);

    // Une page avec session, ouverte aux visiteurs : ce que Blade voit.
    Route::middleware('web')->get('/essai-blade', fn () => Blade::render(<<<'BLADE'
        @auth <p>connecté : {{ auth()->user()->identite->nom }}</p> @endauth
        @auth <p>toujours : {{ Auth::id() }}</p> @endauth
        @guest <p>visiteur</p> @endguest
        @can('essai-rose') <p>permis</p> @endcan
        @cannot('essai-rose') <p>refusé</p> @endcannot
        BLADE));

    // Une page privée : ce que le contrôleur, la requête et les Gates voient.
    Route::middleware(['web', 'auth'])->get('/essai-autorise', function (Request $request) {
        Gate::authorize('essai-rose');
        $personne = $request->user();

        return implode('|', [
            Auth::check() ? 'connecté' : 'visiteur',
            Auth::id(),
            $personne instanceof PersonneConnectee ? $personne->getAuthIdentifier() : '',
            Gate::allows('essai-rose') ? 'permis' : 'refusé',
            $personne?->can('essai-rose') ? 'peut' : 'ne peut pas',
            app(Identite::class)->nom,
        ]);
    });
});

it('donne la même personne à Auth, à la requête, aux Gates et au conteneur, en deux appels', function () {
    Faux::installer();

    $this->withSession(Faux::sessionOuverte())->get('/essai-autorise')
        ->assertOk()
        ->assertSeeText('connecté|'.Faux::ROSE.'|'.Faux::ROSE.'|permis|peut|Rose [Exemple]');

    expect(appelsFaits())->toBe(['GET /auth/v1/user', 'GET /rest/v1/profiles']);
});

it('donne la personne à @auth, @guest et @can, toujours en deux appels', function () {
    Faux::installer();

    $this->withSession(Faux::sessionOuverte())->get('/essai-blade')
        ->assertOk()
        ->assertSeeText('connecté : Rose [Exemple]')
        ->assertSeeText('toujours : '.Faux::ROSE)
        ->assertSeeText('permis')
        ->assertDontSeeText('visiteur')
        ->assertDontSeeText('refusé');

    Http::assertSentCount(2);
});

it('laisse un visiteur en visiteur, sans aucun appel', function () {
    Http::fake();

    $this->get('/essai-blade')->assertOk()->assertSeeText('visiteur')->assertSeeText('refusé')->assertDontSeeText('connecté');
    $this->get('/essai-autorise')->assertRedirectToRoute('connexion');
    $this->get('/compte')->assertRedirectToRoute('connexion');

    Http::assertNothingSent();
});

it('refuse par Gate::authorize une personne que la règle ne couvre pas', function () {
    Faux::installer();

    $this->withSession(Faux::sessionOuverte(compte: Faux::PAUL))->get('/essai-autorise')->assertForbidden();
    $this->get('/essai-blade')->assertSeeText('connecté : Paul [Exemple]')->assertSeeText('refusé')->assertDontSeeText('permis');
});

it('ne fait passer aucune identité d’une requête à l’autre', function () {
    Faux::installer();

    $this->withSession(Faux::sessionOuverte())->get('/essai-blade')->assertSeeText('connecté : Rose [Exemple]');

    // Un autre navigateur, sans cookie, dans le même processus : visiteur, même pour le conteneur.
    $this->flushSession();
    $this->get('/essai-blade')->assertSeeText('visiteur')->assertDontSeeText('Rose');
    $this->get('/essai-autorise')->assertRedirectToRoute('connexion');

    // Une troisième personne : la sienne, pas celle d'avant.
    $this->withSession(Faux::sessionOuverte(compte: Faux::PAUL))->get('/essai-blade')
        ->assertSeeText('connecté : Paul [Exemple]')
        ->assertDontSeeText('Rose');

    expect(appelsFaits())->toHaveCount(4);
});

it('mesure les appels des pages privées', function (Closure $preparer, string $page, array $attendus) {
    Faux::installer(plus: [
        Faux::AUTH.'/rest/v1/rpc/mon_acces_admin' => Http::response(['administrateur' => false, 'acces' => false, 'aal2_exige' => true]),
        Faux::AUTH.'/rest/v1/rpc/est_relais_actif' => Http::response('false', 200, ['Content-Type' => 'application/json']),
        Faux::AUTH.'/rest/v1/rpc/my_school_memberships' => Http::response([
            ['institution_name' => '[Exemple] Lycée les Manguiers', 'campus_name' => null, 'role' => 'responsable', 'status' => 'actif'],
        ]),
    ]);
    $preparer($this);

    $this->get($page)->assertOk();

    expect(appelsFaits())->toBe($attendus);
})->with([
    'mon compte' => [fn ($t) => $t->withSession(Faux::sessionOuverte()), '/compte', ['GET /auth/v1/user', 'GET /rest/v1/profiles']],
    'mon compte, jeton à renouveler' => [
        fn ($t) => $t->withSession(Faux::sessionOuverte(dans: 30)),
        '/compte',
        ['POST /auth/v1/token', 'GET /auth/v1/user', 'GET /rest/v1/profiles'],
    ],
    'mes accès' => [
        fn ($t) => $t->withSession(Faux::sessionOuverte(compte: Faux::PAUL)),
        '/compte/acces',
        ['GET /auth/v1/user', 'GET /rest/v1/profiles', 'POST /rest/v1/rpc/mon_acces_admin', 'POST /rest/v1/rpc/est_relais_actif', 'POST /rest/v1/rpc/my_school_memberships'],
    ],
    'la connexion, sans session' => [fn ($t) => $t, '/connexion', []],
]);

it('montre sur « Mes accès » ce que la base dit, sans rien décider', function () {
    Faux::installer(plus: [
        Faux::AUTH.'/rest/v1/rpc/mon_acces_admin' => Http::response(['administrateur' => false, 'acces' => false, 'aal2_exige' => true]),
        Faux::AUTH.'/rest/v1/rpc/est_relais_actif' => Http::response('false', 200, ['Content-Type' => 'application/json']),
        Faux::AUTH.'/rest/v1/rpc/my_school_memberships' => Http::response([
            ['institution_name' => '[Exemple] Lycée les Manguiers', 'campus_name' => null, 'role' => 'responsable', 'status' => 'actif'],
        ]),
    ]);

    $this->withSession(Faux::sessionOuverte(compte: Faux::PAUL))->get('/compte/acces')
        ->assertOk()
        ->assertSeeText('[Exemple] Lycée les Manguiers · tout l’établissement : Responsable')
        ->assertSeeText('Pas relais actif');
});

it('vérifie le code en deux appels de plus, sans redemander le compte', function () {
    Faux::installer(facteurs: [['id' => 'facteur-1', 'factor_type' => 'totp', 'status' => 'verified']]);

    $this->withSession(Faux::sessionOuverte())->post('/connexion/code', ['code' => '123456'])->assertRedirectToRoute('compte');

    expect(appelsFaits())->toBe([
        'GET /auth/v1/user', 'GET /rest/v1/profiles',
        'POST /auth/v1/factors/facteur-1/challenge', 'POST /auth/v1/factors/facteur-1/verify',
    ]);
});

it('laisse choisir l’appareil quand le compte en a deux, et refuse un appareil qui n’est pas le sien', function () {
    // Auth rend les facteurs dans un ordre qui varie : la page les range par nom, et le code va à celui qu'on choisit.
    Faux::installer(
        facteurs: [
            ['id' => 'facteur-2', 'friendly_name' => 'secours', 'factor_type' => 'totp', 'status' => 'verified'],
            ['id' => 'facteur-1', 'friendly_name' => 'quotidien', 'factor_type' => 'totp', 'status' => 'verified'],
        ],
        plus: [
            Faux::AUTH.'/auth/v1/factors/facteur-2/challenge' => Http::response(['id' => 'defi-2']),
            Faux::AUTH.'/auth/v1/factors/facteur-2/verify' => fn (RequeteHttp $r) => $r['code'] === '654321'
                ? Http::response(Faux::reponseDeSession('aal2', 'd'))
                : Http::response(['error_code' => 'mfa_verification_failed'], 422),
        ],
    );

    $page = $this->withSession(Faux::sessionOuverte())->get('/connexion/code')->assertOk()->assertSeeText('Avec quel appareil ?');
    expect(strpos((string) $page->getContent(), 'quotidien'))->toBeLessThan(strpos((string) $page->getContent(), 'secours'))
        ->and((string) $page->getContent())->toMatch('/value="facteur-1"\s+checked/');

    $this->post('/connexion/code', ['facteur' => 'facteur-9', 'code' => '654321'])
        ->assertSessionHasErrors(['code' => 'Cet appareil n’est pas l’un des vôtres.']);
    expect(collect(appelsFaits())->filter(fn ($a) => str_contains($a, '/factors/')))->toBeEmpty();

    $this->post('/connexion/code', ['facteur' => 'facteur-2', 'code' => '654321'])
        ->assertRedirectToRoute('compte')
        ->assertSessionHas('personne.acces', Faux::jeton('aal2', 'd'));
});

it('déconnecte en un seul appel, et sans appel quand il n’y a plus de session', function () {
    Faux::installer();

    $this->withSession(Faux::sessionOuverte())->post('/deconnexion')->assertRedirectToRoute('connexion');
    expect(appelsFaits())->toBe(['POST /auth/v1/logout']);

    $this->post('/deconnexion')->assertRedirectToRoute('connexion');
    expect(appelsFaits())->toHaveCount(1);
});

it('mène au compte depuis la connexion si la session vit', function () {
    Faux::installer();

    $this->withSession(Faux::sessionOuverte())->get('/connexion')->assertRedirectToRoute('compte');
});

it('ferme dès la page de connexion une session que le service d’identité refuse', function () {
    Faux::installer(statutUtilisateur: 403);

    $this->withSession(Faux::sessionOuverte())->get('/connexion')
        ->assertOk()
        ->assertSeeText('La session est fermée')
        ->assertSessionMissing('personne');
});

it('garde la session pendant une panne du service d’identité : page 503, puis reprise', function () {
    $panne = true;
    Faux::installer(plus: [
        Faux::AUTH.'/auth/v1/user' => function () use (&$panne) {
            if ($panne) {
                throw new ConnectionException('coupure du réseau');
            }

            return Http::response(['id' => Faux::ROSE, 'email' => 'rose@recette.invalid', 'factors' => []]);
        },
    ]);
    $session = Faux::sessionOuverte();

    $reponse = $this->withSession($session)->get('/compte')
        ->assertStatus(503)
        ->assertHeader('Retry-After', '30')
        ->assertSeeText('Votre session n’est pas fermée')
        ->assertSessionHas('personne.acces', $session['personne']['acces']);
    expect($reponse->getContent())->not->toContain($session['personne']['acces']);

    $panne = false;
    $this->get('/compte')->assertOk()->assertSeeText('Rose [Exemple]');
});

it('garde aussi la session quand Auth répond par une erreur du serveur ou que le renouvellement échoue', function () {
    Faux::installer(plus: [
        Faux::AUTH.'/auth/v1/user' => Http::response(['message' => 'erreur interne'], 500),
        Faux::AUTH.'/auth/v1/token?grant_type=refresh_token' => fn () => throw new ConnectionException('coupure'),
    ]);

    $this->withSession(Faux::sessionOuverte())->get('/compte')->assertStatus(503)->assertSessionHas('personne');
    $this->withSession(Faux::sessionOuverte(dans: 10))->get('/compte')->assertStatus(503)
        ->assertSessionHas('personne.renouvellement', 'renouvellement-a');
});

it('rend bloquantes toutes les routes à session : un renouvellement à la fois par session', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => in_array('web', $r->gatherMiddleware(), true) && ! str_starts_with($r->uri(), 'essai-'));

    expect($routes->map(fn ($r) => $r->getName())->sort()->values()->all())
        ->toBe(['appareils', 'appareils.create', 'appareils.destroy', 'appareils.store', 'compte', 'compte.acces', 'connexion', 'connexion.code', 'connexion.code.store', 'connexion.store', 'deconnexion', 'google', 'google.retour', 'horaires', 'horaires.repondre', 'horaires.retirer', 'horaires.retrait', 'horaires.site', 'horaires.store', 'invitations', 'invitations.store', 'recuperation', 'recuperation.edit', 'recuperation.store', 'recuperation.update']);
    foreach ($routes as $route) {
        expect($route->locksFor())->toBe(10, "{$route->uri()} n’est pas bloquante");
    }
});

it('protège le cookie de session : chiffré, HttpOnly, SameSite=Lax, HTTPS seul en production', function () {
    $cookie = $this->get('/connexion')->getCookie(config()->string('session.cookie'), false);

    expect($cookie?->isHttpOnly())->toBeTrue()
        ->and($cookie?->getSameSite())->toBe('lax')
        ->and(strlen((string) $cookie?->getValue()))->toBeGreaterThan(40)
        ->and(config('session.encrypt'))->toBeTrue()
        ->and(app('router')->getMiddlewareGroups()['web'])->toContain(PreventRequestForgery::class);

    $avant = [$_SERVER['APP_ENV'] ?? null, $_ENV['APP_ENV'] ?? null];
    try {
        $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'production';
        $production = require config_path('session.php');
    } finally {
        [$_SERVER['APP_ENV'], $_ENV['APP_ENV']] = $avant;
    }
    expect($production['secure'])->toBeTrue()->and($production['http_only'])->toBeTrue()->and($production['encrypt'])->toBeTrue();
});

it('ne connaît que PersonneConnectee : ni mot de passe, ni « se souvenir de moi »', function () {
    Faux::installer();
    $this->withSession(Faux::sessionOuverte())->get('/essai-blade');

    $personne = Auth::user();
    expect($personne)->toBeInstanceOf(PersonneConnectee::class)
        ->and($personne?->getAuthPassword())->toBe('')
        ->and($personne?->getRememberToken())->toBeNull()
        ->and(Auth::guard()->validate(['courriel' => 'rose@recette.invalid', 'mot_de_passe' => 'x']))->toBeFalse();
    Http::assertNotSent(fn (RequeteHttp $r) => str_contains($r->url(), 'grant_type=password'));
});

it('ne transmet jamais au pilote historique le jeton de la copie', function () {
    $this->withSession(['personne' => ['pilote' => 'laravel', 'acces' => 'opaque', 'renouvellement' => '', 'expire_a' => time() + 7200]])->get('/compte')->assertRedirectToRoute('connexion');
    Http::assertNothingSent();
});

it('refuse un retour Google sans état correspondant avant tout échange réseau', function () {
    config(['ntanova.comptes.pilote' => 'laravel', 'services.google.client_id' => 'recette', 'services.google.client_secret' => 'recette']);
    $this->get('/connexion/google')->assertRedirect();
    $this->get('/connexion/google/retour?code=faux&state=inconnu')->assertRedirectToRoute('connexion')->assertSessionHasErrors('courriel');
    $this->assertGuest();
});

it('affiche la connexion sans copie locale et ne bascule jamais sur le fournisseur historique', function () {
    config(['ntanova.comptes.pilote' => 'laravel', 'ntanova.comptes.mdp' => '', 'ntanova.comptes.cle' => '']);
    $this->get('/connexion')->assertOk();
    $this->post('/connexion', ['courriel' => 'ada@recette.invalid', 'mot_de_passe' => 'faux'])->assertSessionHasErrors('courriel');
    Http::assertNothingSent();
});
