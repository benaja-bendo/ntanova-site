<?php

use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusCycle;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

it('garde le pilote hors des moteurs et ne liste que les fiches et les lieux publiés dans la cible', function () {
    $site = Campus::factory()->publiee()->create(['city' => 'Ouesso', 'public_number' => 712345, 'public_slug' => 'institut']);
    config(['espaces.simulation' => true, 'annuaire.indexable' => true]);
    $this->get('/robots.txt')->assertOk()->assertSee('Disallow: /')->assertDontSee('Sitemap');
    $this->get('/sitemap.xml')->assertOk()->assertDontSee('712345');
    $this->get('/llms.txt')->assertOk()->assertDontSee('712345');
    config(['espaces.simulation' => false]);
    $this->get('/robots.txt')->assertOk()->assertSee('Sitemap: '.url('/sitemap.xml'));
    $contenu = $this->get('/sitemap.xml')->assertOk()->assertSee('/ecoles/ouesso/')->assertSee('/ecoles/institut-712345/')
        ->assertDontSee('mon-compte')->assertDontSee('admin')->assertDontSee('demo')->assertDontSee('guide-relais')->getContent();
    expect(simplexml_load_string($contenu))->not->toBeFalse();
    $this->get('/llms.txt')->assertOk()->assertSee('712345');
    $this->get('/.well-known/security.txt')->assertOk()->assertSee('Contact:')->assertSee('Expires:');
    $this->get('/ecoles/?q=anglais')->assertOk()->assertSee('name="robots" content="noindex"', false);
    $this->get('/ecoles/')->assertOk()->assertDontSee('name="robots" content="noindex"', false);
    $site->forceFill(['publication' => Publication::Retiree, 'retired_at' => now()])->save();
    foreach (['/sitemap.xml', '/llms.txt'] as $url) {
        $this->get($url)->assertDontSee('712345')->assertDontSee('ouesso');
    }
});

it('produit les aperçus et le QR à la demande sans maintenir de copie publique après retrait', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 712346, 'public_slug' => 'ecole-test']);
    $image = '/partage/ecoles/ecole-test-712346.png';
    $qr = '/partage/qr/712346.svg';
    $this->get($site->adressePublique())->assertOk()->assertSee($image);
    foreach (['/partage/ntanova.png', $image] as $url) {
        $png = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->getContent();
        expect(array_slice(getimagesizefromstring($png), 0, 2))->toBe([1200, 630]);
    }
    $this->get($qr)->assertOk()->assertSee('<svg', false);
    $this->get('/partage/affiche/712346/')->assertNotFound();
    $site->forceFill(['publication' => Publication::Retiree, 'retired_at' => now()])->save();
    $this->get($qr)->assertNotFound();
    $this->get($image)->assertNotFound();
});

it('impose la barre finale en 301 sur les pages HTML canoniques sans casser les redirections en 1 saut ni les 404', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 712350, 'public_slug' => 'ecole-barre', 'city' => 'Pointe-Noire']);
    config(['annuaire.barre_finale_en_test' => true]);
    $noyau = app(Kernel::class);

    foreach ([
        ['/ecoles', '/ecoles/'],
        ['/ecoles?ville=pointe-noire', '/ecoles/?ville=pointe-noire'],
        ['/ecoles/ecole-barre-712350', '/ecoles/ecole-barre-712350/'],
        ['/villes', '/villes/'],
        ['/contact', '/contact/'],
        ['/contribuer', '/contribuer/'],
    ] as [$sansBarre, $avecBarre]) {
        $reponse = $noyau->handle(Request::create($sansBarre, 'GET'));
        expect($reponse->getStatusCode())->toBe(301, $sansBarre)
            ->and($reponse->headers->get('Location'))->toEndWith($avecBarre);
    }

    // Les pages déjà canoniques répondent 200 sans redirection ni cookie.
    foreach (['/', '/ecoles/', '/ecoles/ecole-barre-712350/', '/robots.txt', '/sitemap.xml', '/llms.txt', '/contribuer/fiche/712350.json'] as $url) {
        $reponse = $noyau->handle(Request::create($url, 'GET'));
        expect($reponse->getStatusCode())->toBe(200, $url)
            ->and($reponse->headers->getCookies())->toBeEmpty();
    }

    // Les redirections historiques restent en 1 seul saut même sans barre finale.
    foreach ([
        ['/recherche?q=anglais', '/ecoles/?q=anglais'],
        ['/autour-de-moi', '/ecoles/?autour=3'],
        ['/formations/niveau/primaire', '/ecoles/?niveau=primaire'],
        ['/pour-les-ecoles/outils', '/pour-les-ecoles/'],
    ] as [$ancien, $cible]) {
        $reponse = $noyau->handle(Request::create($ancien, 'GET'));
        expect($reponse->getStatusCode())->toBe(301, $ancien)
            ->and($reponse->headers->get('Location'))->toEndWith($cible);
    }

    // Une adresse inconnue répond 404 sans redirection.
    $inconnue = $noyau->handle(Request::create('/inconnu', 'GET'));
    expect($inconnue->getStatusCode())->toBe(404);
});

it('tient les contrôles U00c : fusion, filtres, en-têtes sécurité, CSP, favicon et zéro cookie public', function () {
    $s = Campus::factory()->publiee()->create(['public_number' => 712360, 'public_slug' => 'soleil', 'city' => 'Pointe-Noire', 'district' => 'Tié-Tié']);
    CampusCycle::factory()->create(['campus_id' => $s->id, 'cycle' => 'primaire']);
    $b = Campus::factory()->publiee()->create(['public_number' => 712361, 'public_slug' => 'fleuve', 'city' => 'Brazzaville', 'district' => 'Poto-Poto']);
    CampusCycle::factory()->create(['campus_id' => $b->id, 'cycle' => 'lycee']);
    $r = Campus::factory()->retiree()->create(['public_number' => 712362, 'public_slug' => 'fermee']);

    // Ancien nom et doublon fusionné F (712399) vers S : 301 en 1 saut.
    foreach (['ancien-soleil-712360', 'vieux-doublon-712399', '712399'] as $alias) {
        DB::table('campus_aliases')->insert([
            'id' => hash('sha256', $alias),
            'kind' => 'numerotee',
            'address_path' => $alias,
            'campus_id' => $s->id,
        ]);
    }
    $cibleS = $s->adressePublique().'/';
    $this->get('/ecoles/712360/')->assertStatus(302)->assertRedirect($cibleS);
    $this->get('/ecoles/ancien-soleil-712360/')->assertStatus(301)->assertRedirect($cibleS);
    $this->get('/ecoles/vieux-doublon-712399/')->assertStatus(301)->assertRedirect($cibleS);
    $this->get('/ecoles/712399/')->assertStatus(301)->assertRedirect($cibleS);
    $this->get('/ecoles/712362/')->assertNotFound();
    $this->get('/ecoles/fermee-712362/')->assertNotFound();
    $this->get('/ecoles/999999/')->assertNotFound();

    // Filtres ville (slug) et niveau.
    $this->get('/ecoles/?ville=pointe-noire')->assertOk()->assertSee('712360')->assertDontSee('712361');
    $this->get('/ecoles/?niveau=P')->assertOk()->assertSee('712360')->assertDontSee('712361');

    // En-têtes de sécurité, CSP et absence de Set-Cookie sur le public et JSON de préremplissage.
    foreach (['/', '/ecoles/', $cibleS, '/villes/', '/orienter/', '/orienter/domaines/', '/orienter/domaines/gestion/', '/orienter/pour-un-enfant/', '/orienter/apres-le-bac/', '/orienter/me-former/', '/pour-les-ecoles/', '/a-propos/', '/methode/', '/donnees/', '/confidentialite/', '/mentions-legales/', '/contribuer/fiche/712360.json'] as $url) {
        $reponse = $this->get($url)
            ->assertOk()
            ->assertHeaderMissing('Set-Cookie')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        expect((string) $reponse->headers->get('Content-Security-Policy'))
            ->toContain("default-src 'self'")
            ->toContain("frame-ancestors 'none'");
    }

    // En-têtes de sécurité et CSP présents aussi sur les formulaires publics sous session.
    foreach (['/contact/', '/contribuer/'] as $url) {
        $reponse = $this->get($url)
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
        expect((string) $reponse->headers->get('Content-Security-Policy'))
            ->toContain("default-src 'self'")
            ->toContain("frame-ancestors 'none'");
    }

    // Ancres attendues par U00c §7 #21.
    $this->get('/orienter/')->assertOk()->assertSee('id="o-activites"', false);
    $this->get('/pour-les-ecoles/')->assertOk()->assertSee('id="referencer"', false);
    $this->get('/donnees/')->assertOk()->assertSee('id="conditions"', false);
    $this->get('/methode/')->assertOk()->assertSee('id="m-mentions"', false);

    // Favicon non vide présent dans public/.
    expect(is_file(public_path('favicon.ico')))->toBeTrue()
        ->and(filesize(public_path('favicon.ico')))->toBeGreaterThan(0);
});
