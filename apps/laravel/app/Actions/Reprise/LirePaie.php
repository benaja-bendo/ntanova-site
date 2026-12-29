<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use App\Models\RelayPayoutCredit;
use App\Models\RelayPayoutTransfer;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** Reprendre les écritures chiffrées par la source. Aucun calcul de tarif ni ordre de paiement. */
final class LirePaie
{
    /**
     * @param  array<string,true>  $comptes
     * @param  array<string,true>  $admins
     * @param  list<array<string,mixed>>  $releves
     * @return array{list<array<string,mixed>>,list<array<string,mixed>>,array<string,array{gagne:int,verse:int,solde:int}>}
     */
    public function handle(Connection $source, array $comptes, array $admins, array $releves, RapportDeReprise $rapport): array
    {
        if ($source->table('public.payout_statements')->whereNotNull('paid_at')->exists()) {
            throw new RepriseImpossible('Semaine payée à rapprocher séparément. Aucun versement déduit.');
        }
        if ($source->table('public.missions')->whereNotNull('pay_xaf')->exists()) {
            throw new RepriseImpossible('Mission rémunérée à traiter séparément. Aucune réactivation.');
        }
        // Une décision non datée disparaîtrait du calcul SQL, y compris si aucun versement ne révèle l'écart.
        if ($source->table('public.field_submissions')->where('status', 'accepte')->where('payable', true)
            ->whereIn('kind', ['releve', 'contre_visite'])->whereRaw('(decided_at is null or not isfinite(decided_at))')->exists()) {
            throw new RepriseImpossible('Relevé rémunérable sans date de décision vérifiable.');
        }
        $gains = $this->gainsAutomatiques($source, $releves, $admins, $rapport);
        $versements = [];
        $commun = "id, relay_id, amount_xaf, recorded_by, date_trunc('second', recorded_at at time zone 'UTC') as created_at,
            date_trunc('second', cancelled_at at time zone 'UTC') as cancelled_at, cancelled_by, cancel_reason";
        foreach ($source->cursor("select $commun, earned_on, reason from public.payout_credits order by id") as $ligne) {
            if (isset($gains[$ligne->id])) {
                throw new RepriseImpossible('Identifiants de gains en conflit.');
            }
            $gains[$ligne->id] = [
                'kind' => 'hors_application', 'source_id' => null, 'origin' => 'supabase_manual',
                'source_reviewed_by' => null, 'source_earned_at' => null, ...$this->historique($ligne, $comptes, $rapport),
            ];
        }
        foreach ($source->cursor("select $commun, paid_on, reference, note from public.payout_transfers order by id") as $ligne) {
            $versements[] = $this->historique($ligne, $comptes, $rapport);
        }
        $soldes = $this->soldes($source);
        foreach ([$gains, $versements] as $lignes) {
            foreach ($lignes as $ligne) {
                if (! isset($comptes[$ligne['relay_id']], $soldes[$ligne['relay_id']])) {
                    throw new RepriseImpossible('Écriture de paie sans compte de relais repris.');
                }
            }
        }
        if ($gains !== [] && ! DB::connection()->getSchemaBuilder()->hasColumns('relay_payout_credits', ['origin', 'source_reviewed_by', 'source_earned_at'])) {
            throw new RepriseImpossible('Schéma de provenance des gains absent. Attendre la migration Laravel avant toute reprise.');
        }
        $rapport->compter('paie.soldes', count($soldes));

        return [array_values($gains), $versements, $soldes];
    }

    /**
     * @param  list<array<string,mixed>>  $releves
     * @param  array<string,true>  $admins
     * @return array<string,array<string,mixed>>
     */
    private function gainsAutomatiques(Connection $source, array $releves, array $admins, RapportDeReprise $rapport): array
    {
        $parId = array_column($releves, null, 'id');
        $gains = [];
        $automatiques = $source->cursor(<<<'SQL'
            select g.kind, g.relay_id, g.submission_id, g.amount_xaf,
                (g.earned_at at time zone 'Africa/Brazzaville')::date as earned_on,
                g.earned_at as source_earned_at, date_trunc('second', g.earned_at at time zone 'UTC') as trace,
                s.decided_at = g.earned_at as decision_conforme, r.submission_id is not null as revision,
                r.reviewed_at = g.earned_at as date_conforme, r.reviewed_by
            from prive.relay_earned_items(null) g
            left join public.field_submissions s on s.id = g.submission_id
            left join public.submission_reviews r on r.submission_id = g.submission_id
            where g.kind is distinct from 'credit'
            order by g.kind, g.relay_id, g.submission_id
            SQL);
        foreach ($automatiques as $gain) {
            $id = $gain->submission_id;
            if ($gain->kind !== 'submission') {
                throw new RepriseImpossible(match ($gain->kind) {
                    'contact' => 'Prime de contact à traiter séparément.',
                    'mission' => 'Mission historique à traiter séparément.',
                    'trial_bundle' => 'Forfait d’essai à traiter séparément.',
                    default => 'Type de gain inconnu. Rapprochement nécessaire.',
                });
            }
            $envoi = $parId[$id] ?? null;
            if (! $envoi || $envoi['status'] !== 'accepte' || $envoi['relay_id'] !== $gain->relay_id
                || $envoi['campus_id'] === null || ! $gain->decision_conforme || isset($gains[$id])
                || ! $gain->earned_on || str_contains($gain->earned_on, 'infinity') || $gain->amount_xaf <= 0) {
                throw new RepriseImpossible('Gain en double ou sans relevé accepté et daté du même auteur.');
            }
            // L'absence de révision est possible. Une trace contradictoire ne devient jamais « inconnue ».
            if ($gain->revision && (! $gain->date_conforme || ! isset($admins[$gain->reviewed_by]))) {
                throw new RepriseImpossible('Auteur ou date de révision incohérente. Rapprocher le relevé avant reprise.');
            }
            $rapport->compter($gain->revision ? 'paie.avec_revision' : 'paie.sans_revision');
            $gains[$id] = [
                'id' => $id, 'relay_id' => $gain->relay_id, 'kind' => 'releve', 'source_id' => $id,
                'amount_xaf' => $gain->amount_xaf, 'earned_on' => $gain->earned_on,
                'origin' => 'supabase_submission', 'source_earned_at' => $gain->source_earned_at,
                'recorded_by' => null, 'source_reviewed_by' => $gain->reviewed_by,
                'reason' => $gain->revision ? 'Calcul automatique avant migration · révision datée' : 'Calcul automatique avant migration · relecteur inconnu',
                'created_at' => $gain->trace, 'updated_at' => $gain->trace,
                'cancelled_at' => null, 'cancelled_by' => null, 'cancel_reason' => null,
            ];
        }

        return $gains;
    }

    /** @return array<string,array{gagne:int,verse:int,solde:int}> */
    private function soldes(Connection $source): array
    {
        $soldes = [];
        foreach ($source->cursor(<<<'SQL'
            with gains as (select relay_id, sum(amount_xaf) as total from prive.relay_earned_items(null) group by relay_id),
            recus as (select relay_id, sum(amount_xaf) as total from prive.relay_received(null) group by relay_id)
            select r.id, coalesce(g.total, 0) as gagne, coalesce(v.total, 0) as verse
            from public.relais r left join gains g on g.relay_id=r.id left join recus v on v.relay_id=r.id order by r.id
            SQL) as $ligne) {
            if ($ligne->verse > $ligne->gagne) {
                throw new RepriseImpossible('Solde négatif à rapprocher avant reprise.');
            }
            $soldes[$ligne->id] = ['gagne' => $ligne->gagne, 'verse' => $ligne->verse, 'solde' => $ligne->gagne - $ligne->verse];
        }

        return $soldes;
    }

    /** @param array<string,true> $comptes
     * @return array<string,mixed>
     */
    private function historique(object $ligne, array $comptes, RapportDeReprise $rapport): array
    {
        if (! isset($comptes[$ligne->recorded_by]) || ! $ligne->created_at
            || ($ligne->cancelled_at === null) !== ($ligne->cancelled_by === null)
            || ($ligne->cancelled_at === null) !== ($ligne->cancel_reason === null)
            || ($ligne->cancelled_at !== null && (! isset($comptes[$ligne->cancelled_by]) || blank($ligne->cancel_reason)))) {
            throw new RepriseImpossible('Auteur, date ou motif d’annulation absent sur une écriture de paie.');
        }
        if ($ligne->cancelled_at !== null) {
            $rapport->compter('paie.annulations');
        }

        return [...(array) $ligne, 'updated_at' => $ligne->cancelled_at ?? $ligne->created_at];
    }

    /** Les mêmes périmètres actifs que GererPaieRelais, en deux requêtes pour tous les relais. */
    public static function rapprocher(ComplementRelais $plan): void
    {
        $gains = RelayPayoutCredit::query()->actifs()->groupBy('relay_id')->selectRaw('relay_id, sum(amount_xaf) as total')->pluck('total', 'relay_id');
        $recus = RelayPayoutTransfer::query()->actifs()->groupBy('relay_id')->selectRaw('relay_id, sum(amount_xaf) as total')->pluck('total', 'relay_id');
        foreach ($plan->soldes as $id => $attendu) {
            $gagne = (int) $gains->get($id, 0);
            $verse = (int) $recus->get($id, 0);
            if ($attendu !== ['gagne' => $gagne, 'verse' => $verse, 'solde' => $gagne - $verse]) {
                throw new RepriseImpossible('Écart par relais sur les gains, les versements ou le solde.');
            }
        }
    }
}
