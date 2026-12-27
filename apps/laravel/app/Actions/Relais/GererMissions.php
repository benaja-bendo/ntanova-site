<?php

namespace App\Actions\Relais;

use App\Models\Campus;
use App\Models\RelayMission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Les visites payées sont éteintes : aucune adresse ne mène ici. La règle reste écrite pour l'historique, dont les gains comptent toujours. */
final class GererMissions
{
    public function __construct(private GererPaieRelais $paie) {}

    /** @param array<string,mixed> $champs */
    public function confier(User $acteur, array $champs): RelayMission
    {
        $donnees = Validator::make($champs, [
            'relay_id' => ['required', 'uuid'],
            'campus_id' => ['nullable', 'uuid'],
            'city' => ['required', 'string', 'max:120'],
            'sector' => ['nullable', 'string', 'max:160'],
            'title' => ['required', 'string', 'max:160'],
            'instructions' => ['nullable', 'string', 'max:600'],
            'amount_xaf' => ['required', 'integer', 'min:0', 'max:10000000'],
        ])->validate();

        return DB::transaction(function () use ($acteur, $donnees): RelayMission {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('decider'), 403);
            $relais = User::query()->sharedLock()->findOrFail($donnees['relay_id']);
            if (! $relais->estRelais()) {
                throw ValidationException::withMessages(['relay_id' => 'Ce compte n’est pas un relais actif.']);
            }
            if (! empty($donnees['campus_id'])) {
                Campus::query()->ouvert()->findOrFail($donnees['campus_id']);
            }

            $mission = new RelayMission;
            $mission->relay_id = $relais->id;
            $mission->campus_id = $donnees['campus_id'] ?? null;
            $mission->city = trim($donnees['city']);
            $mission->sector = isset($donnees['sector']) && trim((string) $donnees['sector']) !== '' ? trim((string) $donnees['sector']) : null;
            $mission->title = trim($donnees['title']);
            $mission->instructions = isset($donnees['instructions']) && trim((string) $donnees['instructions']) !== '' ? trim((string) $donnees['instructions']) : null;
            $mission->amount_xaf = (int) $donnees['amount_xaf'];
            $mission->status = 'ouverte';
            $mission->assigned_by = $agent->id;
            $mission->save();

            activity('relais')->causedBy($agent)->performedOn($mission)->event('mission_confiee')
                ->withProperties(['relais' => $relais->id, 'montant' => $mission->amount_xaf])->log('Visite confiée à un relais');

            return $mission;
        }, 3);
    }

    public function clore(User $acteur, string $missionId, string $statut, ?string $note = null): RelayMission
    {
        Validator::make(['status' => $statut, 'note' => $note], [
            'status' => ['required', 'in:terminee,impossible,annulee'],
            'note' => ['nullable', 'string', 'max:500'],
        ])->validate();

        return DB::transaction(function () use ($acteur, $missionId, $statut, $note): RelayMission {
            $agent = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('decider'), 403);
            $mission = RelayMission::query()->lockForUpdate()->findOrFail($missionId);
            abort_unless($mission->status === 'ouverte', 409);

            $mission->status = $statut;
            $mission->closed_by = $agent->id;
            $mission->closed_at = now();
            $mission->close_note = $note !== null && trim($note) !== '' ? trim($note) : null;
            $mission->save();

            // Règle du 12-13/11 : seule une mission validée « terminée » est créditée au montant fixé ; « Je n'ai pas pu » n'est pas payée.
            if ($statut === 'terminee' && $mission->amount_xaf > 0) {
                $this->paie->enregistrerGainInterne(
                    $agent,
                    $mission->relay_id,
                    'mission',
                    $mission->id,
                    $mission->amount_xaf,
                    now('Africa/Brazzaville')->toDateString(),
                    'Visite : '.$mission->title,
                );
            }

            activity('relais')->causedBy($agent)->performedOn($mission)->event('mission_'.$statut)
                ->withProperties(['relais' => $mission->relay_id, 'montant' => $statut === 'terminee' ? $mission->amount_xaf : 0])
                ->log('Visite close');

            return $mission;
        }, 3);
    }
}
