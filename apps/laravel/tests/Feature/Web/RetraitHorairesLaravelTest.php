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

// Sans base : un visiteur n'atteint ni la confirmation ni le retrait, et rien n'est appelé.
it('renvoie un visiteur vers la connexion, sans confirmer ni retirer', function () {
    config(['ntanova.comptes.pilote' => 'laravel']);
    $adresse = '/compte/horaires/'.PileJetable::SITES['palmiers'].'/retrait/'.Str::uuid()->toString();
    $this->get($adresse)->assertRedirectToRoute('connexion');
    $this->post($adresse, ['retrait' => 'x'])->assertRedirectToRoute('connexion');
    $this->get('/compte/horaires/'.PileJetable::SITES['palmiers'].'/retrait/pas-une-proposition')->assertNotFound();
    Http::assertNothingSent();
});

// Sur la copie jetable de `postgres-laravel.sh essai-http`, chaque essai dans sa transaction annulée : voir CopieDesPropositions.
describe('sur la copie autonome', function () {
    beforeEach(function () {
        CopieDesPropositions::preparer($this);
        // Nina envoie une proposition depuis la page du site, comme dans le parcours : elle est à elle, ouverte, version 1.
        $this->ninaPropose = function (array $horaires = ['matin', 'soir']): string {
            $this->post("/compte/horaires/{$this->palmiers}", ['horaires' => $horaires, 'envoi' => ($this->formulaire)($this->palmiers)])
                ->assertSessionHas('statut', ReponseAuxHoraires::Envoyee->libelle());

            return (string) ($this->ouverte)($this->palmiers);
        };
        $this->retirer = fn (string $proposition, string $jeton, ?string $site = null) => $this->post('/compte/horaires/'.($site ?? $this->palmiers)."/retrait/{$proposition}", ['retrait' => $jeton]);
    });
    afterEach(fn () => CopieDesPropositions::annuler($this));

    it('confirme sans rien écrire, puis retire pour de bon : « Retirée », un événement, et un nouvel envoi possible', function () {
        ($this->ninaAccepte)();
        $avant = ($this->publique)($this->palmiers);
        $p = ($this->ninaPropose)();
        $this->get("/compte/horaires/{$this->palmiers}")
            ->assertSeeText(['Votre proposition envoyée', 'Retirer ma proposition', 'retirez-la puis envoyez-en une nouvelle'])
            ->assertSee(route('horaires.retrait', ['site' => $this->palmiers, 'proposition' => $p]));
        $this->get("/compte/horaires/{$this->palmiers}/retrait/{$p}")->assertOk()
            ->assertSeeText(['Retirer ma proposition', '[Exemple] École des Palmiers', 'exemple-ecole-des-palmiers', 'En vigueur sur la fiche',
                'Non renseignés', 'Le matin, Le soir', 'Chez NTanova · rien à faire', 'Oui, retirer', 'Garder ma proposition'])
            ->assertSee(route('horaires.site', ['site' => $this->palmiers]));
        // Annuler, c'est revenir à la page : la proposition attend toujours, rien n'est écrit.
        expect(($this->etat)($p))->toBe('envoyee/1')->and(($this->journal)())->toBe(1);

        $this->post("/compte/horaires/{$this->palmiers}/retrait/{$p}", ['retrait' => ($this->confirmation)($this->palmiers, $p), 'version' => 9, 'compte' => PileJetable::COMPTES['rose']])
            ->assertRedirectToRoute('horaires.site', ['site' => $this->palmiers])->assertSessionHas('statut', ReponseAuRetrait::Retiree->libelle());
        expect(($this->etat)($p))->toBe('retiree/2')->and(($this->journal)())->toBe(2)
            ->and(($this->super)("select action||'/'||actor||'/'||from_status||'/'||to_status from prive.journal_propositions where proposal_id=?::uuid order by id desc limit 1", [$p]))
            ->toBe('proposition_etat/'.PileJetable::COMPTES['nina'].'/envoyee/retiree')
            ->and(($this->publique)($this->palmiers))->toBe($avant);

        $this->get("/compte/horaires/{$this->palmiers}")->assertOk()
            ->assertSeeText([ReponseAuRetrait::Retiree->libelle(), 'En vigueur sur la fiche', 'Non renseignés', 'Propositions précédentes', 'Le matin, Le soir · Retirée', 'Envoyer à NTanova'])
            ->assertDontSeeText(['Votre proposition envoyée', 'Retirer ma proposition']);
        $nouvelle = ($this->ninaPropose)(['journee']);
        expect($nouvelle)->not->toBe($p)->and(($this->propositions)($this->palmiers))->toBe(2)->and(($this->etat)($p))->toBe('retiree/2');
    });

    it('ne crée aucun événement au double clic, et ni l’ancien envoi ni l’ancien retrait ne touchent la nouvelle proposition', function () {
        ($this->ninaAccepte)();
        $envoi = ['horaires' => ['matin'], 'envoi' => ($this->formulaire)($this->palmiers)];
        $this->post("/compte/horaires/{$this->palmiers}", $envoi);
        $p = (string) ($this->ouverte)($this->palmiers);
        $jeton = ($this->confirmation)($this->palmiers, $p);
        ($this->retirer)($p, $jeton)->assertSessionHas('statut', ReponseAuRetrait::Retiree->libelle());
        ($this->retirer)($p, $jeton)->assertSessionHas('statut', ReponseAuRetrait::Retiree->libelle());
        expect(($this->journal)())->toBe(2)->and(($this->etat)($p))->toBe('retiree/2');

        // L'ancien formulaire d'envoi, rejoué : rien n'est rouvert ni écrit.
        $this->post("/compte/horaires/{$this->palmiers}", $envoi)->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::EnvoiClos->libelle()]);
        expect(($this->propositions)())->toBe(1)->and(($this->journal)())->toBe(2);

        $nouvelle = ($this->ninaPropose)(['soir']);
        ($this->retirer)($p, $jeton)->assertSessionHas('statut', ReponseAuRetrait::Retiree->libelle());
        // L'ancien jeton présenté pour la nouvelle proposition : il est lié à l'identifiant exact, rien ne part.
        ($this->retirer)($nouvelle, $jeton)->assertSessionHasErrors(['retrait' => ReponseAuRetrait::Saisie->libelle()]);
        expect(($this->etat)($nouvelle))->toBe('envoyee/1')->and(($this->journal)())->toBe(3);
    });

    it('laisse au collègue la lecture, sans auteur ni retrait, et ne dit rien aux autres', function () {
        ($this->ninaAccepte)();
        $p = ($this->ninaPropose)();
        $jetonNina = ($this->confirmation)($this->palmiers, $p);
        ($this->changer)('rose');
        $this->get("/compte/horaires/{$this->palmiers}")->assertOk()
            ->assertSeeText(['Proposition envoyée par votre établissement', 'Le matin, Le soir'])
            ->assertDontSeeText(['Retirer ma proposition', 'Nina'])->assertDontSee('/retrait/', false);
        $this->get("/compte/horaires/{$this->palmiers}/retrait/{$p}")->assertRedirectToRoute('horaires.site', ['site' => $this->palmiers])
            ->assertSessionHasErrors(['retrait' => ReponseAuRetrait::Introuvable->libelle()]);
        ($this->retirer)($p, $jetonNina)->assertSessionHasErrors(['retrait' => ReponseAuRetrait::Saisie->libelle()]);

        // Un relais sans mandat ; un autre établissement ; le même identifiant présenté sur un autre site.
        foreach ([['remi', $this->palmiers], ['paul', $this->palmiers]] as [$qui, $site]) {
            ($this->changer)($qui);
            $this->get("/compte/horaires/{$site}/retrait/{$p}")->assertRedirectToRoute('horaires')
                ->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::SansMandat->libelle()]);
        }
        ($this->changer)('theo');
        $this->get("/compte/horaires/{$this->centre}/retrait/{$p}")->assertRedirectToRoute('horaires.site', ['site' => $this->centre])
            ->assertSessionHasErrors(['retrait' => ReponseAuRetrait::Introuvable->libelle()]);
        $this->get("/compte/horaires/{$this->centre}")->assertDontSeeText(['Le matin, Le soir', 'Palmiers']);
        expect(($this->etat)($p))->toBe('envoyee/1')->and(($this->journal)())->toBe(1);
    });

    it('fait relire une proposition changée, puis la retire à sa nouvelle version, question de NTanova comprise', function () {
        ($this->ninaAccepte)();
        $p = ($this->ninaPropose)();
        $jeton = ($this->confirmation)($this->palmiers, $p);
        ($this->decider)($p, 1, 'preciser');
        ($this->retirer)($p, $jeton)->assertRedirectToRoute('horaires.site', ['site' => $this->palmiers])
            ->assertSessionHasErrors(['retrait' => ReponseAuRetrait::ARelire->libelle()]);
        expect(($this->etat)($p))->toBe('precision_demandee/2');
        $this->get("/compte/horaires/{$this->palmiers}")->assertSeeText(['À reprendre · NTanova a une question', 'Retirer ma proposition']);
        ($this->retirer)($p, ($this->confirmation)($this->palmiers, $p))->assertSessionHas('statut', ReponseAuRetrait::Retiree->libelle());
        expect(($this->etat)($p))->toBe('retiree/3');
    });

    it('ne retire plus une proposition déjà tranchée par NTanova', function () {
        ($this->ninaAccepte)();
        $p = ($this->ninaPropose)();
        $jeton = ($this->confirmation)($this->palmiers, $p);
        ($this->decider)($p, 1, 'refuser');
        $journal = ($this->journal)();
        ($this->retirer)($p, $jeton)->assertSessionHasErrors(['retrait' => ReponseAuRetrait::DejaTraitee->libelle()]);
        $this->get("/compte/horaires/{$this->palmiers}/retrait/{$p}")->assertSessionHasErrors(['retrait' => ReponseAuRetrait::Introuvable->libelle()]);
        $this->get("/compte/horaires/{$this->palmiers}")->assertSeeText(['Non retenue', 'Envoyer à NTanova'])->assertDontSeeText('Retirer ma proposition');
        expect(($this->etat)($p))->toBe('refusee/2')->and(($this->journal)())->toBe($journal);
    });

    it('refuse le retrait après la perte du mandat, même rejoué après un retrait réussi', function () {
        ($this->ninaAccepte)();
        $p = ($this->ninaPropose)();
        $jeton = ($this->confirmation)($this->palmiers, $p);
        ($this->mandat)(PileJetable::COMPTES['nina'], 'suspend');
        ($this->retirer)($p, $jeton)->assertRedirectToRoute('horaires')->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::SansMandat->libelle()]);
        expect(($this->etat)($p))->toBe('envoyee/1');

        // Paul retire sa proposition du Centre, perd son mandat, puis rejoue le même retrait : pas de faux succès.
        ($this->changer)('paul');
        $this->post("/compte/horaires/{$this->centre}", ['horaires' => ['soir'], 'envoi' => ($this->formulaire)($this->centre)]);
        $q = (string) ($this->ouverte)($this->centre);
        $jetonPaul = ($this->confirmation)($this->centre, $q);
        ($this->retirer)($q, $jetonPaul, $this->centre)->assertSessionHas('statut', ReponseAuRetrait::Retiree->libelle());
        ($this->mandat)(PileJetable::COMPTES['paul'], 'revoke');
        $journal = ($this->journal)();
        ($this->retirer)($q, $jetonPaul, $this->centre)->assertRedirectToRoute('horaires')
            ->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::SansMandat->libelle()])->assertSessionMissing('statut');
        expect(($this->journal)())->toBe($journal);
    });

    it('ne retire rien pour une session révoquée ni avant le second facteur', function () {
        ($this->ninaAccepte)();
        $p = ($this->ninaPropose)();
        $jeton = ($this->confirmation)($this->palmiers, $p);
        app(Authentification::class)->deconnecter(new JetonDAcces(session('personne.acces')));
        ($this->retirer)($p, $jeton)->assertRedirectToRoute('connexion')->assertSessionMissing('personne');
        $this->post('/connexion', ['courriel' => 'ada@recette.invalid', 'mot_de_passe' => $this->comptes['ada']['motDePasse']])->assertRedirect();
        $this->get("/compte/horaires/{$this->palmiers}/retrait/{$p}")->assertRedirectToRoute('connexion.code');
        ($this->retirer)($p, $jeton)->assertRedirectToRoute('connexion.code');
        $ada = auth()->user()->identite;
        expect(app(HorairesProposes::class)->retirer($ada, new RetraitDHoraires($this->palmiers, $p, 1)))->toBe(ReponseAuRetrait::SessionFermee)
            ->and(($this->etat)($p))->toBe('envoyee/1');
    });

    it('refuse tout jeton substitué : d’envoi, altéré, ou présenté pour une urgence ou une autre rubrique', function () {
        ($this->ninaAccepte)();
        $jetonEnvoi = ($this->formulaire)($this->palmiers);
        $p = ($this->ninaPropose)();
        $jetonRetrait = ($this->confirmation)($this->palmiers, $p);
        // Une urgence et une autre rubrique de Nina sur ce site, écrites par la maintenance : jamais proposées au retrait.
        $autres = [];
        foreach ([['equipements', false, null], ['contact', true, 'Recette : urgence']] as [$rubrique, $urgent, $motif]) {
            $autres[] = $id = Str::uuid()->toString();
            ($this->super)("insert into prive.page_proposals(id,institution_id,institution_name,campus_id,campus_name,rubric,author_id,membership_id,base,proposed,is_urgent,urgent_reason,status)
                select ?::uuid,institution_id,institution_name,campus_id,campus_name,?::public.rubrique_vitrine,author_id,membership_id,'{}','{}',?::boolean,?,'envoyee' from prive.page_proposals where id=?::uuid", [$id, $rubrique, $urgent ? 'true' : 'false', $motif, $p]);
            $this->get("/compte/horaires/{$this->palmiers}/retrait/{$id}")->assertSessionHasErrors(['retrait' => ReponseAuRetrait::Introuvable->libelle()]);
            ($this->retirer)($id, $jetonRetrait)->assertSessionHasErrors(['retrait' => ReponseAuRetrait::Saisie->libelle()]);
        }
        $journal = ($this->journal)();
        // Le jeton d'envoi présenté au retrait, le jeton de retrait présenté à l'envoi, un jeton altéré : rien ne part.
        ($this->retirer)($p, $jetonEnvoi)->assertSessionHasErrors(['retrait' => ReponseAuRetrait::Saisie->libelle()]);
        $this->post("/compte/horaires/{$this->palmiers}", ['horaires' => ['journee'], 'envoi' => $jetonRetrait])
            ->assertSessionHasErrors(['horaires' => ReponseAuxHoraires::ARelire->libelle()]);
        ($this->retirer)($p, ($this->alterer)($jetonRetrait))->assertSessionHasErrors(['retrait' => ReponseAuRetrait::Saisie->libelle()]);
        ($this->retirer)($p, '')->assertSessionHasErrors(['retrait' => ReponseAuRetrait::Saisie->libelle()]);
        expect(($this->etat)($p))->toBe('envoyee/1')->and(($this->journal)())->toBe($journal)
            ->and((int) ($this->super)("select count(*) from prive.page_proposals where id = any(?::uuid[]) and status='envoyee'", ['{'.implode(',', $autres).'}']))->toBe(2);
    });

    it('n’annonce jamais un retrait quand la base ne répond pas', function () {
        ($this->ninaAccepte)();
        $p = ($this->ninaPropose)();
        $jeton = ($this->confirmation)($this->palmiers, $p);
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
                throw new ServiceDIdentiteIndisponible;
            }

            public function repondre(Identite $identite, ReponseDeLEcole $reponse): IssueDeLaReponse
            {
                return $this->reelle->repondre($identite, $reponse);
            }
        });
        ($this->retirer)($p, $jeton)->assertStatus(503)->assertDontSeeText(['retirée', 'Retirée'])->assertSessionMissing('statut');
        expect(($this->etat)($p))->toBe('envoyee/1');
    });
});
