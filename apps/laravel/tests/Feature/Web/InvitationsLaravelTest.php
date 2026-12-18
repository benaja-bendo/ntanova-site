<?php

declare(strict_types=1);

use App\Infrastructure\Postgres\BaseComptes;
use App\Metier\Acces\Authentification;
use App\Metier\Acces\InvitationRecue;
use App\Metier\Acces\InvitationsRecues;
use App\Metier\Acces\JetonDAcces;
use App\Metier\Acces\RelectureDesAcces;
use App\Metier\Acces\ReponseAInvitation;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\PileJetable;

// Sans base : un visiteur n'atteint ni la liste ni la décision, et rien n'est appelé.
it('renvoie un visiteur vers la connexion, sans lire ni décider', function () {
    config(['ntanova.comptes.pilote' => 'laravel']);
    $this->get('/compte/invitations')->assertRedirectToRoute('connexion');
    $this->post('/compte/invitations', ['invitation' => '7e371c10-5b00-4c5b-af43-5f9a9f143c6c', 'decision' => 'accepter'])->assertRedirectToRoute('connexion');
    Http::assertNothingSent();
});

// Sur la copie jetable de `postgres-laravel.sh essai` (lancée par `recette-laravel.mjs tester-portable`), où Nina a deux
// invitations en attente créées par le circuit existant. Chaque essai tourne dans une transaction annulée.
describe('sur la copie autonome', function () {
    beforeEach(function () {
        if (env('NTANOVA_RECETTE_AUTONOME') !== 'oui') {
            $this->markTestSkipped('Copie portable absente.');
        }
        // La cible : la copie jetable au SQL du dépôt, jamais la base en cours (56622), qui n'a pas ces fonctions.
        expect(config('ntanova.comptes.port'))->toBe(56632);
        $this->pdo = app(BaseComptes::class)->connexion();
        $this->pdo->beginTransaction();
        $fictifs = json_decode(file_get_contents('/tmp/ntanova-laravel-autonome/recette.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->comptes = array_column($fictifs['comptes'], null, 'cle');
        config(['ntanova.comptes.pilote' => 'laravel']);
        $this->connecter = function (string $nom): void {
            $this->post('/connexion', ['courriel' => $nom.'@recette.invalid', 'mot_de_passe' => $this->comptes[$nom]['motDePasse']])->assertRedirectToRoute('compte');
        };
        // Les invitations en attente du compte connecté, relues dans la base, par école.
        $this->enAttente = fn (): array => array_column(array_map(
            fn (InvitationRecue $i) => ['ecole' => $i->ecole, 'invitation' => $i],
            app(InvitationsRecues::class)->enAttente(auth()->user()->identite),
        ), 'invitation', 'ecole');
        $this->palmiers = '[Exemple] École des Palmiers';
        $this->manguiers = '[Exemple] Lycée les Manguiers';
    });

    afterEach(function () {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    });

    it('montre à Nina ses deux invitations depuis Mon compte, sans rien changer par GET', function () {
        ($this->connecter)('nina');
        $this->get('/compte')->assertSee(route('invitations'))->assertSeeText('Invitations d’école reçues');
        $page = $this->get('/compte/invitations')->assertOk()
            ->assertSeeText([$this->palmiers, 'exemple-ecole-des-palmiers', 'Tient la page', 'Numéro public du site'])
            ->assertSeeText([$this->manguiers, 'Tout l’établissement', 'Responsable', 'À accepter avant le'])
            ->assertDontSeeText(['@recette.invalid', 'rose', 'theo']);
        $invitations = ($this->enAttente)();
        expect($invitations)->toHaveCount(2)
            ->and($invitations[$this->palmiers]->numeroPublic)->toBeTrue()
            ->and($invitations[$this->manguiers]->site)->toBeNull();
        $page->assertSeeText($invitations[$this->palmiers]->echeance->court());
        $this->get('/compte/invitations')->assertOk();
        expect(($this->enAttente)())->toHaveCount(2);
        $this->get('/compte/acces')->assertSeeText('Aucun');
        Http::assertNothingSent();
    });

    it('ouvre le mandat exact, visible dans Mes accès dès la requête suivante, et rejoue le double clic', function () {
        ($this->connecter)('nina');
        $id = ($this->enAttente)()[$this->palmiers]->id;
        // Ce que le navigateur ajoute ne compte pas : le compte, le rôle et le site viennent de la base.
        $decision = ['invitation' => $id, 'decision' => 'accepter', 'compte' => PileJetable::COMPTES['theo'], 'role' => 'responsable', 'site' => PileJetable::SITES['centre']];
        $this->post('/compte/invitations', $decision)->assertRedirectToRoute('compte.acces')->assertSessionHas('statut', ReponseAInvitation::Acceptee->libelle());
        $this->get('/compte/acces')->assertSeeText(['Invitation acceptée', $this->palmiers.' · exemple-ecole-des-palmiers', 'Tient la page, avec le numéro public du site'])
            ->assertDontSeeText(['Responsable', 'Centre']);
        expect(auth()->id())->toBe(PileJetable::COMPTES['nina'])
            ->and(array_keys(($this->enAttente)()))->toBe([$this->manguiers]);
        $this->post('/compte/invitations', $decision)->assertRedirectToRoute('compte.acces');
        $mandats = app(RelectureDesAcces::class)->pour(auth()->user()->identite)->mandats;
        expect($mandats)->toHaveCount(1)
            ->and($mandats[0]->role)->toBe('tient_la_page')
            ->and($mandats[0]->numeroPublic)->toBeTrue();
        $this->post('/compte/invitations', ['invitation' => $id, 'decision' => 'refuser'])
            ->assertRedirectToRoute('invitations')->assertSessionHasErrors(['invitation' => ReponseAInvitation::DejaAcceptee->libelle()]);
        expect(app(RelectureDesAcces::class)->pour(auth()->user()->identite)->mandats)->toHaveCount(1);
        Http::assertNothingSent();
    });

    it('refuse sans ouvrir d’accès, retire l’invitation de la liste et ne refuse qu’une fois', function () {
        ($this->connecter)('nina');
        $id = ($this->enAttente)()[$this->manguiers]->id;
        $this->post('/compte/invitations', ['invitation' => $id, 'decision' => 'refuser'])
            ->assertRedirectToRoute('invitations')->assertSessionHas('statut', ReponseAInvitation::Refusee->libelle());
        $this->get('/compte/invitations')->assertSeeText(['Invitation refusée', $this->palmiers])->assertDontSeeText($this->manguiers);
        $this->post('/compte/invitations', ['invitation' => $id, 'decision' => 'refuser'])->assertSessionHas('statut', ReponseAInvitation::Refusee->libelle());
        $this->post('/compte/invitations', ['invitation' => $id, 'decision' => 'accepter'])
            ->assertSessionHasErrors(['invitation' => ReponseAInvitation::Indisponible->libelle()]);
        $this->get('/compte/acces')->assertSeeText('Aucun')->assertDontSeeText($this->manguiers);
        expect(array_keys(($this->enAttente)()))->toBe([$this->palmiers]);
    });

    it('ne dit rien à un tiers qui connaît l’identifiant exact, comme pour une invitation absente', function () {
        ($this->connecter)('nina');
        $id = ($this->enAttente)()[$this->palmiers]->id;
        $this->post('/deconnexion');
        ($this->connecter)('theo');
        expect(($this->enAttente)())->toBe([]);
        $this->get('/compte/invitations')->assertSeeText('Aucune invitation en attente')->assertDontSeeText($this->palmiers);
        $refus = ['invitation' => ReponseAInvitation::Indisponible->libelle()];
        foreach (['accepter', 'refuser'] as $choix) {
            $this->post('/compte/invitations', ['invitation' => $id, 'decision' => $choix])->assertRedirectToRoute('invitations')->assertSessionHasErrors($refus);
            $this->post('/compte/invitations', ['invitation' => (string) Str::uuid(), 'decision' => $choix])->assertRedirectToRoute('invitations')->assertSessionHasErrors($refus);
        }
        $this->get('/compte/acces')->assertSeeText('Centre')->assertDontSeeText($this->palmiers);
        expect(auth()->id())->toBe(PileJetable::COMPTES['theo']);
        $this->post('/deconnexion');
        ($this->connecter)('nina');
        expect(($this->enAttente)())->toHaveCount(2);
    });

    it('valide l’identifiant et le choix avant tout appel', function (array $formulaire, string $champ) {
        ($this->connecter)('nina');
        $this->post('/compte/invitations', $formulaire)->assertRedirectToRoute('invitations')->assertSessionHasErrors($champ);
        expect(($this->enAttente)())->toHaveCount(2);
    })->with([
        [['invitation' => 'pas-un-uuid', 'decision' => 'accepter'], 'invitation'],
        [['decision' => 'accepter'], 'invitation'],
        [['invitation' => '7e371c10-5b00-4c5b-af43-5f9a9f143c6c'], 'decision'],
        [['invitation' => '7e371c10-5b00-4c5b-af43-5f9a9f143c6c', 'decision' => 'tout'], 'decision'],
    ]);

    it('n’accepte pas une invitation devenue indisponible entre l’affichage et la décision', function () {
        ($this->connecter)('nina');
        $this->get('/compte/invitations')->assertSeeText($this->manguiers);
        $id = ($this->enAttente)()[$this->manguiers]->id;
        // Un autre navigateur de Nina refuse la même invitation pendant que la page reste ouverte.
        $auth = app(Authentification::class);
        $ailleurs = $auth->identifier($auth->connecter('nina@recette.invalid', $this->comptes['nina']['motDePasse'])->acces);
        expect(app(InvitationsRecues::class)->repondre($ailleurs, $id, false))->toBe(ReponseAInvitation::Refusee);
        $this->post('/compte/invitations', ['invitation' => $id, 'decision' => 'accepter'])
            ->assertRedirectToRoute('invitations')->assertSessionHasErrors(['invitation' => ReponseAInvitation::Indisponible->libelle()]);
        $this->get('/compte/acces')->assertSeeText('Aucun');
    });

    it('ne décide rien pour une session révoquée', function () {
        ($this->connecter)('nina');
        $id = ($this->enAttente)()[$this->palmiers]->id;
        app(Authentification::class)->deconnecter(new JetonDAcces(session('personne.acces')));
        $this->post('/compte/invitations', ['invitation' => $id, 'decision' => 'accepter'])->assertRedirectToRoute('connexion')->assertSessionMissing('personne');
        // Laravel renvoie ensuite vers la page précédente d'un POST refusé (`redirect()->guest`), pas forcément Mon compte.
        $this->post('/connexion', ['courriel' => 'nina@recette.invalid', 'mot_de_passe' => $this->comptes['nina']['motDePasse']])->assertRedirect();
        expect(($this->enAttente)())->toHaveCount(2);
        $this->get('/compte/acces')->assertSeeText('Aucun');
    });

    it('exige le second facteur avant de lire ou de décider', function () {
        ($this->connecter)('nina');
        $id = ($this->enAttente)()[$this->palmiers]->id;
        $this->post('/deconnexion');
        ($this->connecter)('ada');
        $this->get('/compte/invitations')->assertRedirectToRoute('connexion.code');
        $this->post('/compte/invitations', ['invitation' => $id, 'decision' => 'accepter'])->assertRedirectToRoute('connexion.code');
        // Même appelée directement, la base refuse la session d'Ada tant que le code n'est pas saisi.
        expect(app(InvitationsRecues::class)->repondre(auth()->user()->identite, $id, true))->toBe(ReponseAInvitation::SessionFermee);
        $this->post('/deconnexion');
        ($this->connecter)('nina');
        expect(($this->enAttente)())->toHaveCount(2);
    });
});
