<?php

namespace App\Actions\Reprise;

use App\Enums\Role;
use App\Exceptions\RepriseImpossible;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Une transaction de reprise porte sur une cible dédiée. Vérifier les valeurs typées par lot,
 * puis les cardinalités des deux côtés pour exclure aussi toute création inattendue.
 */
final class RapprocherLaReprise
{
    public function handle(Connection $source, PlanDeReprise $plan): void
    {
        $catalogue = $plan->catalogue;
        $this->verifier('geo_divisions', array_values($catalogue->divisions));
        $this->verifier('institutions', array_values($catalogue->etablissements));
        $this->verifier('campuses', array_values($catalogue->sites));
        $this->verifier('campus_aliases', $catalogue->adresses);
        foreach (array_keys(CatalogueLu::FAMILLES) as $table) {
            $this->verifier($table, $catalogue->tables[$table]);
        }
        $this->verifier('import_exceptions', $plan->ecarts);
        $this->verifier('field_submissions', $plan->releves);
        foreach ($plan->complement->tables as $table => $lignes) {
            $this->verifier($table, $lignes);
        }
        LirePaie::rapprocher($plan->complement);
        foreach (ReprendreDepuisSupabase::TABLES_HORS_REPRISE as $table) {
            $this->effectif($table, 0);
        }
        $this->verifier('school_memberships', $plan->mandats);
        $this->effectif('public_requests', count($plan->messages));
        foreach (array_chunk($plan->messages, AnalyserLaSource::LOT) as $lot) {
            $messages = DB::table('public_requests')->whereIn('id', array_column($lot, 'id'))->get()->keyBy('id');
            foreach ($lot as $ligne) {
                if (! $messages->has($ligne['id']) || ! LireMessages::verifier($ligne, $messages[$ligne['id']])) {
                    throw new RepriseImpossible('Écart de contenu dans public_requests.');
                }
            }
        }

        if (DB::table('campus_public_numbers')->orderBy('number')->pluck('number')->all() !== $catalogue->numeros) {
            throw new RepriseImpossible('Écart sur les numéros réservés.');
        }
        $this->effectif('users', count($plan->comptes));
        AnalyserLaSource::requeteComptes($source)->chunkById(AnalyserLaSource::LOT, function ($lot) use ($plan): void {
            $lignes = [];
            foreach ($lot as $compte) {
                if (isset($plan->comptes[$compte->id])) {
                    $lignes[] = CompteSupabase::destination($compte);
                }
            }
            $this->lot('users', $lignes);
        }, 'u.id', 'id');

        $this->effectif('model_has_roles', count($plan->relaisActifs) + count($plan->administrateurs));
        $this->effectif('model_has_permissions', 0);
        $this->effectif('school_invitations', 0);
        foreach ([Role::Relais->value => $plan->relaisActifs, Role::Administrateur->value => $plan->administrateurs] as $role => $comptes) {
            $titulaires = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'role_id')
                ->where('model_type', (new User)->getMorphClass())->where('guard_name', 'web')
                ->where('roles.name', $role)->orderBy('model_id')->pluck('model_id')->all();
            if ($titulaires !== array_keys($comptes)) {
                throw new RepriseImpossible('Écart sur les titulaires de rôles.');
            }
        }

        $this->effectif('relay_applications', count($plan->relaisSuspendus));
        if (DB::table('relay_applications')->where('status', 'suspendue')->orderBy('user_id')->pluck('user_id')->all() !== $plan->relaisSuspendus) {
            throw new RepriseImpossible('Écart sur les suspensions.');
        }
    }

    private function effectif(string $table, int $attendu): void
    {
        if (DB::table($table)->count() !== $attendu) {
            throw new RepriseImpossible("Écart de nombre dans $table.");
        }
    }

    /** @param list<array<string,mixed>> $lignes */
    private function verifier(string $table, array $lignes): void
    {
        $this->effectif($table, count($lignes));
        foreach (array_chunk($lignes, AnalyserLaSource::LOT) as $lot) {
            $this->lot($table, $lot);
        }
    }

    /** @param list<array<string,mixed>> $lignes */
    private function lot(string $table, array $lignes): void
    {
        if ($lignes === []) {
            return;
        }
        if (isset(ComplementRelais::CHIFFRES[$table])) {
            $objets = DB::table($table)->whereIn('id', array_column($lignes, 'id'))->get()->keyBy('id');
            foreach ($lignes as $attendu) {
                $objet = $objets->get($attendu['id']);
                if (! $objet || ! ComplementRelais::identique($table, $attendu, $objet)) {
                    throw new RepriseImpossible("Écart de contenu dans $table. Préserver la décision et les preuves.");
                }
            }

            return;
        }
        // Les champs comparés sont ceux du plan normalisé, jamais des noms fournis par l'opérateur.
        $champs = implode(', ', array_map(fn (string $nom): string => '"'.$nom.'"', array_keys($lignes[0])));
        foreach ($lignes as &$ligne) {
            foreach (['payload', 'subjects', 'source_record', 'shifts', 'teaching_languages', 'facts', 'contact_deadlines',
                'admissions', 'accreditations', 'posts', 'openings', 'class_sizes', 'schedules', 'sessions'] as $json) {
                if (isset($ligne[$json])) {
                    $ligne[$json] = json_decode($ligne[$json], flags: JSON_THROW_ON_ERROR);
                }
            }
        }
        unset($ligne);
        $requete = "with attendu as (select $champs from jsonb_populate_recordset(null::$table, ?::jsonb)),
            recu as (select $champs from $table where id in (select id from attendu))
            select exists ((table attendu except all table recu) union all (table recu except all table attendu))";

        if (DB::scalar($requete, [json_encode($lignes, JSON_THROW_ON_ERROR)])) {
            throw new RepriseImpossible("Écart de contenu dans $table.");
        }
    }
}
