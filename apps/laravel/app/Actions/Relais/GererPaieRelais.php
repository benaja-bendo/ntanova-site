<?php

namespace App\Actions\Relais;

use App\Actions\Pages\FraisPublics;
use App\Models\RelayPayoutCredit;
use App\Models\RelayPayoutTransfer;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Le reste est toujours « gagné moins versé ». Rien ne s'efface : une erreur s'annule avec motif. */
final class GererPaieRelais
{
    private const MONTANT = [
        'amount_xaf.required' => 'Écris le montant en chiffres, par exemple 2000.', 'amount_xaf.integer' => 'Écris le montant en chiffres, sans point ni virgule, par exemple 2000.',
        'amount_xaf.min' => 'Le montant doit être plus grand que zéro.', 'amount_xaf.max' => 'Ce montant dépasse 10 000 000 FCFA : vérifie les zéros.',
    ];

    private const MOTIF = ['motif.required' => 'Écris la raison : elle restera à côté de la ligne barrée.', 'motif.min' => 'Écris la raison en quelques mots.', 'motif.max' => 'La raison doit tenir en :max caractères.'];

    private const DEJA_SERVI = 'Ce formulaire a déjà servi : regarde l’historique avant de recommencer.';

    /** @return array{gagne:int,verse:int,solde:int} */
    public function solde(string $relayId): array
    {
        $gagne = (int) RelayPayoutCredit::query()->actifs()->where('relay_id', $relayId)->sum('amount_xaf');
        $verse = (int) RelayPayoutTransfer::query()->actifs()->where('relay_id', $relayId)->sum('amount_xaf');

        return ['gagne' => $gagne, 'verse' => $verse, 'solde' => $gagne - $verse];
    }

    /**
     * Ce que la confirmation redit avant d'écrire : le montant, le jour, et ce qu'il restera. Rien ne s'enregistre ici.
     *
     * @param  array<string,mixed>  $champs
     * @return array{relais:string, montant:int, jour:string, reference:?string, reste:int, deja:bool}
     */
    public function preparerVersement(array $champs): array
    {
        $donnees = $this->lireVersement($champs);
        $relais = User::query()->findOrFail($donnees['relay_id']);
        $reste = $this->solde($relais->id)['solde'];
        $this->refuserAvance((int) $donnees['amount_xaf'], $reste);

        return [
            'relais' => $relais->id, 'montant' => (int) $donnees['amount_xaf'], 'jour' => $donnees['paid_on'], 'reference' => $donnees['reference'] ?? null, 'reste' => $reste,
            'deja' => RelayPayoutTransfer::query()->actifs()->where('relay_id', $relais->id)->where('amount_xaf', $donnees['amount_xaf'])->whereDate('paid_on', $donnees['paid_on'])->exists(),
        ];
    }

    /** @param array<string,mixed> $champs */
    public function ajouterGain(User $acteur, array $champs): RelayPayoutCredit
    {
        $jour = now('Africa/Brazzaville')->toDateString();
        $donnees = Validator::make($champs, [
            'relay_id' => ['required', 'uuid'],
            'kind' => ['nullable', 'in:releve,hors_application'],
            'source_id' => ['nullable', 'uuid'],
            'amount_xaf' => ['required', 'integer', 'min:1', 'max:10000000'],
            'earned_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$jour],
            'reason' => ['required', 'string', 'min:2', 'max:160'],
            'envoi' => ['nullable', 'uuid'],
            'reste_lu' => ['nullable', 'integer'],
            'autre_gain' => ['nullable', 'boolean'],
        ], self::MONTANT + [
            'earned_on.required' => 'Indique la date du travail.',
            'earned_on.date_format' => 'Indique la date du travail.',
            'earned_on.before_or_equal' => 'La date du travail ne peut pas être dans le futur.',
            'reason.required' => $travail = 'Écris le travail fait, en quelques mots.',
            'reason.min' => $travail,
            'reason.max' => 'Le travail fait doit tenir en :max caractères.',
        ])->validate();

        return DB::transaction(function () use ($acteur, $donnees): RelayPayoutCredit {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('decider'), 403);
            User::query()->lockForUpdate()->findOrFail($donnees['relay_id']);
            $deja = isset($donnees['envoi']) ? RelayPayoutCredit::query()->find($donnees['envoi']) : null;
            if ($deja !== null) {
                $meme = $deja->relay_id === $donnees['relay_id'] && $deja->amount_xaf === (int) $donnees['amount_xaf'] && $deja->cancelled_at === null;

                return $meme ? $deja : throw ValidationException::withMessages(['amount_xaf' => self::DEJA_SERVI]);
            }
            if (isset($donnees['reste_lu'])) {
                $this->refuserResteChange((int) $donnees['reste_lu'], $this->solde($donnees['relay_id'])['solde'], 'Relis avant d’ajouter ce gain.');
                if (! ($donnees['autre_gain'] ?? false) && $this->gainIdentique($donnees)) {
                    throw ValidationException::withMessages(['autre_gain' => 'Tu as déjà noté ce gain : même montant, même jour, même travail.']);
                }
            }

            return $this->enregistrerGainInterne(
                $agent,
                $donnees['relay_id'],
                $donnees['kind'] ?? 'hors_application',
                $donnees['source_id'] ?? null,
                (int) $donnees['amount_xaf'],
                $donnees['earned_on'],
                trim($donnees['reason']),
                $donnees['envoi'] ?? null,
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
        ?string $envoi = null,
    ): RelayPayoutCredit {
        if ($sourceId !== null && RelayPayoutCredit::query()->actifs()->where('kind', $kind)->where('source_id', $sourceId)->exists()) {
            throw ValidationException::withMessages(['source_id' => 'Ce gain a déjà été crédité.']);
        }
        // Annulé ou non, le gain calculé par l'ancien site reste le seul de son relevé.
        if ($kind === 'releve' && $sourceId !== null && RelayPayoutCredit::query()->where('origin', RelayPayoutCredit::CALCUL_ANCIEN)->where('source_id', $sourceId)->exists()) {
            throw ValidationException::withMessages(['source_id' => 'Ce relevé a déjà été compté sur l’ancien site.']);
        }
        $credit = new RelayPayoutCredit;
        if ($envoi !== null) {
            $credit->id = $envoi;
        }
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
        $donnees = $this->lireVersement($champs);

        return DB::transaction(function () use ($acteur, $donnees): RelayPayoutTransfer {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('decider'), 403);
            $relais = User::query()->lockForUpdate()->findOrFail($donnees['relay_id']);

            // Le même envoi reçu deux fois : le premier versement répond pour les deux.
            $deja = isset($donnees['envoi']) ? RelayPayoutTransfer::query()->find($donnees['envoi']) : null;
            if ($deja !== null) {
                $meme = $deja->relay_id === $relais->id && $deja->amount_xaf === (int) $donnees['amount_xaf'] && $deja->cancelled_at === null;

                return $meme ? $deja : throw ValidationException::withMessages(['amount_xaf' => self::DEJA_SERVI]);
            }
            $reste = $this->solde($relais->id)['solde'];
            $this->refuserAvance((int) $donnees['amount_xaf'], $reste);
            if (isset($donnees['reste_lu'])) {
                $this->refuserResteChange((int) $donnees['reste_lu'], $reste, 'Relis avant de noter.');
            }

            $versement = new RelayPayoutTransfer;
            if (isset($donnees['envoi'])) {
                $versement->id = $donnees['envoi'];
            }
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
        $valide = Validator::make(['motif' => trim($motif)], ['motif' => 'required|string|min:2|max:200'], self::MOTIF)->validate()['motif'];
        DB::transaction(function () use ($acteur, $creditId, $valide): void {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('decider'), 403);
            $credit = RelayPayoutCredit::query()->lockForUpdate()->findOrFail($creditId);
            if ($credit->cancelled_at !== null) {
                return; // Déjà annulé : la première raison reste.
            }
            User::query()->lockForUpdate()->findOrFail($credit->relay_id);

            $bilan = $this->solde($credit->relay_id);
            if ($bilan['solde'] - $credit->amount_xaf < 0) {
                throw ValidationException::withMessages([
                    'motif' => 'Impossible d’annuler ce gain : un versement déjà noté le couvre. Annule d’abord le versement correspondant.',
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
        $valide = Validator::make(['motif' => trim($motif)], ['motif' => 'required|string|min:2|max:200'], self::MOTIF)->validate()['motif'];
        DB::transaction(function () use ($acteur, $transferId, $valide): void {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('decider'), 403);
            $versement = RelayPayoutTransfer::query()->lockForUpdate()->findOrFail($transferId);
            if ($versement->cancelled_at !== null) {
                return; // Déjà annulé : la première raison reste.
            }
            User::query()->lockForUpdate()->findOrFail($versement->relay_id);

            $versement->cancelled_at = now();
            $versement->cancelled_by = $agent->id;
            $versement->cancel_reason = $valide;
            $versement->save();

            activity('paie')->causedBy($agent)->performedOn($versement)->event('versement_annule')
                ->withProperties(['relais' => $versement->relay_id, 'montant' => $versement->amount_xaf])->log('Versement annulé');
        }, 3);
    }

    /**
     * @param  array<string,mixed>  $champs
     * @return array<string,mixed>
     */
    private function lireVersement(array $champs): array
    {
        return Validator::make($champs, [
            'relay_id' => ['required', 'uuid'],
            'amount_xaf' => ['required', 'integer', 'min:1', 'max:10000000'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Africa/Brazzaville')->toDateString()],
            'reference' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:500'],
            'envoi' => ['nullable', 'uuid'],
            'reste_lu' => ['nullable', 'integer'],
        ], self::MONTANT + [
            'paid_on.required' => 'Indique la date du versement.',
            'paid_on.date_format' => 'Indique la date du versement.',
            'paid_on.before_or_equal' => 'La date du versement ne peut pas être dans le futur.',
            'reference.max' => 'Le numéro de transaction doit tenir en :max caractères.',
        ])->validate();
    }

    /** La page portait un reste : s'il n'est plus le même, une autre écriture est passée depuis, peut-être celle-ci. */
    private function refuserResteChange(int $lu, int $reste, string $suite): void
    {
        if ($lu !== $reste) {
            throw ValidationException::withMessages(['amount_xaf' => 'Le reste a changé pendant ta lecture : il est de '.FraisPublics::argent($reste).'. '.$suite]);
        }
    }

    /** @param array<string,mixed> $donnees */
    private function gainIdentique(array $donnees): bool
    {
        return RelayPayoutCredit::query()->actifs()->where('kind', 'hors_application')->where('relay_id', $donnees['relay_id'])
            ->where('amount_xaf', $donnees['amount_xaf'])->whereDate('earned_on', $donnees['earned_on'])
            ->whereRaw('lower(reason) = ?', [mb_strtolower(trim($donnees['reason']))])->exists();
    }

    private function refuserAvance(int $montant, int $reste): void
    {
        if ($montant > $reste) {
            throw ValidationException::withMessages(['amount_xaf' => $reste > 0
                ? 'Il reste '.FraisPublics::argent($reste).' à verser : tu ne peux pas noter plus.'
                : 'Il ne reste rien à verser à ce relais.']);
        }
    }
}
