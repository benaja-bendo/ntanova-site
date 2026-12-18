<?php

declare(strict_types=1);

use App\Metier\Acces\Authentification;
use App\Metier\Acces\EnvoiDHoraires;
use App\Metier\Acces\HorairesDUnSite;
use App\Metier\Acces\HorairesProposes;
use App\Metier\Acces\Identite;
use App\Metier\Acces\IssueDeLaReponse;
use App\Metier\Acces\JetonDAcces;
use App\Metier\Acces\ReponseAuRetrait;
use App\Metier\Acces\ReponseAuxHoraires;
use App\Metier\Acces\ReponseDeLEcole;
use App\Metier\Acces\RetraitDHoraires;
use App\Metier\Acces\ServiceDIdentiteIndisponible;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\CopieDesPropositions;
use Tests\Support\PileJetable;

// Sans base : un visiteur ne répond pas, une adresse malformée n'existe pas, et rien ne s'écrit par GET.
it('renvoie un visiteur vers la connexion, sans lire ni répondre', function () {
    config(['ntanova.comptes.pilote' => 'laravel']);
    $adresse = '/compte/horaires/'.PileJetable::SITES['palmiers'].'/reponse/'.Str::uuid()->toString();
    $this->post($adresse, ['echange' => 'x', 'reponse' => 'Bonjour'])->assertRedirectToRoute('connexion');
    $this->get($adresse)->assertStatus(405);
    $this->post('/compte/horaires/'.PileJetable::SITES['palmiers'].'/reponse/pas-une-proposition')->assertNotFound();
    Http::assertNothingSent();
});

// Sur la copie jetable de `postgres-laravel.sh essai-http`, chaque essai dans sa transaction annulée : voir CopieDesPropositions.
describe('sur la copie autonome', function () {
    beforeEach(function () {
        CopieDesPropositions::preparer($this);
        $this->question = 'Recette : « le soir » commence à quelle heure ? <b>Précisez</b> & merci.';
        $this->page = "/compte/horaires/{$this->palmiers}";
        // Nina envoie une proposition depuis la page du site, puis NTanova lui pose une question : version 2.
        $this->ninaPropose = function (array $horaires = ['matin', 'soir']): string {
            $this->post($this->page, ['horaires' => $horaires, 'envoi' => ($this->formulaire)($this->palmiers)])
                ->assertSessionHas('statut', ReponseAuxHoraires::Envoyee->libelle());

            return (string) ($this->ouverte)($this->palmiers);
        };
        $this->questionPosee = function () {
            ($this->ninaAccepte)();
            $p = ($this->ninaPropose)();
            expect(($this->decider)($p, 1, 'preciser', $this->question))->toBe('precision_demandee');

            return $p;
        };
        $this->repondre = fn (string $proposition, string $jeton, string $texte, ?string $site = null) => $this->post('/compte/horaires/'.($site ?? $this->palmiers)."/reponse/{$proposition}", ['echange' => $jeton, 'reponse' => $texte]);
        $this->messages = fn (string $proposition) => ($this->super)("select coalesce(string_agg(author_kind||'/'||kind,',' order by at,id),'aucun') from prive.page_proposal_messages where proposal_id=?::uuid", [$proposition]);
        $this->dernierEvenement = fn (string $proposition) => ($this->super)("select action||'/'||actor||'/'||from_status||'/'||to_status from prive.journal_propositions where proposal_id=?::uuid order by id desc limit 1", [$proposition]);
    });
    afterEach(fn () => CopieDesPropositions::annuler($this));

    it('montre la question entière, répond par POST, puis garde l’échange après actualisation et reconnexion, sans rien publier', function () {
        ($this->ninaAccepte)();
        $avant = ($this->publique)($this->palmiers);
        $p = ($this->ninaPropose)();
        // Envoyée sans question : ni échange ni formulaire de réponse.
        $this->get($this->page)->assertOk()->assertDontSee('name="echange"', false)->assertDontSeeText(['Échanges avec NTanova', 'Votre réponse à NTanova']);
        ($this->decider)($p, 1, 'preciser', $this->question);
        $journal = ($this->journal)();

        $page = $this->get($this->page)->assertOk()
            ->assertSeeTextInOrder(['En vigueur sur la fiche', 'Non renseignés', 'Votre proposition envoyée', 'Le matin, Le soir', 'À reprendre · NTanova a une question',
                'NTanova a une question sur cette proposition', 'Échanges avec NTanova', 'NTanova ·', $this->question, 'Votre réponse à NTanova', 'De 3 à 1 000 caractères', 'Répondre à NTanova'])
            ->assertSeeText('Retirer ma proposition')
            ->assertSee(route('horaires.repondre', ['site' => $this->palmiers, 'proposition' => $p]))
            ->assertDontSee('<b>Précisez</b>', false)
            ->assertDontSee([PileJetable::COMPTES['ada'], PileJetable::COMPTES['nina'], 'recette.invalid']);
        // La question une seule fois : le motif ne la répète pas. Lire n'a rien écrit.
        expect(substr_count((string) $page->getContent(), e($this->question)))->toBe(1)
            ->and(($this->etat)($p))->toBe('precision_demandee/2')->and(($this->journal)())->toBe($journal);

        $reponse = "Dès 17 h 30, été comme hiver.\nLe samedi : <script>alert(1)</script> & « à bientôt »";
        ($this->repondre)($p, ($this->echange)($this->palmiers), "  {$reponse}  ")
            ->assertRedirectToRoute('horaires.site', ['site' => $this->palmiers])->assertSessionHas('statut', IssueDeLaReponse::Repondue->libelle());
        expect(($this->etat)($p))->toBe('envoyee/3')
            ->and(($this->messages)($p))->toBe('ntanova/precision,ecole/reponse')
            ->and(($this->super)("select body from prive.page_proposal_messages where proposal_id=?::uuid and kind='reponse'", [$p]))->toBe($reponse)
            ->and(($this->journal)())->toBe($journal + 1)
            ->and(($this->dernierEvenement)($p))->toBe('proposition_etat/'.PileJetable::COMPTES['nina'].'/precision_demandee/envoyee')
            ->and(($this->publique)($this->palmiers))->toBe($avant)
            ->and(($this->propositions)($this->palmiers))->toBe(1);

        $relue = fn () => $this->get($this->page)->assertOk()
            ->assertSeeTextInOrder(['Votre proposition envoyée', 'Chez NTanova · rien à faire', 'Votre réponse est partie. NTanova relit la proposition.',
                'Échanges avec NTanova', 'NTanova ·', $this->question, 'Votre école ·', 'Dès 17 h 30, été comme hiver.', '<script>alert(1)</script> & « à bientôt »'])
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('name="echange"', false)->assertDontSeeText('Votre réponse à NTanova');
        $relue()->assertSeeText(IssueDeLaReponse::Repondue->libelle());
        // Actualiser, se reconnecter : l'échange est relu dans la base, sans le message d'état.
        $relue()->assertDontSeeText(IssueDeLaReponse::Repondue->libelle());
        ($this->changer)('nina');
        $relue();
        expect(($this->publique)($this->palmiers))->toBe($avant);
    });

    it('laisse un collègue mandaté répondre au nom de l’école, sans retrait ; l’auteur retire ensuite à la nouvelle version seulement', function () {
        $p = ($this->questionPosee)();
        $retraitPerime = ($this->confirmation)($this->palmiers, $p);
        ($this->changer)('rose');
        $this->get($this->page)->assertOk()
            ->assertSeeText(['Proposition envoyée par votre établissement', $this->question, 'Votre réponse à NTanova', 'seule la personne qui l’a envoyée peut la retirer'])
            ->assertDontSeeText(['Retirer ma proposition', 'retirez-la'])->assertDontSee('/retrait/', false);
        ($this->repondre)($p, ($this->echange)($this->palmiers), 'Oui : de 17 h à 21 h, du lundi au vendredi.')
            ->assertSessionHas('statut', IssueDeLaReponse::Repondue->libelle());
        expect(($this->etat)($p))->toBe('envoyee/3')
            ->and(($this->dernierEvenement)($p))->toBe('proposition_etat/'.PileJetable::COMPTES['rose'].'/precision_demandee/envoyee')
            ->and(($this->super)("select author_id from prive.page_proposal_messages where proposal_id=?::uuid and kind='reponse'", [$p]))->toBe(PileJetable::COMPTES['rose']);
        // Répondre ne donne pas le retrait.
        $this->get("{$this->page}/retrait/{$p}")->assertSessionHasErrors(['retrait' => ReponseAuRetrait::Introuvable->libelle()]);

        ($this->changer)('nina');
        $this->get($this->page)->assertSeeTextInOrder(['NTanova ·', $this->question, 'Votre école ·', 'de 17 h à 21 h'])->assertSeeText('Retirer ma proposition');
        // La confirmation lue avant la réponse fait relire ; une nouvelle confirmation retire pour de bon.
        $this->post("{$this->page}/retrait/{$p}", ['retrait' => $retraitPerime])->assertSessionHasErrors(['retrait' => ReponseAuRetrait::ARelire->libelle()]);
        expect(($this->etat)($p))->toBe('envoyee/3');
        $this->post("{$this->page}/retrait/{$p}", ['retrait' => ($this->confirmation)($this->palmiers, $p)])->assertSessionHas('statut', ReponseAuRetrait::Retiree->libelle());
        expect(($this->etat)($p))->toBe('retiree/4');
        $this->get($this->page)->assertSeeTextInOrder(['Propositions précédentes', 'Le matin, Le soir · Retirée', 'Échanges avec NTanova (2)', $this->question, 'de 17 h à 21 h']);
    });

    it('ne répond qu’une fois au double appui, refuse un autre texte sous le même formulaire et ne dit jamais résolue une nouvelle question', function () {
        $p = ($this->questionPosee)();
        $jeton = ($this->echange)($this->palmiers);
        $autreOnglet = ($this->echange)($this->palmiers);
        $journal = ($this->journal)();
        ($this->repondre)($p, $jeton, 'Première réponse.')->assertSessionHas('statut', IssueDeLaReponse::Repondue->libelle());
        // Le même envoi rejoué (double appui, réponse perdue) : rien de plus ; un autre texte sous ce formulaire : refusé.
        ($this->repondre)($p, $jeton, 'Première réponse.')->assertSessionHas('statut', IssueDeLaReponse::Rejouee->libelle());
        ($this->repondre)($p, $jeton, 'Un autre texte.')->assertSessionHasErrors(['echange' => IssueDeLaReponse::ConflitDeReponse->libelle()])->assertSessionMissing('statut');
        // Un autre onglet ouvert sur la même question : la réponse est déjà partie.
        ($this->repondre)($p, $autreOnglet, 'Réponse depuis un autre onglet.')->assertSessionHasErrors(['echange' => IssueDeLaReponse::DejaRepondue->libelle()]);
        expect(($this->messages)($p))->toBe('ntanova/precision,ecole/reponse')->and(($this->journal)())->toBe($journal + 1)->and(($this->etat)($p))->toBe('envoyee/3');

        // Une deuxième question : ni l'ancien formulaire ni le rejeu de la première réponse ne la résolvent.
        ($this->decider)($p, 3, 'preciser', 'Recette : et le samedi ?');
        ($this->repondre)($p, $jeton, 'Première réponse.')->assertSessionHas('statut', IssueDeLaReponse::RejoueeNouvelleQuestion->libelle());
        ($this->repondre)($p, $autreOnglet, 'Réponse depuis un autre onglet.')->assertRedirectToRoute('horaires.site', ['site' => $this->palmiers])
            ->assertSessionHasErrors(['reponse' => IssueDeLaReponse::ARelire->libelle()]);
        expect(($this->etat)($p))->toBe('precision_demandee/4')->and(($this->messages)($p))->toBe('ntanova/precision,ecole/reponse,ntanova/precision');
        // Le texte revient dans son champ, sous la nouvelle question, et rien ne part sans un nouveau geste.
        $this->get($this->page)->assertSeeTextInOrder(['Recette : et le samedi ?', 'Votre réponse à NTanova', 'Réponse depuis un autre onglet.', IssueDeLaReponse::ARelire->libelle()])
            ->assertDontSeeText('Votre réponse est partie');

        $longue = str_repeat('é', 999).'!';
        ($this->repondre)($p, ($this->echange)($this->palmiers), $longue)->assertSessionHas('statut', IssueDeLaReponse::Repondue->libelle());
        expect(($this->messages)($p))->toBe('ntanova/precision,ecole/reponse,ntanova/precision,ecole/reponse')
            ->and((int) ($this->super)("select count(*) from prive.page_proposal_messages where proposal_id=?::uuid and body='Première réponse.'", [$p]))->toBe(1)
            ->and(($this->etat)($p))->toBe('envoyee/5');
        $this->get($this->page)->assertSeeTextInOrder([$this->question, 'Première réponse.', 'Recette : et le samedi ?', $longue]);
    });

    it('arrête une réponse vide, trop courte ou trop longue avant tout appel, et la rend dans son champ', function (string $texte, string $erreur) {
        $p = ($this->questionPosee)();
        $journal = ($this->journal)();
        ($this->repondre)($p, ($this->echange)($this->palmiers), $texte)->assertRedirectToRoute('horaires.site', ['site' => $this->palmiers])
            ->assertSessionHasErrors(['reponse' => $erreur]);
        $page = $this->get($this->page)->assertOk()->assertSeeTextInOrder(['Votre réponse à NTanova', $erreur])->assertSee('aria-invalid="true"', false);
        if (trim($texte) !== '') {
            $page->assertSee('>'.e(trim($texte)).'</textarea>', false);
        }
        expect(($this->etat)($p))->toBe('precision_demandee/2')->and(($this->messages)($p))->toBe('ntanova/precision')->and(($this->journal)())->toBe($journal);
    })->with([
        'vide' => ['', 'Écrivez votre réponse : de 3 à 1 000 caractères.'],
        'espaces seuls' => ["   \n  ", 'Écrivez votre réponse : de 3 à 1 000 caractères.'],
        'deux caractères' => ['ok', 'Écrivez votre réponse : de 3 à 1 000 caractères.'],
        'deux caractères entourés d’espaces' => ['  é!  ', 'Écrivez votre réponse : de 3 à 1 000 caractères.'],
        '1 001 caractères' => [str_repeat('à', 1001), 'Votre réponse dépasse 1 000 caractères.'],
    ]);

    it('accepte trois caractères accentués, rien de moins', function () {
        $p = ($this->questionPosee)();
        ($this->repondre)($p, ($this->echange)($this->palmiers), ' Été ')->assertSessionHas('statut', IssueDeLaReponse::Repondue->libelle());
        expect(($this->super)("select body from prive.page_proposal_messages where proposal_id=?::uuid and kind='reponse'", [$p]))->toBe('Été');
    });

    // La limite de dix POST par minute vaut pour toutes les écritures d'un même compte : les substitutions sont réparties
    // en deux essais.
    it('refuse les jetons des autres actions, altérés, vides ou présentés sous un autre site', function () {
        ($this->ninaAccepte)();
        $jetonEnvoi = ($this->formulaire)($this->palmiers);
        $p = ($this->ninaPropose)();
        ($this->decider)($p, 1, 'preciser', $this->question);
        $jeton = ($this->echange)($this->palmiers);
        $jetonRetrait = ($this->confirmation)($this->palmiers, $p);
        $journal = ($this->journal)();
        $formulaire = 'Ce formulaire n’est plus valable : relisez la page avant de répondre.';
        ($this->repondre)($p, $jetonRetrait, 'Réponse substituée.')->assertSessionHasErrors(['echange' => $formulaire]);
        ($this->repondre)($p, $jetonEnvoi, 'Réponse substituée.')->assertSessionHasErrors(['echange' => $formulaire]);
        ($this->repondre)($p, ($this->alterer)($jeton), 'Réponse substituée.')->assertSessionHasErrors(['echange' => $formulaire]);
        ($this->repondre)($p, '', 'Réponse substituée.')->assertSessionHasErrors(['echange' => $formulaire]);
        $this->post("{$this->page}/retrait/{$p}", ['retrait' => $jeton])->assertSessionHasErrors(['retrait' => ReponseAuRetrait::Saisie->libelle()]);
        $this->post($this->page, ['horaires' => ['journee'], 'envoi' => $jeton])->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::ARelire->libelle()]);
        ($this->repondre)($p, $jeton, 'Réponse substituée.', $this->centre)->assertSessionHasErrors(['echange' => $formulaire]);
        expect(($this->etat)($p))->toBe('precision_demandee/2')->and(($this->messages)($p))->toBe('ntanova/precision')->and(($this->journal)())->toBe($journal);
    });

    it('ne dit rien d’une proposition hors du site, d’une urgence ou d’une autre rubrique, ni aux autres personnes', function () {
        $p = ($this->questionPosee)();
        $jeton = ($this->echange)($this->palmiers);
        // Une urgence et une autre rubrique de Nina sur ce site, en attente d'une réponse : jamais listées ni répondues.
        $autres = [];
        foreach ([['equipements', false, null], ['contact', true, 'Recette : urgence']] as [$rubrique, $urgent, $motif]) {
            $autres[] = $id = Str::uuid()->toString();
            ($this->super)("insert into prive.page_proposals(id,institution_id,institution_name,campus_id,campus_name,rubric,author_id,membership_id,base,proposed,is_urgent,urgent_reason,status)
                select ?::uuid,institution_id,institution_name,campus_id,campus_name,?::public.rubrique_vitrine,author_id,membership_id,'{}','{}',?::boolean,?,'envoyee' from prive.page_proposals where id=?::uuid", [$id, $rubrique, $urgent ? 'true' : 'false', $motif, $p]);
            ($this->decider)($id, 1, 'preciser', 'Recette : question hors horaires');
            ($this->repondre)($id, $jeton, 'Réponse substituée.')->assertSessionHasErrors(['echange']);
            expect(app(HorairesProposes::class)->repondre(auth()->user()->identite, new ReponseDeLEcole($this->palmiers, $id, 2, Str::uuid()->toString(), 'Réponse directe.')))
                ->toBe(IssueDeLaReponse::Introuvable);
        }
        $this->get($this->page)->assertDontSeeText('Recette : question hors horaires');
        $journal = ($this->journal)();
        $formulaire = 'Ce formulaire n’est plus valable : relisez la page avant de répondre.';

        // Le collègue avec le jeton de Nina ; un relais sans mandat ; un autre établissement ; le même identifiant sur un
        // autre site du mandat : rien ne part, rien n'est dit.
        ($this->changer)('rose');
        ($this->repondre)($p, $jeton, 'Réponse substituée.')->assertSessionHasErrors(['echange' => $formulaire]);
        foreach (['remi', 'paul'] as $qui) {
            ($this->changer)($qui);
            $this->get($this->page)->assertRedirectToRoute('horaires')->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::SansMandat->libelle()]);
            ($this->repondre)($p, $jeton, 'Réponse substituée.')->assertSessionHasErrors(['echange' => $formulaire]);
            expect(app(HorairesProposes::class)->repondre(auth()->user()->identite, new ReponseDeLEcole($this->palmiers, $p, 2, Str::uuid()->toString(), 'Réponse directe.')))
                ->toBe(IssueDeLaReponse::SansMandat);
        }
        ($this->changer)('theo');
        expect(app(HorairesProposes::class)->repondre(auth()->user()->identite, new ReponseDeLEcole($this->centre, $p, 2, Str::uuid()->toString(), 'Réponse directe.')))
            ->toBe(IssueDeLaReponse::Introuvable);
        $this->get("/compte/horaires/{$this->centre}")->assertDontSeeText([$this->question, 'Palmiers']);
        expect(($this->etat)($p))->toBe('precision_demandee/2')->and(($this->messages)($p))->toBe('ntanova/precision')->and(($this->journal)())->toBe($journal)
            ->and((int) ($this->super)("select count(*) from prive.page_proposals where id = any(?::uuid[]) and status='precision_demandee'", ['{'.implode(',', $autres).'}']))->toBe(2);
    });

    it('dit le motif du refus une seule fois, garde les échanges d’avant, et ne laisse plus répondre', function () {
        $p = ($this->questionPosee)();
        $jeton = ($this->echange)($this->palmiers);
        ($this->repondre)($p, ($this->echange)($this->palmiers), 'Le soir, de 17 h à 21 h.')->assertSessionHas('statut', IssueDeLaReponse::Repondue->libelle());
        ($this->decider)($p, 3, 'refuser', 'Recette : le site ferme à 19 h.');
        $page = $this->get($this->page)->assertOk()
            ->assertSeeTextInOrder(['Propositions précédentes', 'Le matin, Le soir · Non retenue', 'NTanova : « Recette : le site ferme à 19 h. »', 'Échanges avec NTanova (2)', $this->question, 'Le soir, de 17 h à 21 h.'])
            ->assertSeeText('Envoyer à NTanova')->assertDontSeeText('Votre réponse à NTanova');
        expect(substr_count((string) $page->getContent(), 'Recette : le site ferme à 19 h.'))->toBe(1);
        $journal = ($this->journal)();
        ($this->repondre)($p, $jeton, 'Trop tard ?')->assertSessionHasErrors(['echange' => IssueDeLaReponse::DejaTraitee->libelle()]);
        expect(($this->etat)($p))->toBe('refusee/4')->and(($this->journal)())->toBe($journal)->and(($this->messages)($p))->toBe('ntanova/precision,ecole/reponse,ntanova/refus');
    });

    it('ne répond plus à une proposition retirée entre l’affichage et l’envoi', function () {
        $p = ($this->questionPosee)();
        ($this->changer)('rose');
        $jetonRose = ($this->echange)($this->palmiers);
        ($this->changer)('nina');
        $this->post("{$this->page}/retrait/{$p}", ['retrait' => ($this->confirmation)($this->palmiers, $p)])->assertSessionHas('statut', ReponseAuRetrait::Retiree->libelle());
        ($this->changer)('rose');
        $journal = ($this->journal)();
        ($this->repondre)($p, $jetonRose, 'Réponse après le retrait.')->assertSessionHasErrors(['echange' => IssueDeLaReponse::DejaTraitee->libelle()])->assertSessionMissing('statut');
        expect(($this->etat)($p))->toBe('retiree/3')->and(($this->messages)($p))->toBe('ntanova/precision')->and(($this->journal)())->toBe($journal);
    });

    it('refuse la réponse après la perte du mandat ; un collègue encore mandaté répond toujours pour l’école', function () {
        $p = ($this->questionPosee)();
        $jeton = ($this->echange)($this->palmiers);
        $journal = ($this->journal)();
        ($this->mandat)(PileJetable::COMPTES['nina'], 'suspend');
        ($this->repondre)($p, $jeton, 'Réponse sans mandat.')->assertRedirectToRoute('horaires')
            ->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::SansMandat->libelle()])->assertSessionMissing('statut');
        ($this->super)("select public.revoke_school_membership((select m.id from public.school_memberships m where m.account_id=?::uuid and m.status='suspendu'),'Recette : retrait')", [PileJetable::COMPTES['nina']]);
        ($this->repondre)($p, $jeton, 'Réponse sans mandat.')->assertRedirectToRoute('horaires')->assertSessionMissing('statut');
        expect(($this->etat)($p))->toBe('precision_demandee/2')->and(($this->messages)($p))->toBe('ntanova/precision')->and(($this->journal)())->toBe($journal);

        ($this->changer)('rose');
        ($this->repondre)($p, ($this->echange)($this->palmiers), 'Réponse de la collègue.')->assertSessionHas('statut', IssueDeLaReponse::Repondue->libelle());
        expect(($this->etat)($p))->toBe('envoyee/3');
    });

    it('ne répond rien pour une session révoquée ni avant le second facteur', function () {
        $p = ($this->questionPosee)();
        $jeton = ($this->echange)($this->palmiers);
        app(Authentification::class)->deconnecter(new JetonDAcces(session('personne.acces')));
        ($this->repondre)($p, $jeton, 'Réponse après révocation.')->assertRedirectToRoute('connexion')->assertSessionMissing('personne');
        $this->post('/connexion', ['courriel' => 'ada@recette.invalid', 'mot_de_passe' => $this->comptes['ada']['motDePasse']])->assertRedirect();
        $this->get($this->page)->assertRedirectToRoute('connexion.code');
        ($this->repondre)($p, $jeton, 'Réponse avant le code.')->assertRedirectToRoute('connexion.code');
        expect(app(HorairesProposes::class)->repondre(auth()->user()->identite, new ReponseDeLEcole($this->palmiers, $p, 2, Str::uuid()->toString(), 'Réponse directe.')))
            ->toBe(IssueDeLaReponse::SessionFermee)
            ->and(($this->etat)($p))->toBe('precision_demandee/2')->and(($this->messages)($p))->toBe('ntanova/precision');
    });

    it('n’annonce jamais une réponse partie quand la base ne répond pas', function () {
        $p = ($this->questionPosee)();
        $jeton = ($this->echange)($this->palmiers);
        $reelle = app(HorairesProposes::class);
        app()->instance(HorairesProposes::class, new readonly class($reelle) implements HorairesProposes
        {
            public function __construct(private HorairesProposes $reelle) {}

            public function sites(Identite $identite): array
            {
                return $this->reelle->sites($identite);
            }

            public function duSite(Identite $identite, string $site): ?HorairesDUnSite
            {
                return $this->reelle->duSite($identite, $site);
            }

            public function proposer(Identite $identite, EnvoiDHoraires $envoi): ReponseAuxHoraires
            {
                return $this->reelle->proposer($identite, $envoi);
            }

            public function retirer(Identite $identite, RetraitDHoraires $retrait): ReponseAuRetrait
            {
                return $this->reelle->retirer($identite, $retrait);
            }

            public function repondre(Identite $identite, ReponseDeLEcole $reponse): IssueDeLaReponse
            {
                throw new ServiceDIdentiteIndisponible;
            }
        });
        ($this->repondre)($p, $jeton, 'Réponse pendant la panne.')->assertStatus(503)->assertDontSeeText(['envoyée', 'partie', 'arrivée'])->assertSessionMissing('statut');
        expect(($this->etat)($p))->toBe('precision_demandee/2')->and(($this->messages)($p))->toBe('ntanova/precision');
    });
});
