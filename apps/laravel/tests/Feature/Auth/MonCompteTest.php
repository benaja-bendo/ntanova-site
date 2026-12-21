<?php

use App\Enums\Role;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Dom\HTMLDocument;

test('un invité est renvoyé à la connexion', function () {
    $this->get(route('mon-compte'))->assertRedirect(route('login'));
});

test('un compte non confirmé est renvoyé à l’avis de confirmation', function () {
    $this->actingAs(User::factory()->unverified()->create())
        ->get(route('mon-compte'))
        ->assertRedirect(route('verification.notice'));
});

test('un compte confirmé voit son nom, son adresse et le même habillage public NTanova (hors indexation)', function () {
    $user = User::factory()->create(['name' => 'Personne Fictive', 'email' => 'personne.fictive@example.test']);

    $this->actingAs($user)
        ->get(route('mon-compte'))
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertSee('class="bandeau"', false)
        ->assertSee('class="pied"', false)
        ->assertSeeText('Écoles et formations')
        ->assertSeeText('S’orienter')
        ->assertSeeText('Pour les écoles')
        ->assertDontSeeText('Espace école')
        ->assertSee('Personne Fictive')
        ->assertSee('personne.fictive@example.test')
        ->assertSee('Se déconnecter');
});

test('un directeur garde les trois piliers stables, un lien Espace école vers son site et aucun doublon dans le menu mobile', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 710101, 'public_slug' => 'campus-centre', 'label' => 'Campus Centre']);
    $directeur = SchoolMembership::factory()->for($site->institution)->create(['campus_id' => null]);
    $urlEspace = route('ecole.page.espace', ['numero' => '710101']);

    foreach ([route('mon-compte'), $urlEspace, route('ecole.page.questions.index', ['numero' => '710101'])] as $url) {
        $html = $this->actingAs($directeur->user)->get($url)->assertOk()->getContent();
        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        $portails = [];
        foreach ($doc->querySelectorAll('.portails a') as $lien) {
            $portails[] = [trim($lien->textContent), $lien->getAttribute('href'), $lien->getAttribute('aria-current')];
        }

        expect(array_column($portails, 0))->toBe([
            'Écoles et formations',
            'S’orienter',
            'Pour les écoles',
            'Espace école',
        ]);
        expect($portails[3][1])->toBe($urlEspace);

        if ($url === route('mon-compte')) {
            expect($portails[3][2])->toBeNull();
            expect($doc->querySelector('.bandeau .compte')?->getAttribute('aria-current'))->toBe('page');
        } else {
            expect($portails[3][2])->toBe($url === $urlEspace ? 'page' : 'true');
            expect($doc->querySelector('.bandeau .compte')?->getAttribute('aria-current'))->toBeNull();
        }

        $liensMenu = [];
        foreach ($doc->querySelectorAll('.bandeau .menu a') as $lien) {
            $liensMenu[] = trim($lien->textContent);
        }
        expect(array_count_values($liensMenu)['Espace école'] ?? 0)->toBe(1);
        expect($liensMenu)->toContain('S’orienter');
    }
});

test('un administrateur sans mandat école ne voit pas Espace école dans le bandeau ni dans le menu mobile', function () {
    $this->seed(RoleSeeder::class);
    $admin = User::factory()->withTwoFactor()->create();
    $admin->assignRole(Role::Administrateur);

    $html = $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))
        ->get(route('admin'))->assertOk()->getContent();
    $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    $liensMenu = [];
    foreach ($doc->querySelectorAll('.bandeau .menu a') as $lien) {
        $liensMenu[] = trim($lien->textContent);
    }

    expect($liensMenu)->toContain('Écoles et formations', 'S’orienter', 'Pour les écoles', 'Administration')
        ->not->toContain('Espace école');
});

test('la messagerie visiteur garde Mon compte actif, affiche un fil d’Ariane et des pastilles d’état', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 710102, 'public_slug' => 'campus-nord', 'label' => 'Campus Nord']);
    SchoolMembership::factory()->directeurDuSite($site)->create();
    $visiteur = User::factory()->create();

    $filClos = SchoolEnquiry::factory()->for($visiteur, 'auteur')->for($site)->create([
        'institution_id' => $site->institution_id,
        'topic' => 'autre',
        'destination' => SchoolEnquiry::destination($site),
        'closed_at' => now(),
    ]);
    $filRetire = SchoolEnquiry::factory()->for($visiteur, 'auteur')->for($site)->create([
        'institution_id' => $site->institution_id,
        'topic' => 'autre',
        'destination' => SchoolEnquiry::destination($site),
        'withdrawn_at' => now(),
    ]);

    $listeHtml = $this->actingAs($visiteur)->get(route('dialogue.index'))->assertOk()
        ->assertSee('class="fil-ariane"', false)
        ->assertSee(route('mon-compte'))
        ->assertSee('pastille-etat', false)
        ->assertSeeText('Clos')
        ->assertSeeText('Question retirée')
        ->getContent();
    $docListe = HTMLDocument::createFromString($listeHtml, LIBXML_NOERROR);
    expect($docListe->querySelector('.bandeau .compte')?->getAttribute('aria-current'))->toBe('true');

    $ecrireHtml = $this->actingAs($visiteur)->get(route('dialogue.ecrire', '710102'))->assertOk()
        ->assertSee('class="fil-ariane"', false)
        ->assertSee(route('mon-compte'))
        ->getContent();
    $docEcrire = HTMLDocument::createFromString($ecrireHtml, LIBXML_NOERROR);
    expect($docEcrire->querySelector('.bandeau .compte')?->getAttribute('aria-current'))->toBe('true');

    $filHtml = $this->actingAs($visiteur)->get(route('dialogue.lire', $filClos))->assertOk()
        ->assertSee('class="fil-ariane"', false)
        ->assertSee(route('mon-compte'))
        ->getContent();
    $docFil = HTMLDocument::createFromString($filHtml, LIBXML_NOERROR);
    expect($docFil->querySelector('.bandeau .compte')?->getAttribute('aria-current'))->toBe('true');

    expect($filRetire->estClos())->toBeTrue();
});

test('l’écran de double vérification n’affiche pas Se connecter dans le bandeau', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));

    $html = $this->get(route('two-factor.login'))->assertOk()
        ->assertSeeText('Utiliser un autre compte')
        ->getContent();
    $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    expect($doc->querySelector('.bandeau-actions .compte'))->toBeNull();
});
