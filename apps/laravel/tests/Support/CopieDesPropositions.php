<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Infrastructure\Postgres\BaseComptes;
use App\Metier\Acces\ReponseAInvitation;
use PDO;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Les essais HTTP des propositions de page sur la copie jetable de `postgres-laravel.sh essai-http` (lancée par
 * `recette-laravel.mjs tester-portable`, seule à recevoir le mot de passe du superutilisateur de cette copie).
 *
 * Chaque essai tourne dans une transaction annulée ouverte par ce superutilisateur : l'application y parle sous le rôle
 * web (`set local role ntanova_comptes`), avec ses seuls droits ; l'administration fictive (Ada au second facteur) y joue
 * entre deux requêtes ce qu'une autre personne changerait (mandat, fiche, décision), puis la transaction rend la copie
 * intacte. Hors de la copie, les essais se sautent ; sur la copie sans ce mot de passe, ils échouent.
 */
final class CopieDesPropositions
{
    public static function preparer(TestCase $t): void
    {
        if (env('NTANOVA_RECETTE_AUTONOME') !== 'oui') {
            $t->markTestSkipped('Copie jetable absente.');
        }
        expect(env('NTANOVA_ESSAI_SUPER_MDP'))->toBeString('Lancer par : node outils/recette/recette-laravel.mjs tester-portable');
        expect(config('ntanova.comptes.port'))->toBe(56632);
        $pdo = new PDO('pgsql:host=127.0.0.1;port=56632;dbname=comptes_laravel;connect_timeout=3', 'postgres', env('NTANOVA_ESSAI_SUPER_MDP'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("set lock_timeout = '3s'");
        $pdo->beginTransaction();
        $ada = PileJetable::COMPTES['ada'];
        $pdo->exec("insert into identite.sessions(empreinte,compte,facteur) values('essai-horaires-adm','{$ada}',(select f.id from identite.facteurs f where f.compte='{$ada}' order by f.nom limit 1))");
        $pdo->exec('set local role ntanova_comptes');
        (new ReflectionProperty(BaseComptes::class, 'base'))->setValue(app(BaseComptes::class), $pdo);
        expect($pdo->query('select current_user')->fetchColumn())->toBe('ntanova_comptes');
        $t->pdo = $pdo;

        // Hors du rôle web, dans la même transaction : l'administration ou un constat, puis retour au rôle web.
        $t->super = function (string $sql, array $valeurs = []) use ($pdo): mixed {
            $pdo->exec('reset role');
            try {
                $pdo->exec("select set_config('ntanova.session','essai-horaires-adm',true)");
                $q = $pdo->prepare($sql);
                $q->execute($valeurs);

                return $q->columnCount() > 0 ? $q->fetchColumn() : null;
            } finally {
                $pdo->exec('set local role ntanova_comptes');
            }
        };
        $t->profil = fn (string $site, string $horaires) => ($t->super)("select public.set_campus_profile(?::uuid,?::public.study_shift[],(select c.teaching_languages from public.campuses c where c.id=?::uuid),(current_timestamp at time zone 'Africa/Brazzaville')::date,'ecole')", [$site, $horaires, $site]);
        $t->mandat = fn (string $compte, string $geste) => ($t->super)("select public.{$geste}_school_membership((select m.id from public.school_memberships m where m.account_id=?::uuid and m.status='actif' limit 1),'Recette : horaires')", [$compte]);
        // Une décision de l'administration par la fonction existante : `preciser` ou `refuser` (jamais une publication),
        // avec la phrase que l'école lira.
        $t->decider = fn (string $proposition, int $version, string $decision, string $phrase = 'Recette : décision') => ($t->super)('select status from public.decide_page_proposal(?::uuid,?,?,?)', [$proposition, $version, $decision, $phrase]);
        $t->propositions = fn (?string $site = null) => (int) ($t->super)('select count(*) from prive.page_proposals where campus_id=coalesce(?::uuid,campus_id)', [$site]);
        $t->etat = fn (string $proposition) => ($t->super)("select status||'/'||row_version from prive.page_proposals where id=?::uuid", [$proposition]);
        $t->ouverte = fn (string $site) => ($t->super)("select id from prive.page_proposals where campus_id=?::uuid and status in ('envoyee','precision_demandee')", [$site]);
        $t->journal = fn () => (int) ($t->super)('select count(*) from prive.journal_propositions');
        $t->publique = fn (string $site) => ($t->super)('select to_jsonb(x)::text from public.public_campuses x where x.id=?::uuid', [$site]);

        $fictifs = json_decode((string) file_get_contents('/tmp/ntanova-laravel-autonome/recette.json'), true, flags: JSON_THROW_ON_ERROR);
        $t->comptes = array_column($fictifs['comptes'], null, 'cle');
        config(['ntanova.comptes.pilote' => 'laravel']);
        $t->connecter = function (string $nom) use ($t): void {
            $t->post('/connexion', ['courriel' => $nom.'@recette.invalid', 'mot_de_passe' => $t->comptes[$nom]['motDePasse']])->assertRedirectToRoute('compte');
        };
        $t->changer = function (string $nom) use ($t): void {
            $t->post('/deconnexion');
            ($t->connecter)($nom);
        };
        // Nina accepte l'invitation des Palmiers par le parcours des invitations : son mandat de site s'ouvre.
        $t->ninaAccepte = function () use ($t): void {
            ($t->connecter)('nina');
            $id = (string) ($t->super)("select id from prive.school_invitations where email='nina@recette.invalid' and campus_id=?::uuid", [PileJetable::SITES['palmiers']]);
            $t->post('/compte/invitations', ['invitation' => $id, 'decision' => 'accepter'])->assertSessionHas('statut', ReponseAInvitation::Acceptee->libelle());
        };
        // Le jeton d'un formulaire tel que la page l'a servi : l'envoi et la réponse sur la page du site, le retrait sur sa
        // confirmation.
        $jeton = function (string $adresse, string $champ) use ($t): string {
            $page = (string) $t->get($adresse)->assertOk()->getContent();
            expect(preg_match('/name="'.$champ.'" value="([^"]+)"/', $page, $m))->toBe(1);

            return html_entity_decode($m[1]);
        };
        $t->formulaire = fn (string $site): string => $jeton("/compte/horaires/{$site}", 'envoi');
        $t->confirmation = fn (string $site, string $proposition): string => $jeton("/compte/horaires/{$site}/retrait/{$proposition}", 'retrait');
        $t->echange = fn (string $site): string => $jeton("/compte/horaires/{$site}", 'echange');
        // Un jeton altéré au milieu (ajouter un caractère à la fin peut laisser le base64 intact) : il ne s'ouvre plus.
        $t->alterer = fn (string $jeton): string => substr($jeton, 0, 40).($jeton[40] === 'A' ? 'B' : 'A').substr($jeton, 41);
        $t->palmiers = PileJetable::SITES['palmiers'];
        $t->centre = PileJetable::SITES['centre'];
        $t->mpita = PileJetable::SITES['mpita'];
    }

    public static function annuler(TestCase $t): void
    {
        if (isset($t->pdo) && $t->pdo instanceof PDO && $t->pdo->inTransaction()) {
            $t->pdo->rollBack();
        }
    }
}
