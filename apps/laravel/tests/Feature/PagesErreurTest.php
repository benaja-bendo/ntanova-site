<?php

use App\Actions\Pages\ChangerPublication;
use App\Actions\Pages\PublierBrouillon;
use App\Enums\Role;
use App\Http\Requests\VerifierAdresse;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\SchoolMembership;
use App\Models\User;
use Dom\HTMLDocument;
use Dom\HTMLElement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Une erreur garde le visage du site et propose une suite. Elle ne lit ni la session ni la base, qui peuvent être en panne. */
beforeEach(function () {
    $this->boutons = fn (TestResponse $page): array => collect(HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelectorAll('main a'))
        ->mapWithKeys(fn (HTMLElement $lien): array => [Str::squish($lien->textContent) => $lien->getAttribute('href')])->all();
});

it('dit en français, avec un retour vers les écoles, pourquoi une page ne s’ouvre pas', function (int $code, string $titre, string $suite) {
    Route::middleware('web')->get('/_essai-erreur', fn () => abort($code, 'SQLSTATE dossier privé'));

    $page = $this->get('/_essai-erreur?retour=1')->assertStatus($code)
        ->assertSee('<html lang="fr">', false)
        ->assertSeeText($titre)->assertSeeText($suite)
        ->assertSeeInOrder(['class="bandeau"', 'class="symbole"', 'Écoles et formations', 'S’orienter', 'Pour les écoles', 'class="menu"', 'class="pied-accueil"', 'Notre méthode', 'Confidentialité', 'Mentions et crédits'], false)
        ->assertSee('content="noindex"', false)->assertDontSee('rel="canonical"', false)->assertDontSee('SQLSTATE')->assertDontSee('dossier privé');
    expect(($this->boutons)($page))->toHaveKey('Voir les écoles', route('annuaire').'/');
})->with([
    [401, 'Connexion fermée', 'Se connecter'],
    [403, 'Accès refusé', 'Ouvrir Mon compte'],
    [404, 'Page introuvable', 'Chercher'],
    [409, 'La page a changé entre-temps', 'Rien n’a été enregistré.'],
    [413, 'Fichier trop lourd', 'choisissez un fichier plus léger'],
    [419, 'La page a expiré', 'Rien n’a été envoyé.'],
    [429, 'Trop de demandes', 'Patientez une minute'],
    [500, 'Un problème est survenu', 'Réessayer'],
    [503, 'Un problème est survenu', 'Réessayer'],
]);

it('propose de chercher une école quand l’adresse est fausse', function () {
    $page = $this->get('/ecoles/une-ecole-absente-999999/')->assertNotFound()->assertDontSeeText('votre compte');
    $formulaire = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelector('main form[role=search]');

    expect($formulaire->getAttribute('method'))->toBe('get')->and($formulaire->querySelector('input[name=q]'))->not->toBeNull();
    $this->get($formulaire->getAttribute('action').'?q=Palmiers')->assertOk();
});

it('tient debout quand la base ne répond plus', function () {
    config(['app.debug' => false, 'session.driver' => 'database', 'database.default' => 'coupee',
        'database.connections.coupee' => ['host' => '127.0.0.1', 'port' => 1] + config('database.connections.pgsql')]);
    try {
        // L’annuaire garde la recherche et répond 503, avec les mêmes mots.
        foreach (['/ecoles/' => 503, '/mon-compte' => 500, '/admin' => 500] as $adresse => $statut) {
            $page = $this->get($adresse)->assertStatus($statut)->assertSee('class="bandeau"', false)->assertSeeText('Un problème est survenu')->assertDontSee('SQLSTATE');
            expect(rtrim(($this->boutons)($page)['Réessayer'], '/'))->toBe(url($adresse));
        }
        $this->get('/une/adresse/fausse')->assertNotFound()->assertSee('class="bandeau"', false)->assertSee('name="q"', false);
    } finally {
        config(['database.default' => 'pgsql', 'session.driver' => 'array']);
        DB::purge('coupee');
    }
});

it('refuse l’administration à un compte de relais, avec un autre chemin', function () {
    Role::Relais->preparer();
    $relais = User::factory()->create()->assignRole(Role::Relais);

    $page = $this->actingAs($relais)->get(route('admin'))->assertForbidden()->assertSeeText('Accès refusé');
    expect(($this->boutons)($page))->toBe(['Ouvrir Mon compte' => route('mon-compte'), 'Voir les écoles' => route('annuaire').'/']);
});

it('ne propose jamais, sur un refus, un bouton qui mène à un autre refus', function (Closure $compte, string $adresse, array $attendus) {
    $personne = $compte();
    $this->actingAs($personne)->withSession(preuveDeSecondFacteur($personne));
    $boutons = ($this->boutons)($this->get($adresse)->assertForbidden()->assertSeeText('Accès refusé'));
    expect(array_keys($boutons))->toBe($attendus);
    foreach ($boutons as $bouton) {
        expect($this->get($bouton)->getStatusCode())->toBeLessThan(400);
    }
})->with([
    'une école dans l’administration' => [fn (): User => SchoolMembership::factory()->directeurDuSite(Campus::factory()->publiee()->create())->create()->user, '/admin/menu/publications', ['Ouvrir Mon compte', 'Voir les écoles']],
    'un relais dans l’administration' => [fn (): User => tap(User::factory()->create(), function (User $relais): void {
        Role::Relais->preparer();
        $relais->assignRole(Role::Relais);
    }), '/admin/fonctions', ['Ouvrir Mon compte', 'Voir les écoles']],
    // L'accueil de l'administration reste proposé à qui peut l'ouvrir.
    'un relecteur hors de ses droits' => [fn (): User => agentInterne('relecteur'), '/admin/fonctions', ['Ouvrir Mon compte', 'Retour à l’administration', 'Voir les écoles']],
]);

it('ne renvoie pas vers l’espace relais la personne qu’il refuse, mais garde le chemin de ses écoles', function (string $hote, array $attendus) {
    config(['app.url' => 'https://ntanova.test', 'espaces.hotes' => ['site' => 'ntanova.test', 'ecole' => 'ecole.ntanova.test', 'relais' => 'relais.ntanova.test']]);
    Route::domain('ecole.ntanova.test')->get('/', fn () => '')->name('ecole.entree');
    Route::domain('relais.ntanova.test')->get('/', fn () => abort(403))->name('relais');
    Route::domain($hote)->get('/_essai-refus', fn () => abort(403));
    Route::getRoutes()->refreshNameLookups();

    expect(array_keys(($this->boutons)($this->get('https://'.$hote.'/_essai-refus')->assertForbidden())))->toBe($attendus);
})->with([
    'relais' => ['relais.ntanova.test', ['Ouvrir Mon compte', 'Voir les écoles']],
    'écoles' => ['ecole.ntanova.test', ['Ouvrir Mon compte', 'Retour à mes écoles', 'Voir les écoles']],
]);

it('ramène chacun dans son espace', function (string $adresse, string $libelle, string $retour) {
    $page = $this->get($adresse)->assertNotFound()->assertDontSee('role="search"', false);
    expect(($this->boutons)($page)[$libelle])->toBe($retour);
})->with([
    'administration' => ['/admin/une-page-absente', 'Retour à l’administration', fn (): string => route('admin')],
    'relais' => ['/relais/une-page/absente', 'Retour à l’espace relais', fn (): string => route('relais')],
    'mon école' => ['/mon-ecole/une-page-absente', 'Retour à mon compte', fn (): string => route('mon-compte')],
    'mon compte' => ['/mon-compte/une-page-absente', 'Retour à mon compte', fn (): string => route('mon-compte')],
]);

it('garde sur l’hôte des écoles et celui des relais des liens qui mènent quelque part', function (string $hote, string $libelle) {
    $racine = 'https://ntanova.test';
    config(['app.url' => $racine, 'espaces.hotes' => ['site' => 'ntanova.test', 'ecole' => 'ecole.ntanova.test', 'relais' => 'relais.ntanova.test']]);
    // Les adresses de chaque hôte se décident au démarrage : cette route porte le même nom qu'en ligne.
    Route::domain('ntanova.test')->get('/', fn () => '')->name('accueil');
    Route::domain('ntanova.test')->get('/ecoles', fn () => '')->name('annuaire');
    Route::domain('ecole.ntanova.test')->get('/', fn () => '')->name('ecole.entree');
    Route::domain('relais.ntanova.test')->get('/', fn () => '')->name('relais');
    Route::getRoutes()->refreshNameLookups();
    $page = $this->get('https://'.$hote.'/une-page-absente')->assertNotFound()->assertSee($racine.'/orienter/')->assertSee($racine.'/contact/')
        ->assertDontSee('href="/ecoles/"', false)->assertDontSee('href="/contact/"', false);

    expect(($this->boutons)($page)[$libelle])->toBe('https://'.$hote)->and(($this->boutons)($page)['Voir les écoles'])->toBe($racine.'/ecoles/');
})->with([
    'écoles' => ['ecole.ntanova.test', 'Retour à mes écoles'],
    'relais' => ['relais.ntanova.test', 'Retour à l’espace relais'],
]);

it('rouvre l’écran d’origine après un envoi refusé, jamais une autre adresse', function (int $code, string $bouton) {
    Route::middleware('web')->post('/admin/_essai-erreur', fn () => abort($code));
    $origine = url('/admin/rubriques');

    $page = $this->withHeader('referer', $origine)->post('/admin/_essai-erreur')->assertStatus($code);
    expect(($this->boutons)($page))->toMatchArray([$bouton => $origine, 'Retour à l’administration' => route('admin')]);
    foreach (['https://ailleurs.test/admin', url('/').'.ailleurs.test/', 'javascript:alert(1)'] as $etrangere) {
        $page = $this->withHeader('referer', $etrangere)->post('/admin/_essai-erreur')->assertStatus($code)->assertDontSee($etrangere, false);
        expect(($this->boutons)($page))->not->toHaveKey($bouton)->toHaveKey('Retour à l’administration');
    }
})->with([
    [409, 'Revenir à l’écran de départ'], [413, 'Revenir au formulaire'], [419, 'Rouvrir la page'], [429, 'Revenir au formulaire'], [500, 'Réessayer'], [503, 'Réessayer'],
]);

it('propose de se reconnecter quand la session s’est fermée ailleurs, puis ramène au même écran', function (string $venuDe, string $retour) {
    Route::middleware('web')->post('/_essai-erreur', fn () => abort(401));
    $page = $this->withHeader('referer', url($venuDe))->post('/_essai-erreur')->assertUnauthorized()->assertSeeText('Rien n’a été enregistré.');

    expect(($this->boutons)($page))->toHaveKey('Se connecter', url($retour));
})->with([
    'depuis un écran du site' => ['/mon-ecole/700001/ma-page', '/mon-ecole/700001/ma-page'],
    'depuis une autre adresse' => ['https://ailleurs.test/mon-ecole', '/login'],
]);

it('dit de préparer une nouvelle publication quand l’école a été retirée puis rouverte', function () {
    $site = Campus::factory()->brouillon()->create(['city' => 'Dolisie', 'landmark' => 'Près de la gare fictive']);
    CampusCycle::factory()->for($site)->create(['cycle' => 'primaire']);
    $agent = agentInterne('fondateur');
    $preparee = app(PublierBrouillon::class)->preparer($agent, $site->id, [
        'source_origin' => 'fondateur', 'source_label' => 'Source fictive', 'scope_note' => 'Page entière', 'reason' => 'Première publication',
    ]);
    foreach ([true, false] as $retirer) {
        app(ChangerPublication::class)->handle($agent, $site->id, $site->fresh()->page_version, 'Vérification', $retirer);
    }

    $page = $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->withHeader('referer', route('admin.catalogue.publier.voir', $site))
        ->post(route('admin.catalogue.publier.decider', [$site, $preparee]), ['revision' => $preparee->revision, 'confirmer' => '1', 'mode_fondateur' => '1'])
        ->assertStatus(409)->assertSeeText('Cette préparation ne vaut plus')->assertSeeText('Rien n’a été publié');
    $suite = ($this->boutons)($page)['Préparer une nouvelle publication'];

    expect($site->fresh()->public_number)->toBeNull();
    $this->get($suite)->assertOk()->assertSee('id="preparer"', false);
});

it('dit qu’un lien expiré ne vaut plus, sans accuser le compte, et propose d’en demander un autre', function () {
    $personne = User::factory()->unverified()->create();
    $lien = VerifierAdresse::lien($personne);
    $this->travel(2)->days();

    $page = $this->actingAs($personne)->get($lien)->assertForbidden()->assertSeeText('Ce lien ne vaut plus')->assertDontSeeText('Accès refusé');
    expect(($this->boutons)($page))->toHaveKey('Demander un nouveau lien', route('verification.notice'))
        ->and($personne->fresh()->hasVerifiedEmail())->toBeFalse();
});
