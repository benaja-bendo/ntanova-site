<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** Un rejeu est réservé au même instantané. Une autre copie demande une nouvelle cible. */
class VerifierInstantane
{
    public function handle(Connection $source, PlanDeReprise $plan, bool $reprendre): bool
    {
        DB::statement('lock table import_snapshots in exclusive mode');
        $precedent = DB::table('import_snapshots')->where('source', 'supabase')->value('fingerprint');
        $empreinte = hash_init('sha256', HASH_HMAC, config('app.key'));
        foreach (AnalyserLaSource::requeteComptes($source)->orderBy('u.id')->lazy(AnalyserLaSource::LOT) as $compte) {
            hash_update($empreinte, json_encode($compte, JSON_THROW_ON_ERROR)."\n");
        }
        hash_update($empreinte, json_encode($plan, JSON_THROW_ON_ERROR));
        $actuel = hash_final($empreinte);

        if ($precedent !== null) {
            if (! $reprendre || ! hash_equals($precedent, $actuel)) {
                throw new RepriseImpossible('La source a changé ou la reprise a déjà eu lieu. Suspendre la bascule, vérifier les retraits et recommencer sur une cible vierge.');
            }

            return true;
        }

        if ($reprendre) {
            foreach (array_chunk(array_keys($plan->comptes), AnalyserLaSource::LOT) as $lot) {
                if (DB::table('users')->whereIn('id', $lot)->exists()) {
                    throw new RepriseImpossible('Compte déjà présent sans preuve de reprise. Vérifier les identités sur une cible vierge.');
                }
            }
            foreach (array_diff(ReprendreDepuisSupabase::TABLES_CIBLES, ['users', 'model_has_roles']) as $table) {
                if (DB::table($table)->exists()) {
                    throw new RepriseImpossible('Données d’école présentes sans preuve de reprise. Utiliser une cible vierge.');
                }
            }
        }
        DB::table('import_snapshots')->insert(['source' => 'supabase', 'fingerprint' => $actuel]);

        return false;
    }
}
