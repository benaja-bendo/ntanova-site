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
        $nouveaux = $this->comptes($source, $plan, $rapport, $reprendre, $progres);
        $this->roles($plan, $nouveaux, $rapport);
        $this->suspensions($plan, $nouveaux);

        $this->inserer('institutions', $plan->etablissements, $rapport, 'etablissements.repris', $reprendre);
        $this->inserer('campuses', $plan->sites, $rapport, 'sites.repris', $reprendre);

        // Même les numéros des fiches non reprises doivent rester indisponibles.
        foreach (array_chunk($plan->numerosReserves, AnalyserLaSource::LOT) as $lot) {
            DB::table('campus_public_numbers')->insertOrIgnore(array_map(fn (int $numero): array => ['number' => $numero], $lot));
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
                    $lignes[$ligne->id] = [
                        'id' => $ligne->id,
                        'name' => CompteSupabase::nom($ligne),
                        'email' => CompteSupabase::adresse($ligne),
                        'email_verified_at' => CompteSupabase::horodatage($ligne->email_confirmed_at),
                        'google_subject' => $ligne->google_subject,
                        'password' => CompteSupabase::motDePasse($ligne),
                        'created_at' => CompteSupabase::horodatage($ligne->created_at),
                        'updated_at' => CompteSupabase::horodatage($ligne->created_at),
                    ];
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
                DB::table($table)->insert($lot);
                array_push($ecrites, ...$lot);
            }
        }

        if ($compteur !== null) {
            $rapport->compter($compteur, count($ecrites));
        }

        return $ecrites;
    }
}
