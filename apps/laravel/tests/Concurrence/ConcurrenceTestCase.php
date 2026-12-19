<?php

namespace Tests\Concurrence;

use App\Exceptions\InvitationImpossible;
use App\Exceptions\MandatImpossible;
use Closure;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;

/**
 * Socle des tests de concurrence : une base dédiée (`ntanova_concurrence`), sans transaction englobante,
 * pour que plusieurs connexions PostgreSQL, dont celles de processus séparés, se voient et se bloquent
 * pour de vrai. Aucune pause arbitraire : le test attend un événement lu dans `pg_locks` et `pg_stat_activity`.
 *
 * Créer la base une fois : `docker exec ntanova-pg psql -U ntanova -d ntanova -c 'create database ntanova_concurrence owner ntanova'`.
 */
abstract class ConcurrenceTestCase extends BaseTestCase
{
    public const BASE = 'ntanova_concurrence';

    /** Clé de la barrière de départ (verrou consultatif à deux entiers). */
    private const BARRIERE_CLASSE = 7310;

    private const BARRIERE_OBJET = 1;

    /** Les variables d'environnement imposées au test et à ses processus (le reste vient de `.env`). */
    private const ENVIRONNEMENT = [
        'APP_ENV' => 'testing',
        'DB_DATABASE' => self::BASE,
        'DB_URL' => '',
        'CACHE_STORE' => 'database',
        'SESSION_DRIVER' => 'database',
        'QUEUE_CONNECTION' => 'database',
        'MAIL_MAILER' => 'array',
        'PULSE_ENABLED' => 'false',
        'TELESCOPE_ENABLED' => 'false',
        'BCRYPT_ROUNDS' => '4',
    ];

    /** @var array<string, string|false> */
    private array $environnementAvant = [];

    private bool $barriereTenue = false;

    /** @var list<InvokedProcess> */
    protected array $processus = [];

    public function createApplication()
    {
        foreach (self::ENVIRONNEMENT as $cle => $valeur) {
            $this->environnementAvant[$cle] = getenv($cle);
            putenv("$cle=$valeur");
            $_ENV[$cle] = $_SERVER[$cle] = $valeur;
        }

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDatabaseName() !== self::BASE) {
            throw new RuntimeException('Les tests de concurrence ne tournent que sur '.self::BASE.'.');
        }

        $this->viderLaBase();
        $this->seed(RoleSeeder::class);
    }

    protected function tearDown(): void
    {
        $this->terminerLesProcessus();

        if ($this->app !== null) {
            if ($this->barriereTenue) {
                $this->leverLaBarriere();
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $this->viderLaBase();
        }

        parent::tearDown();

        foreach ($this->environnementAvant as $cle => $avant) {
            if ($avant === false) {
                putenv($cle);
                unset($_ENV[$cle], $_SERVER[$cle]);
            } else {
                putenv("$cle=$avant");
                $_ENV[$cle] = $_SERVER[$cle] = $avant;
            }
        }
    }

    /**
     * Vide toutes les tables (sauf `migrations`). Le journal est protégé contre `truncate` : la maintenance
     * se déclare dans la transaction, comme le prévoit sa migration.
     */
    protected function viderLaBase(): void
    {
        $tables = collect(DB::select("select tablename from pg_tables where schemaname = 'public' and tablename <> 'migrations'"))
            ->map(fn (object $ligne) => '"'.$ligne->tablename.'"')
            ->implode(', ');

        DB::transaction(function () use ($tables): void {
            DB::statement("set local ntanova.maintenance = 'oui'");
            DB::statement("truncate table $tables restart identity cascade");
        });
    }

    /**
     * Les variables que reçoivent les processus enfants.
     *
     * @return array<string, string>
     */
    protected function environnementEnfant(): array
    {
        return [...self::ENVIRONNEMENT, 'APP_KEY' => (string) config('app.key')];
    }

    /**
     * Lance un acteur : un vrai processus PHP, avec sa propre connexion PostgreSQL, qui joue un geste.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function lancerActeur(string $geste, array $arguments = [], bool $parBarriere = true): InvokedProcess
    {
        $processus = Process::path(base_path())
            ->env($this->environnementEnfant())
            ->timeout(60)
            ->start([PHP_BINARY, 'tests/Concurrence/lancer-acteur.php', $geste, json_encode($arguments, JSON_THROW_ON_ERROR), $parBarriere ? '1' : '0']);

        return $this->processus[] = $processus;
    }

    /**
     * Le résultat d'un acteur : `ok` avec sa `valeur`, ou le refus (`classe`, `message`, `sqlstate`).
     *
     * @return array{ok: bool, valeur?: mixed, classe?: string, message?: string, sqlstate?: string|null}
     */
    protected function resultat(InvokedProcess $processus): array
    {
        $fin = $processus->wait();

        foreach (array_reverse(explode("\n", trim($fin->output()))) as $ligne) {
            if (str_starts_with($ligne, 'RESULTAT:')) {
                return json_decode(substr($ligne, 9), true, flags: JSON_THROW_ON_ERROR);
            }
        }

        throw new RuntimeException("L'acteur n'a rien répondu.\nSortie : ".$fin->output()."\nErreurs : ".$fin->errorOutput());
    }

    /**
     * Joue plusieurs gestes en vrai parallèle : chaque acteur démarre, se met en attente de la barrière,
     * puis tous sont lâchés ensemble dès que PostgreSQL les voit tous attendre. Les résultats gardent l'ordre donné.
     *
     * @param  list<array{0: string, 1?: array<string, mixed>}>  $gestes
     * @return list<array{ok: bool, valeur?: mixed, classe?: string, message?: string, sqlstate?: string|null}>
     */
    protected function jouerEnSimultane(array $gestes): array
    {
        $this->prendreLaBarriere();

        $acteurs = array_map(fn (array $geste) => $this->lancerActeur($geste[0], $geste[1] ?? []), $gestes);

        $this->attendre(
            fn () => $this->acteursALaBarriere() >= count($acteurs),
            count($acteurs).' acteurs attendus à la barrière',
        );
        $this->leverLaBarriere();

        return array_map(fn (InvokedProcess $acteur) => $this->resultat($acteur), $acteurs);
    }

    protected function prendreLaBarriere(): void
    {
        DB::select('select pg_advisory_lock(?, ?)', [self::BARRIERE_CLASSE, self::BARRIERE_OBJET]);
        $this->barriereTenue = true;
    }

    protected function leverLaBarriere(): void
    {
        DB::select('select pg_advisory_unlock(?, ?)', [self::BARRIERE_CLASSE, self::BARRIERE_OBJET]);
        $this->barriereTenue = false;
    }

    protected function acteursALaBarriere(): int
    {
        return (int) DB::scalar(
            "select count(*) from pg_locks where locktype = 'advisory' and classid = ? and objid = ? and not granted",
            [self::BARRIERE_CLASSE, self::BARRIERE_OBJET],
        );
    }

    /**
     * Le nombre de connexions d'autres processus qui attendent un verrou de ligne.
     */
    protected function attentesDeVerrouDeLigne(): int
    {
        // pg_stat_activity est figée pour la durée d'une transaction : le test peut en tenir une ouverte.
        DB::select('select pg_stat_clear_snapshot()');

        return (int) DB::scalar(
            "select count(*) from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid() and wait_event_type = 'Lock' and wait_event in ('transactionid', 'tuple')",
        );
    }

    /**
     * Attend, par interrogation de PostgreSQL, un événement réel ; l'échéance n'est qu'un garde-fou.
     */
    protected function attendre(Closure $condition, string $evenement, int $secondes = 20): void
    {
        $limite = hrtime(true) + $secondes * 1_000_000_000;

        while (! $condition()) {
            foreach ($this->processus as $acteur) {
                if (! $acteur->running()) {
                    $fin = $acteur->wait();

                    if (! str_contains($fin->output(), 'RESULTAT:')) {
                        throw new RuntimeException("Un acteur s'est arrêté avant l'événement « $evenement ».\nSortie : ".$fin->output()."\nErreurs : ".$fin->errorOutput());
                    }
                }
            }

            if (hrtime(true) > $limite) {
                throw new RuntimeException("Échéance de {$secondes} s dépassée : « $evenement » n'est jamais arrivé.");
            }

            usleep(2_000);
        }
    }

    protected function terminerLesProcessus(): void
    {
        foreach ($this->processus as $acteur) {
            if ($acteur->running()) {
                $acteur->signal(SIGKILL);
                $acteur->wait();
            }
        }

        $this->processus = [];
    }

    /**
     * Les ids de toutes les connexions encore ouvertes sur la base par un autre processus et bloquées dans une transaction.
     */
    protected function transactionsOuvertesAilleurs(): int
    {
        return (int) DB::scalar(
            "select count(*) from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid() and state like 'idle in transaction%'",
        );
    }

    /**
     * Chaque résultat est un succès ou un refus du domaine (jamais une erreur SQL brute, jamais un deadlock).
     *
     * @param  list<array{ok: bool, classe?: string, message?: string, sqlstate?: string|null}>  $resultats
     */
    protected function verifierRefusPropres(array $resultats): void
    {
        foreach ($resultats as $resultat) {
            if ($resultat['ok']) {
                continue;
            }

            expect(in_array($resultat['classe'] ?? null, [InvitationImpossible::class, MandatImpossible::class], true))
                ->toBeTrue('Erreur brute remontée à l\'appelant : '.json_encode($resultat));
        }
    }

    /**
     * La chaîne du journal d'un sujet se tient : chaque entrée part du statut où la précédente a fini,
     * et la dernière finit sur l'état réel.
     *
     * @param  non-empty-string  $journal
     * @return list<string> Les gestes dans l'ordre d'écriture.
     */
    protected function verifierChaineDuJournal(string $journal, string $sujet, string $statutReel, ?string $statutInitial = null): array
    {
        $entrees = Activity::query()->where('log_name', $journal)->where('subject_id', $sujet)->orderBy('id')->get();
        $courant = $statutInitial;

        foreach ($entrees as $entree) {
            if ($courant !== null || $entree->properties['ancien_statut'] !== null) {
                expect($entree->properties['ancien_statut'])->toBe($courant, "Entrée « {$entree->event} » : elle part d'un statut que le journal n'a pas laissé.");
            }

            $courant = $entree->properties['nouveau_statut'];
        }

        expect($courant)->toBe($statutReel, 'La dernière entrée du journal ne finit pas sur le statut réel.');

        return $entrees->pluck('event')->all();
    }
}
