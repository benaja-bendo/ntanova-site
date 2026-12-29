<?php

namespace App\Actions\Reprise;

use App\Enums\Role;
use App\Exceptions\RepriseImpossible;
use App\Models\User;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role as RoleModel;

/**
 * Écrit le plan dans la cible, dans la transaction ouverte par l'appelant. N'insère jamais que des identifiants
 * absents de la cible : aucune ligne existante n'est modifiée. Les rôles ne vont qu'aux comptes créés ici.
 */
class EcrireLaReprise
{
    /**
     * @param  Closure(string): void  $progres
     *
     * @throws RepriseImpossible
     */
    public function handle(Connection $source, PlanDeReprise $plan, RapportDeReprise $rapport, bool $reprendre, Closure $progres): void
    {
        $catalogue = $plan->catalogue;
        $reservations = DB::table('campus_public_numbers')->count();
        $this->inserer('geo_divisions', array_values($catalogue->divisions), $rapport, 'divisions', $reprendre);
        $this->inserer('institutions', array_values($catalogue->etablissements), $rapport, 'etablissements', $reprendre);
        $sitesEcrits = $this->inserer('campuses', array_values($catalogue->sites), $rapport, 'sites', $reprendre);
        $this->compterRubriques($catalogue, $sitesEcrits, $rapport);
        $this->inserer('campus_aliases', $catalogue->adresses, $rapport, 'adresses', $reprendre);
        foreach (CatalogueLu::FAMILLES as $table => $famille) {
            $this->inserer($table, $catalogue->tables[$table], $rapport, $famille, $reprendre);
        }
        $this->inserer('import_exceptions', $plan->ecarts, $rapport, null, $reprendre);

        // Le déclencheur des sites réserve déjà leurs numéros. Ajouter aussi les anciennes réservations.
        foreach (array_chunk($catalogue->numeros, AnalyserLaSource::LOT) as $lot) {
            DB::table('campus_public_numbers')->insertOrIgnore(array_map(fn (int $numero): array => ['number' => $numero], $lot));
        }
        $rapport->compter('numeros.deja_presents', $reservations);
        $rapport->compter('numeros.repris', count($catalogue->numeros) - $reservations);

        $nouveaux = $this->comptes($source, $plan, $rapport, $reprendre, $progres);
        $this->roles($plan, $nouveaux, $rapport);
        $this->suspensions($plan, $nouveaux);
        $droits = [
            'relais' => $plan->relaisActifs + array_fill_keys($plan->relaisSuspendus, true),
            'admins' => $plan->administrateurs,
        ];
        foreach ($droits as $famille => $titulaires) {
            $repris = count(array_intersect_key($nouveaux, $titulaires));
            $rapport->compter($famille.'.repris', $repris);
            $rapport->compter($famille.'.deja_presents', count($titulaires) - $repris);
        }
        $this->inserer('field_submissions', $plan->releves, $rapport, 'releves', $reprendre);
        foreach (ComplementRelais::FAMILLES as $table => $famille) {
            $lignes = $plan->complement->tables[$table];
            if (isset(ComplementRelais::CHIFFRES[$table])) {
                foreach (array_chunk($lignes, AnalyserLaSource::LOT) as $lot) {
                    $this->inserer($table, array_map(fn (array $ligne): array => ComplementRelais::destination($table, $ligne), $lot), $rapport, $famille, $reprendre);
                }
            } else {
                $this->inserer($table, $lignes, $rapport, $famille, $reprendre);
            }
        }
        foreach (array_chunk($plan->messages, AnalyserLaSource::LOT) as $lot) {
            $this->inserer('public_requests', array_map(LireMessages::destination(...), $lot), $rapport, 'messages', $reprendre);
        }

        $mandats = $this->inserer('school_memberships', $plan->mandats, $rapport, null, $reprendre);
        $rapport->compter('mandats.deja_presents', count($plan->mandats) - count($mandats));
        $rapport->compter('mandats.repris', count($mandats));

        foreach ($mandats as $mandat) {
            $rapport->compter('mandats.'.$mandat['status']);
        }

        $progres('mandats écrits : '.count($mandats));
    }

    /**
     * Les rubriques font corps avec la ligne du site. Compter ce qui est réellement dans le plan
     * comparé à PostgreSQL, indépendamment du comptage à la lecture des vues.
     *
     * @param  list<array<string,mixed>>  $sitesEcrits
     */
    private function compterRubriques(CatalogueLu $catalogue, array $sitesEcrits, RapportDeReprise $rapport): void
    {
        $ecrits = array_fill_keys(array_column($sitesEcrits, 'id'), true);
        foreach ($catalogue->sites as $id => $site) {
            $etat = isset($ecrits[$id]) ? 'repris' : 'deja_presents';
            foreach (LireVitrine::FAMILLES as $champ => $famille) {
                $nombre = match ($champ) {
                    'public_phone', 'signboard_phone', 'statement_body' => (int) ($site[$champ] !== null),
                    default => count(json_decode($site[$champ], flags: JSON_THROW_ON_ERROR)),
                };
                $rapport->compter($famille.'.'.$etat, $nombre);
            }
        }
    }

    /**
     * Écrit les comptes par lots, relus dans la source.
     *
     * @param  Closure(string): void  $progres
     * @return array<string, true> Les comptes créés par cette exécution.
     */
    private function comptes(Connection $source, PlanDeReprise $plan, RapportDeReprise $rapport, bool $reprendre, Closure $progres): array
    {
        $nouveaux = [];
        $ecrits = 0;

        AnalyserLaSource::requeteComptes($source)->chunkById(AnalyserLaSource::LOT, function ($lot) use (&$nouveaux, &$ecrits, $plan, $rapport, $reprendre, $progres): void {
            $lignes = [];

            foreach ($lot as $ligne) {
                if (isset($plan->comptes[$ligne->id])) {
                    $lignes[$ligne->id] = CompteSupabase::destination($ligne);
                }
            }

            if ($reprendre) {
                $presents = DB::table('users')->whereIn('id', array_keys($lignes))->pluck('id')->all();
                $rapport->compter('comptes.deja_presents', count($presents));
                $lignes = array_diff_key($lignes, array_flip($presents));
                $this->refuserLesAdressesDejaPrises($lignes);
            }

            if ($lignes !== []) {
                DB::table('users')->insert(array_values($lignes));
                $nouveaux += array_fill_keys(array_keys($lignes), true);
                $ecrits += count($lignes);
                $rapport->compter('comptes.repris', count($lignes));
                $rapport->compter('comptes.non_confirmes', count(array_filter($lignes, fn (array $ligne): bool => $ligne['email_verified_at'] === null)));
            }

            $progres('comptes écrits : '.$ecrits);
        }, 'u.id', 'id');

        return $nouveaux;
    }

    /**
     * @param  array<string, array<string, mixed>>  $lignes
     *
     * @throws RepriseImpossible
     */
    private function refuserLesAdressesDejaPrises(array $lignes): void
    {
        $adresses = array_column($lignes, 'email');

        if ($adresses === []) {
            return;
        }

        $prises = DB::table('users')->whereIn('email', $adresses)->pluck('email')->flip();
        $fautifs = array_keys(array_filter($lignes, fn (array $ligne): bool => isset($prises[$ligne['email']])));

        if ($fautifs !== []) {
            throw RepriseImpossible::adresseDejaPriseDansLaCible($fautifs);
        }
    }

    /**
     * @param  array<string, true>  $nouveaux
     */
    private function roles(PlanDeReprise $plan, array $nouveaux, RapportDeReprise $rapport): void
    {
        $morph = (new User)->getMorphClass();

        foreach ([Role::Relais->value => [$plan->relaisActifs, 'roles.relais'], Role::Administrateur->value => [$plan->administrateurs, 'roles.administrateur']] as $nom => [$comptes, $cle]) {
            $role = RoleModel::findOrCreate($nom, 'web');

            $lignes = array_map(
                fn (string $id): array => ['role_id' => $role->getKey(), 'model_type' => $morph, 'model_id' => $id],
                array_keys(array_intersect_key($comptes, $nouveaux)),
            );

            foreach (array_chunk($lignes, AnalyserLaSource::LOT) as $lot) {
                DB::table('model_has_roles')->insert($lot);
            }

            $rapport->compter($cle, count($lignes));
        }
    }

    /**
     * Sans cette ligne, un relais suspendu pourrait se porter candidat comme un nouveau venu. L'identifiant est
     * ordonné dans le temps, comme ceux des candidatures : la plus récente fait foi.
     *
     * @param  array<string, true>  $nouveaux
     */
    private function suspensions(PlanDeReprise $plan, array $nouveaux): void
    {
        $lignes = array_map(
            fn (string $id): array => ['id' => (string) Str::uuid7(), 'user_id' => $id, 'status' => 'suspendue', 'created_at' => now(), 'updated_at' => now()],
            array_values(array_filter($plan->relaisSuspendus, fn (string $id): bool => isset($nouveaux[$id]))),
        );

        foreach (array_chunk($lignes, AnalyserLaSource::LOT) as $lot) {
            DB::table('relay_applications')->insert($lot);
        }
    }

    /**
     * Insère par lots les lignes dont l'identifiant manque ; avec $reprendre faux, la cible est vide et tout s'insère.
     *
     * @param  list<array<string, mixed>>  $lignes
     * @return list<array<string, mixed>> Les lignes écrites.
     */
    private function inserer(string $table, array $lignes, RapportDeReprise $rapport, ?string $compteur, bool $reprendre): array
    {
        $ecrites = [];

        foreach (array_chunk($lignes, AnalyserLaSource::LOT) as $lot) {
            if ($reprendre) {
                $presents = array_flip(DB::table($table)->whereIn('id', array_column($lot, 'id'))->pluck('id')->all());
                $lot = array_values(array_filter($lot, fn (array $ligne): bool => ! isset($presents[$ligne['id']])));
            }

            if ($lot !== []) {
                // PDO formate les flottants PHP sur 14 chiffres significatifs (`precision`), ce qui tronque des
                // coordonnées PostGIS IEEE-754 à 15-17 chiffres et échoue ensuite au rapprochement JSONB (`serialize_precision = -1`).
                DB::table($table)->insert(array_map(
                    fn (array $ligne): array => array_map(
                        fn (mixed $valeur): mixed => is_float($valeur) ? json_encode($valeur, JSON_THROW_ON_ERROR) : $valeur,
                        $ligne,
                    ),
                    $lot,
                ));
                array_push($ecrites, ...$lot);
            }
        }

        if ($compteur !== null) {
            $rapport->compter($compteur.'.repris', count($ecrites));
            $rapport->compter($compteur.'.deja_presents', count($lignes) - count($ecrites));
        }

        return $ecrites;
    }
}
