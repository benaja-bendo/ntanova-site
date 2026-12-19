<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * L'ancienne base Supabase, vue par la connexion `source`. Elle ne se lit que dans une transaction
 * `READ ONLY` : une écriture par erreur est refusée par PostgreSQL lui-même (SQLSTATE 25006).
 */
class SourceSupabase
{
    public const CONNEXION = 'source';

    private const HOTES_LOCAUX = ['127.0.0.1', 'localhost', '::1', '[::1]'];

    public function connexion(): Connection
    {
        /** @var Connection $connexion */
        $connexion = DB::connection(self::CONNEXION);

        return $connexion;
    }

    /**
     * Refuse une source absente, identique à la cible ou non locale (sauf demande explicite).
     *
     * @throws RepriseImpossible
     */
    public function verifier(bool $sourceDistanteAutorisee): void
    {
        $source = $this->connexion();

        if (blank($source->getConfig('database')) || blank($source->getConfig('host'))) {
            throw RepriseImpossible::sourceNonConfiguree();
        }

        $cible = DB::connection();

        if ($this->hotes($source) === $this->hotes($cible)
            && (string) $source->getConfig('port') === (string) $cible->getConfig('port')
            && $source->getConfig('database') === $cible->getConfig('database')) {
            throw RepriseImpossible::sourceEgaleALaCible();
        }

        if (! $sourceDistanteAutorisee && ! $this->estLocale($source)) {
            throw RepriseImpossible::sourceDistante();
        }
    }

    public function estLocale(Connection $connexion): bool
    {
        $hotes = $this->hotes($connexion);

        foreach ($hotes as $hote) {
            // Un chemin absolu désigne un socket Unix de la machine.
            if (! in_array(strtolower($hote), self::HOTES_LOCAUX, true) && ! str_starts_with($hote, '/')) {
                return false;
            }
        }

        return $hotes !== [];
    }

    /**
     * Joue une lecture dans une transaction de lecture seule, sur un instantané unique : tout ce que lit
     * la reprise est cohérent. La transaction est toujours annulée à la fin.
     *
     * @template T
     *
     * @param  Closure(Connection): T  $lecture
     * @return T
     */
    public function lire(Closure $lecture): mixed
    {
        $source = $this->connexion();

        try {
            $source->beginTransaction();
            $source->unprepared('set transaction isolation level repeatable read read only');
            $source->unprepared("set time zone 'UTC'");

            return $lecture($source);
        } finally {
            if ($source->transactionLevel() > 0) {
                $source->rollBack();
            }
        }
    }

    /**
     * @return list<string>
     */
    private function hotes(Connection $connexion): array
    {
        return array_values(array_map(strval(...), (array) $connexion->getConfig('host')));
    }
}
