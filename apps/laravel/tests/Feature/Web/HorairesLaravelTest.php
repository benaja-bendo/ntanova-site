<?php

declare(strict_types=1);

use App\Infrastructure\Postgres\BaseComptes;
use App\Metier\Acces\Authentification;
use App\Metier\Acces\EnvoiDHoraires;
use App\Metier\Acces\HorairesDUnSite;
use App\Metier\Acces\HorairesProposes;
use App\Metier\Acces\Identite;
use App\Metier\Acces\JetonDAcces;
use App\Metier\Acces\ReponseAInvitation;
use App\Metier\Acces\ReponseAuxHoraires;
use App\Metier\Acces\ServiceDIdentiteIndisponible;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\PileJetable;

// Sans base : un visiteur n'atteint ni les sites, ni la page d'un site, ni l'envoi, et rien n'est appelé.
it('renvoie un visiteur vers la connexion, sans lire ni envoyer', function () {
    config(['ntanova.comptes.pilote' => 'laravel']);
    $site = PileJetable::SITES['palmiers'];
    $this->get('/compte/horaires')->assertRedirectToRoute('connexion');
    $this->get("/compte/horaires/{$site}")->assertRedirectToRoute('connexion');
    $this->post("/compte/horaires/{$site}", ['horaires' => ['matin'], 'envoi' => 'x'])->assertRedirectToRoute('connexion');
    $this->get('/compte/horaires/pas-un-site')->assertNotFound();
    Http::assertNothingSent();
});

/*
 * Sur la copie jetable de `postgres-laravel.sh essai-http` (lancée par `recette-laravel.mjs tester-portable`). Chaque essai
 * tourne dans une transaction annulée, ouverte par le superutilisateur de cette copie seulement : l'application y parle
 * sous le rôle web (`set local role ntanova_comptes`), avec ses seuls droits ; l'administration fictive (Ada au second
 * facteur) y joue entre deux requêtes ce qu'une autre personne changerait, puis la transaction rend la copie intacte.
 */
describe('sur la copie autonome', function () {
    beforeEach(function () {
        if (env('NTANOVA_RECETTE_AUTONOME') !== 'oui') {
            $this->markTestSkipped('Copie jetable absente.');
        }
        // Sur la copie, ces essais ne se sautent jamais en silence : sans le mot de passe d'`essai-http`, ils échouent.
        expect(env('NTANOVA_ESSAI_SUPER_MDP'))->toBeString('Lancer par : node outils/recette/recette-laravel.mjs tester-portable');
        expect(config('ntanova.comptes.port'))->toBe(56632);
        $this->pdo = new PDO('pgsql:host=127.0.0.1;port=56632;dbname=comptes_laravel;connect_timeout=3', 'postgres', env('NTANOVA_ESSAI_SUPER_MDP'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec("set lock_timeout = '3s'");
        $this->pdo->beginTransaction();
        $this->pdo->exec("insert into identite.sessions(empreinte,compte,facteur) values('essai-horaires-adm','".PileJetable::COMPTES['ada']."',(select f.id from identite.facteurs f where f.compte='".PileJetable::COMPTES['ada']."' order by f.nom limit 1))");
        $this->pdo->exec('set local role ntanova_comptes');
        (new ReflectionProperty(BaseComptes::class, 'base'))->setValue(app(BaseComptes::class), $this->pdo);
        expect($this->pdo->query('select current_user')->fetchColumn())->toBe('ntanova_comptes');

        // Hors du rôle web, dans la même transaction : l'administration ou un constat, puis retour au rôle web.
        $this->super = function (string $sql, array $valeurs = []): mixed {
            $this->pdo->exec('reset role');
            try {
                $this->pdo->exec("select set_config('ntanova.session','essai-horaires-adm',true)");
                $q = $this->pdo->prepare($sql);
                $q->execute($valeurs);

                return $q->fetchColumn();
            } finally {
                $this->pdo->exec('set local role ntanova_comptes');
            }
        };
        $this->profil = fn (string $site, string $horaires) => ($this->super)("select public.set_campus_profile(?::uuid,?::public.study_shift[],(select c.teaching_languages from public.campuses c where c.id=?::uuid),(current_timestamp at time zone 'Africa/Brazzaville')::date,'ecole')", [$site, $horaires, $site]);
        $this->mandat = fn (string $compte, string $geste) => ($this->super)("select public.{$geste}_school_membership((select m.id from public.school_memberships m where m.account_id=?::uuid and m.status='actif' limit 1),'Recette : horaires')", [$compte]);
        $this->propositions = fn (?string $site = null) => (int) ($this->super)('select count(*) from prive.page_proposals where campus_id=coalesce(?::uuid,campus_id)', [$site]);
        $this->journal = fn () => (int) ($this->super)('select count(*) from prive.journal_propositions');
        $this->publique = fn (string $site) => ($this->super)('select to_jsonb(x)::text from public.public_campuses x where x.id=?::uuid', [$site]);

        $fictifs = json_decode(file_get_contents('/tmp/ntanova-laravel-autonome/recette.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->comptes = array_column($fictifs['comptes'], null, 'cle');
        config(['ntanova.comptes.pilote' => 'laravel']);
        $this->connecter = function (string $nom): void {
            $this->post('/connexion', ['courriel' => $nom.'@recette.invalid', 'mot_de_passe' => $this->comptes[$nom]['motDePasse']])->assertRedirectToRoute('compte');
        };
        $this->changer = function (string $nom): void {
            $this->post('/deconnexion');
            ($this->connecter)($nom);
        };
        // Nina accepte l'invitation des Palmiers par le parcours des invitations : son mandat de site s'ouvre.
        $this->ninaAccepte = function (): void {
            ($this->connecter)('nina');
            $id = (string) ($this->super)("select id from prive.school_invitations where email='nina@recette.invalid' and campus_id=?::uuid", [PileJetable::SITES['palmiers']]);
            $this->post('/compte/invitations', ['invitation' => $id, 'decision' => 'accepter'])->assertSessionHas('statut', ReponseAInvitation::Acceptee->libelle());
        };
        // Le jeton du formulaire tel que la page l'a servi.
        $this->formulaire = function (string $site): string {
            $page = $this->get("/compte/horaires/{$site}")->assertOk()->getContent();
            expect(preg_match('/name="envoi" value="([^"]+)"/', (string) $page, $m))->toBe(1);

            return html_entity_decode($m[1]);
        };
        $this->palmiers = PileJetable::SITES['palmiers'];
        $this->centre = PileJetable::SITES['centre'];
        $this->mpita = PileJetable::SITES['mpita'];
    });

    afterEach(function () {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    });

    it('mène Nina de l’invitation acceptée à son site, valeur vide comprise, sans rien changer par GET', function () {
        ($this->ninaAccepte)();
        $this->get('/compte/acces')->assertSee(route('horaires'))->assertSeeText('Proposer un changement d’horaires');
        $this->get('/compte/horaires')->assertOk()
            ->assertSeeText('[Exemple] École des Palmiers · exemple-ecole-des-palmiers')->assertSee(route('horaires.site', ['site' => $this->palmiers]))
            ->assertDontSeeText(['Manguiers', 'Centre', 'Mpita', 'Groupe scolaire']);
        $this->get("/compte/horaires/{$this->palmiers}")->assertOk()
            ->assertSeeText(['[Exemple] École des Palmiers', 'En vigueur sur la fiche', 'Non renseignés', 'Horaires proposés', 'Le matin', 'L’après-midi', 'Toute la journée', 'Le soir', 'NTanova relit votre proposition'])
            ->assertDontSee('checked')->assertSee('name="envoi"', false);
        expect(($this->propositions)())->toBe(0)->and(($this->journal)())->toBe(0);
    });

    it('enregistre la proposition exacte, relue en base, et la retrouve après actualisation et reconnexion', function () {
        ($this->ninaAccepte)();
        $avant = ($this->publique)($this->palmiers);
        $jeton = ($this->formulaire)($this->palmiers);
        // Ce que le navigateur ajoute ne compte pas : le compte, le mandat, le site et la base viennent de la session et du jeton.
        $this->post("/compte/horaires/{$this->palmiers}", ['horaires' => ['soir', 'matin'], 'envoi' => $jeton, 'compte' => PileJetable::COMPTES['rose'],
            'role' => 'responsable', 'site' => $this->centre, 'base' => '{"shifts":["journee"]}', 'membership_id' => Str::uuid()->toString()])
            ->assertRedirectToRoute('horaires.site', ['site' => $this->palmiers])->assertSessionHas('statut', ReponseAuxHoraires::Envoyee->libelle());

        $proposition = json_decode((string) ($this->super)("select to_jsonb(p) - 'submitted_at' - 'status_changed_at' - 'id' from prive.page_proposals p"), true);
        $mandat = ($this->super)('select id from public.school_memberships where account_id=?::uuid', [PileJetable::COMPTES['nina']]);
        expect($proposition)->toMatchArray([
            'author_id' => PileJetable::COMPTES['nina'], 'membership_id' => $mandat, 'campus_id' => $this->palmiers,
            'institution_id' => PileJetable::ECOLES['palmiers'], 'rubric' => 'horaires', 'status' => 'envoyee',
            'base' => ['shifts' => [], 'source' => null, 'declared_on' => null], 'proposed' => ['shifts' => ['matin', 'soir']],
            'is_urgent' => false, 'batch_id' => null, 'row_version' => 1,
        ])->and(($this->journal)())->toBe(1)
            ->and(($this->super)("select action||'/'||actor||'/'||to_status from prive.journal_propositions"))->toBe('proposition_envoyee/'.PileJetable::COMPTES['nina'].'/envoyee')
            ->and(($this->publique)($this->palmiers))->toBe($avant);

        $etat = fn () => $this->get("/compte/horaires/{$this->palmiers}")->assertOk()
            ->assertSeeText(['Votre proposition envoyée', 'Le matin, Le soir', 'Chez NTanova · rien à faire', 'Non renseignés'])
            ->assertDontSee('name="envoi"', false);
        $etat()->assertSeeText(ReponseAuxHoraires::Envoyee->libelle());
        $etat()->assertDontSeeText(ReponseAuxHoraires::Envoyee->libelle());
        ($this->changer)('nina');
        $etat();
        expect(($this->propositions)())->toBe(1);
    });

    it('rejoue le double clic et la réponse perdue sans doublon, et refuse un autre contenu sous le même envoi', function () {
        ($this->ninaAccepte)();
        $jeton = ($this->formulaire)($this->palmiers);
        $envoi = ['horaires' => ['journee'], 'envoi' => $jeton];
        $this->post("/compte/horaires/{$this->palmiers}", $envoi)->assertSessionHas('statut', ReponseAuxHoraires::Envoyee->libelle());
        $this->post("/compte/horaires/{$this->palmiers}", $envoi)->assertRedirectToRoute('horaires.site', ['site' => $this->palmiers])
            ->assertSessionHas('statut', ReponseAuxHoraires::Rejouee->libelle());
        $this->post("/compte/horaires/{$this->palmiers}", ['horaires' => ['soir'], 'envoi' => $jeton])
            ->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::ConflitDEnvoi->libelle()]);
        expect(($this->propositions)())->toBe(1)->and(($this->journal)())->toBe(1)
            ->and(($this->super)("select proposed->>'shifts' from prive.page_proposals"))->toBe('["journee"]');
    });

    it('n’ouvre pas un second envoi tant qu’une proposition attend, onglets distincts et collègue compris', function () {
        ($this->ninaAccepte)();
        $onglet1 = ($this->formulaire)($this->palmiers);
        $onglet2 = ($this->formulaire)($this->palmiers);
        expect($onglet1)->not->toBe($onglet2);
        $this->post("/compte/horaires/{$this->palmiers}", ['horaires' => ['matin'], 'envoi' => $onglet1])->assertSessionHas('statut', ReponseAuxHoraires::Envoyee->libelle());
        $this->post("/compte/horaires/{$this->palmiers}", ['horaires' => ['soir'], 'envoi' => $onglet2])
            ->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::DejaEnAttente->libelle()]);
        // Rose, responsable du même site, voit qu'une proposition attend, sans savoir qui l'a envoyée.
        ($this->changer)('rose');
        $this->get("/compte/horaires/{$this->palmiers}")->assertOk()
            ->assertSeeText(['Proposition envoyée par votre établissement', 'Le matin'])
            ->assertDontSeeText(['Nina', 'nina@', 'Votre proposition envoyée'])->assertDontSee('name="envoi"', false);
        expect(($this->propositions)())->toBe(1)->and(($this->journal)())->toBe(1);
    });

    it('propose seulement les sites du mandat d’établissement, au choix explicite', function () {
        ($this->connecter)('paul');
        $this->get('/compte/horaires')->assertOk()
            ->assertSeeText(['[Exemple] Lycée les Manguiers · Centre', '[Exemple] Lycée les Manguiers · Mpita'])
            ->assertDontSeeText(['Palmiers', 'Groupe scolaire', 'Campus du quartier']);
        $this->post("/compte/horaires/{$this->mpita}", ['horaires' => ['apres_midi'], 'envoi' => ($this->formulaire)($this->mpita)])
            ->assertSessionHas('statut', ReponseAuxHoraires::Envoyee->libelle());
        expect(($this->propositions)($this->mpita))->toBe(1)->and(($this->propositions)($this->centre))->toBe(0);
    });

    it('ne montre ni la fiche ni la proposition d’autrui hors mandat, et refuse un jeton substitué', function () {
        ($this->ninaAccepte)();
        $this->post("/compte/horaires/{$this->palmiers}", ['horaires' => ['matin'], 'envoi' => ($this->formulaire)($this->palmiers)]);
        $refus = ['horaires' => ReponseAuxHoraires::SansMandat->libelle()];
        // Un relais sans mandat, un autre site de la même école, un autre établissement, un site inconnu : la même réponse.
        foreach ([['remi', $this->palmiers], ['theo', $this->mpita], ['nina', $this->centre], ['theo', Str::uuid()->toString()]] as [$qui, $site]) {
            ($this->changer)($qui);
            $this->get("/compte/horaires/{$site}")->assertRedirectToRoute('horaires')->assertSessionHasErrors($refus);
            $this->get('/compte/horaires')->assertSeeText(ReponseAuxHoraires::SansMandat->libelle())
                ->assertDontSeeText(['Le matin', 'Votre proposition', 'Proposition envoyée', 'Non renseignés']);
        }
        // Un jeton de Théo pour le Centre, présenté pour Mpita ; un jeton de Paul, présenté par Théo : rien ne part.
        $jetonTheo = ($this->formulaire)($this->centre);
        $this->post("/compte/horaires/{$this->mpita}", ['horaires' => ['soir'], 'envoi' => $jetonTheo])->assertRedirectToRoute('horaires.site', ['site' => $this->mpita]);
        $this->post("/compte/horaires/{$this->centre}", ['horaires' => ['soir'], 'envoi' => $jetonTheo.'x'])
            ->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::ARelire->libelle()]);
        ($this->changer)('paul');
        $jetonPaul = ($this->formulaire)($this->centre);
        ($this->changer)('theo');
        $this->post("/compte/horaires/{$this->centre}", ['horaires' => ['soir'], 'envoi' => $jetonPaul])
            ->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::ARelire->libelle()]);
        expect(($this->propositions)())->toBe(1)->and(($this->journal)())->toBe(1);
    });

    it('arrête une saisie invalide ou inchangée avant tout envoi', function (array $formulaire, string $champ, string $message) {
        ($this->connecter)('paul');
        ($this->profil)($this->mpita, '{matin}');
        $jeton = ($this->formulaire)($this->mpita);
        $this->get("/compte/horaires/{$this->mpita}")->assertSeeText(['En vigueur sur la fiche', 'Le matin', 'Dits par l’école le']);
        $this->post("/compte/horaires/{$this->mpita}", $formulaire + ['envoi' => $jeton])->assertRedirectToRoute('horaires.site', ['site' => $this->mpita])
            ->assertSessionHasErrors([$champ => $message]);
        expect(($this->propositions)())->toBe(0)->and(($this->journal)())->toBe(0);
    })->with([
        'aucun choix' => [['horaires' => []], 'horaires', 'Choisissez au moins un horaire.'],
        'horaire inconnu' => [['horaires' => ['nuit']], 'horaires.0', 'Un horaire proposé n’est pas connu.'],
        'deux fois le même' => [['horaires' => ['soir', 'soir']], 'horaires.1', 'Un horaire proposé n’est pas connu.'],
        'inchangé' => [['horaires' => ['matin']], 'horaires', 'Rien ne change : ces horaires sont déjà enregistrés dans le catalogue.'],
        'jeton altéré' => [['horaires' => ['soir'], 'envoi' => 'eyJpdiI6ImFiYyJ9'], 'horaires', ReponseAuxHoraires::ARelire->libelle()],
    ]);

    it('n’écrase pas un changement intervenu entre la lecture et l’envoi', function () {
        ($this->connecter)('paul');
        $jeton = ($this->formulaire)($this->mpita);
        ($this->profil)($this->mpita, '{soir}');
        $this->post("/compte/horaires/{$this->mpita}", ['horaires' => ['matin'], 'envoi' => $jeton])
            ->assertRedirectToRoute('horaires.site', ['site' => $this->mpita])->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::ARelire->libelle()]);
        expect(($this->propositions)())->toBe(0);
        // La page relue montre la nouvelle valeur et garde le choix ; un nouvel envoi part sur la base à jour.
        $page = $this->get("/compte/horaires/{$this->mpita}")->assertSeeText(['Le soir', ReponseAuxHoraires::ARelire->libelle()]);
        expect($page->getContent())->toMatch('/value="matin" checked/');
        $this->post("/compte/horaires/{$this->mpita}", ['horaires' => ['matin'], 'envoi' => ($this->formulaire)($this->mpita)])
            ->assertSessionHas('statut', ReponseAuxHoraires::Envoyee->libelle());
        expect(($this->super)("select base->>'shifts' from prive.page_proposals"))->toBe('["soir"]')
            ->and(($this->super)('select shifts::text from public.campuses where id=?::uuid', [$this->mpita]))->toBe('{soir}');
    });

    it('refuse un mandat suspendu après l’affichage', function () {
        ($this->connecter)('theo');
        $jeton = ($this->formulaire)($this->centre);
        ($this->mandat)(PileJetable::COMPTES['theo'], 'suspend');
        $this->post("/compte/horaires/{$this->centre}", ['horaires' => ['soir'], 'envoi' => $jeton])
            ->assertRedirectToRoute('horaires')->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::SansMandat->libelle()]);
        $this->get("/compte/horaires/{$this->centre}")->assertRedirectToRoute('horaires');
        $this->get('/compte/horaires')->assertSeeText('Aucun site à corriger')->assertDontSeeText('Centre');
        $this->get('/compte/acces')->assertSeeText('(suspendu)')->assertDontSeeText('Proposer un changement d’horaires');
        expect(($this->propositions)())->toBe(0);
    });

    it('ne rend plus la proposition au rejeu après le retrait du mandat qui l’a envoyée', function () {
        ($this->connecter)('paul');
        $envoi = ['horaires' => ['soir'], 'envoi' => ($this->formulaire)($this->centre)];
        $this->post("/compte/horaires/{$this->centre}", $envoi)->assertSessionHas('statut', ReponseAuxHoraires::Envoyee->libelle());
        ($this->mandat)(PileJetable::COMPTES['paul'], 'revoke');
        $journal = ($this->journal)();
        $this->post("/compte/horaires/{$this->centre}", $envoi)
            ->assertRedirectToRoute('horaires')->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::SansMandat->libelle()])
            ->assertSessionMissing('statut');
        $this->get("/compte/horaires/{$this->centre}")->assertRedirectToRoute('horaires');
        expect(($this->propositions)())->toBe(1)->and(($this->journal)())->toBe($journal);
    });

    it('n’ouvre pas de formulaire quand NTanova suspend les corrections, et refuse un envoi préparé avant', function () {
        ($this->connecter)('paul');
        $jeton = ($this->formulaire)($this->mpita);
        ($this->super)("select public.set_page_proposals_open(false,'Recette : pause')");
        $this->get("/compte/horaires/{$this->mpita}")->assertSeeText('NTanova a suspendu les nouvelles corrections')->assertDontSee('name="envoi"', false);
        $this->post("/compte/horaires/{$this->mpita}", ['horaires' => ['soir'], 'envoi' => $jeton])
            ->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::Suspendu->libelle()]);
        expect(($this->propositions)())->toBe(0);
    });

    it('n’envoie rien pour une session révoquée ni avant le second facteur', function () {
        ($this->connecter)('paul');
        $jeton = ($this->formulaire)($this->mpita);
        app(Authentification::class)->deconnecter(new JetonDAcces(session('personne.acces')));
        $this->post("/compte/horaires/{$this->mpita}", ['horaires' => ['soir'], 'envoi' => $jeton])->assertRedirectToRoute('connexion')->assertSessionMissing('personne');
        // Laravel renvoie ensuite vers la page précédente d'un POST refusé (`redirect()->guest`), pas forcément Mon compte.
        $this->post('/connexion', ['courriel' => 'ada@recette.invalid', 'mot_de_passe' => $this->comptes['ada']['motDePasse']])->assertRedirect();
        $this->get('/compte/horaires')->assertRedirectToRoute('connexion.code');
        $this->get("/compte/horaires/{$this->mpita}")->assertRedirectToRoute('connexion.code');
        $this->post("/compte/horaires/{$this->mpita}", ['horaires' => ['soir'], 'envoi' => $jeton])->assertRedirectToRoute('connexion.code');
        // Même appelée directement, la base refuse la session d'Ada tant que le code n'est pas saisi.
        $ada = auth()->user()->identite;
        expect(app(HorairesProposes::class)->proposer($ada, new EnvoiDHoraires(Str::uuid()->toString(), $this->mpita, [], [])))->toBe(ReponseAuxHoraires::SessionFermee)
            ->and(($this->propositions)())->toBe(0);
    });

    it('n’annonce jamais un succès quand la base ne répond pas', function () {
        ($this->connecter)('paul');
        $jeton = ($this->formulaire)($this->mpita);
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
                throw new ServiceDIdentiteIndisponible;
            }
        });
        $this->post("/compte/horaires/{$this->mpita}", ['horaires' => ['soir'], 'envoi' => $jeton])->assertStatus(503)
            ->assertDontSeeText(['envoyée', 'arrivée'])->assertSessionMissing('statut');
        expect(($this->propositions)())->toBe(0);
    });
});
