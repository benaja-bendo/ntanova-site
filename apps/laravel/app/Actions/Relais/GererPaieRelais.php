<?php

namespace App\Actions\Relais;

use App\Models\RelayPayoutCredit;
use App\Models\RelayPayoutTransfer;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Modèle « Solde = Gagné − Versé » (décision du 19/11/2026). Rien ne s'efface : une erreur s'annule avec motif. */
final class GererPaieRelais
{
    /** @return array{gagne:int,verse:int,solde:int} */
    public function solde(string $relayId): array
    {
        $gagne = (int) RelayPayoutCredit::query()->actifs()->where('relay_id', $relayId)->sum('amount_xaf');
        $verse = (int) RelayPayoutTransfer::query()->actifs()->where('relay_id', $relayId)->sum('amount_xaf');

        return ['gagne' => $gagne, 'verse' => $verse, 'solde' => $gagne - $verse];
    }

    /** @param array<string,mixed> $champs */
    public function ajouterGain(User $acteur, array $champs): RelayPayoutCredit
    {
        $jour = now('Africa/Brazzaville')->toDateString();
        $donnees = Validator::make($champs, [
            'relay_id' => ['required', 'uuid'],
            'kind' => ['nullable', 'in:releve,mission,hors_application'],
            'source_id' => ['nullable', 'uuid'],
            'amount_xaf' => ['required', 'integer', 'min:1', 'max:10000000'],
            'earned_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$jour],
            'reason' => ['required', 'string', 'min:2', 'max:160'],
        ], [
            'earned_on.before_or_equal' => 'La date du gain ne peut pas être dans le futur.',
        ])->validate();

        return DB::transaction(function () use ($acteur, $donnees): RelayPayoutCredit {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('decider'), 403);
            User::query()->lockForUpdate()->findOrFail($donnees['relay_id']);

            return $this->enregistrerGainInterne(
                $agent,
                $donnees['relay_id'],
                $donnees['kind'] ?? 'hors_application',
                $donnees['source_id'] ?? null,
                (int) $donnees['amount_xaf'],
                $donnees['earned_on'],
                trim($donnees['reason']),
            );
        }, 3);
    }

    public function enregistrerGainInterne(
        User $agent,
        string $relayId,
        string $kind,
        ?string $sourceId,
        int $amountXaf,
        string $earnedOn,
        string $reason,
    ): RelayPayoutCredit {
        if ($sourceId !== null && RelayPayoutCredit::query()->actifs()->where('kind', $kind)->where('source_id', $sourceId)->exists()) {
            throw ValidationException::withMessages(['source_id' => 'Ce gain a déjà été crédité.']);
        }
        $credit = new RelayPayoutCredit;
        $credit->relay_id = $relayId;
        $credit->kind = $kind;
        $credit->source_id = $sourceId;
        $credit->amount_xaf = $amountXaf;
        $credit->earned_on = Carbon::parse($earnedOn);
        $credit->reason = mb_substr(trim($reason), 0, 160);
        $credit->recorded_by = $agent->id;
        $credit->save();

        activity('paie')->causedBy($agent)->performedOn($credit)->event('gain_ajoute')
            ->withProperties(['relais' => $relayId, 'montant' => $amountXaf, 'genre' => $kind])->log('Gain relais enregistré');

        return $credit;
    }

    /** @param array<string,mixed> $champs */
    public function enregistrerVersement(User $acteur, array $champs): RelayPayoutTransfer
    {
        $jour = now('Africa/Brazzaville')->toDateString();
        $donnees = Validator::make($champs, [
            'relay_id' => ['required', 'uuid'],
            'amount_xaf' => ['required', 'integer', 'min:1', 'max:10000000'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$jour],
            'reference' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'paid_on.before_or_equal' => 'La date du versement ne peut pas être dans le futur.',
        ])->validate();

        return DB::transaction(function () use ($acteur, $donnees): RelayPayoutTransfer {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('decider'), 403);
            $relais = User::query()->lockForUpdate()->findOrFail($donnees['relay_id']);

            $bilan = $this->solde($relais->id);
            if ((int) $donnees['amount_xaf'] > $bilan['solde']) {
                throw ValidationException::withMessages([
                    'amount_xaf' => 'Le versement ne peut pas dépasser le reste dû ('.$bilan['solde'].' FCFA). Aucune avance n’est permise.',
                ]);
            }

            $versement = new RelayPayoutTransfer;
            $versement->relay_id = $relais->id;
            $versement->amount_xaf = (int) $donnees['amount_xaf'];
            $versement->paid_on = Carbon::parse($donnees['paid_on']);
            $versement->reference = isset($donnees['reference']) && trim((string) $donnees['reference']) !== '' ? trim((string) $donnees['reference']) : null;
            $versement->note = isset($donnees['note']) && trim((string) $donnees['note']) !== '' ? trim((string) $donnees['note']) : null;
            $versement->recorded_by = $agent->id;
            $versement->save();

            activity('paie')->causedBy($agent)->performedOn($versement)->event('versement_enregistre')
                ->withProperties(['relais' => $relais->id, 'montant' => $versement->amount_xaf])->log('Versement Mobile Money noté');

            return $versement;
        }, 3);
    }

    public function annulerGain(User $acteur, string $creditId, string $motif): void
    {
        $valide = Validator::make(['motif' => trim($motif)], ['motif' => 'required|string|min:2|max:200'])->validate()['motif'];
        DB::transaction(function () use ($acteur, $creditId, $valide): void {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('decider'), 403);
            $credit = RelayPayoutCredit::query()->lockForUpdate()->findOrFail($creditId);
            abort_unless($credit->cancelled_at === null, 409);
            User::query()->lockForUpdate()->findOrFail($credit->relay_id);

            $bilan = $this->solde($credit->relay_id);
            if ($bilan['solde'] - $credit->amount_xaf < 0) {
                throw ValidationException::withMessages([
                    'motif' => 'Impossible d’annuler ce gain : un versement déjà noté le couvre. Annulez d’abord le versement correspondant.',
                ]);
            }

            $credit->cancelled_at = now();
            $credit->cancelled_by = $agent->id;
            $credit->cancel_reason = $valide;
            $credit->save();

            activity('paie')->causedBy($agent)->performedOn($credit)->event('gain_annule')
                ->withProperties(['relais' => $credit->relay_id, 'montant' => $credit->amount_xaf])->log('Gain relais annulé');
        }, 3);
    }

    public function annulerVersement(User $acteur, string $transferId, string $motif): void
    {
        $valide = Validator::make(['motif' => trim($motif)], ['motif' => 'required|string|min:2|max:200'])->validate()['motif'];
        DB::transaction(function () use ($acteur, $transferId, $valide): void {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('decider'), 403);
            $versement = RelayPayoutTransfer::query()->lockForUpdate()->findOrFail($transferId);
            abort_unless($versement->cancelled_at === null, 409);
            User::query()->lockForUpdate()->findOrFail($versement->relay_id);

            $versement->cancelled_at = now();
            $versement->cancelled_by = $agent->id;
            $versement->cancel_reason = $valide;
            $versement->save();

            activity('paie')->causedBy($agent)->performedOn($versement)->event('versement_annule')
                ->withProperties(['relais' => $versement->relay_id, 'montant' => $versement->amount_xaf])->log('Versement annulé');
        }, 3);
    }
}
