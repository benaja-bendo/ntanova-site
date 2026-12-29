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

test('un compte confirmé voit son nom, son adresse, sa sortie et le chemin du site public (hors indexation)', function () {
    $user = User::factory()->create(['name' => 'Personne Fictive', 'email' => 'personne.fictive@example.test']);

    $this->actingAs($user)
        ->get(route('mon-compte'))
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertSee('NTanova, accueil')
        ->assertSee('href="'.route('accueil').'"', false)
        ->assertSeeText(['Écoles et formations', 'S’orienter', 'Profil et sécurité'])
        ->assertSee('href="'.route('mon-compte.profil').'"', false)
        ->assertSee('Personne Fictive')
        ->assertSee('personne.fictive@example.test')
        ->assertSee('Se déconnecter');
});

test('un directeur va de son compte à son école et en revient, sans entrée en double', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 710101, 'public_slug' => 'campus-centre', 'label' => 'Campus Centre']);
    $directeur = SchoolMembership::factory()->for($site->institution)->create(['campus_id' => null]);
    $urlEspace = route('ecole.page.espace', ['numero' => '710101']);
    $this->actingAs($directeur->user)->get(route('mon-compte.espaces'))->assertOk()->assertSee('href="'.$urlEspace.'"', false);

    foreach ([route('mon-compte') => 'Accueil', $urlEspace => 'Accueil', route('ecole.page.questions.index', ['numero' => '710101']) => 'Questions'] as $url => $ouverte) {
        $doc = HTMLDocument::createFromString($this->get($url)->assertOk()->getContent(), LIBXML_NOERROR);
        $entrees = $courantes = [];
        foreach ($doc->querySelectorAll('nav.menu-local a') as $lien) {
            $entrees[trim($lien->textContent)] = $lien->getAttribute('href');
            if ($lien->getAttribute('aria-current') !== null) {
                $courantes[trim($lien->textContent)] = $lien->getAttribute('aria-current');
            }
        }
        expect($courantes)->toBe([$ouverte => 'page'])
            ->and($doc->querySelectorAll('nav.menu-local a')->length)->toBe(count($entrees))
            ->and($entrees['Accueil'])->toBe($url === route('mon-compte') ? $url : $urlEspace);
        if ($url !== route('mon-compte')) {
            expect($doc->querySelector('.haut a')->getAttribute('href'))->toBe(route('mon-compte'));
        }
    }
});

test('un administrateur sans école voit l’administration dans ses espaces, et aucune école', function () {
    $this->seed(RoleSeeder::class);
    $admin = User::factory()->withTwoFactor()->create();
    $admin->assignRole(Role::Administrateur);

    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))->get(route('admin'))->assertOk()
        ->assertSee('href="'.route('accueil').'"', false)->assertSee('href="'.route('mon-compte').'"', false)->assertDontSeeText('Espace école');
    $this->get(route('mon-compte.espaces'))->assertOk()->assertSee('href="'.route('admin').'"', false)->assertSeeText('Aucun accès actif');
});

test('la messagerie visiteur garde « Messages » actif, affiche un fil d’Ariane et des pastilles d’état', function () {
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
        ->assertSee(route('mon-compte'))
        ->assertSee('pastille-etat', false)
        ->getContent();
    // Les deux questions à la même école forment une seule conversation, qui les montre toutes deux.
    expect(HTMLDocument::createFromString($listeHtml, LIBXML_NOERROR)->querySelectorAll('.conv-liste li')->length)->toBe(1);
    $this->get(route('dialogue.lire', $filClos))->assertOk()->assertSeeText('Échange clos le')->assertSeeText('Question retirée le');
    $docListe = HTMLDocument::createFromString($listeHtml, LIBXML_NOERROR);
    expect($docListe->querySelectorAll('nav.menu-local [aria-current]')->length)->toBe(1)
        ->and(trim($docListe->querySelector('nav.menu-local [aria-current=page]')->textContent))->toBe('Messages');

    $ecrireHtml = $this->actingAs($visiteur)->get(route('dialogue.ecrire', '710102'))->assertOk()
        ->assertSee(route('mon-compte'))
        ->getContent();
    $docEcrire = HTMLDocument::createFromString($ecrireHtml, LIBXML_NOERROR);
    expect($docEcrire->querySelector('.retour-a-traiter a')->getAttribute('href'))->toBe(route('dialogue.index'))
        ->and($docEcrire->querySelectorAll('nav.menu-local [aria-current]')->length)->toBe(1)
        ->and(trim($docEcrire->querySelector('nav.menu-local [aria-current=true]')->textContent))->toBe('Messages');

    $filHtml = $this->actingAs($visiteur)->get(route('dialogue.lire', $filClos))->assertOk()
        ->assertSee(route('mon-compte'))
        ->getContent();
    $docFil = HTMLDocument::createFromString($filHtml, LIBXML_NOERROR);
    expect($docFil->querySelector('.retour-a-traiter a')->getAttribute('href'))->toBe(route('dialogue.index'))
        ->and($docFil->querySelectorAll('nav.menu-local [aria-current]')->length)->toBe(1)
        ->and(trim($docFil->querySelector('nav.menu-local [aria-current=true]')->textContent))->toBe('Messages');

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
