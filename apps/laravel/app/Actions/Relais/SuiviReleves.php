<?php

namespace App\Actions\Relais;

use App\Actions\Rubriques\ProposerRubrique;
use App\Models\Campus;
use App\Models\SchoolReport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SuiviReleves
{
    /** La projection est volontairement limitée aux champs relisibles par l'auteur.
     * @return list<array<string,mixed>>
     */
    public function lire(User $auteur): array
    {
        $numeros = Campus::query()->publiques()->pluck('public_number', 'id');
        $actuels = SchoolReport::query()->where('origin', 'relais')->where('author_id', $auteur->id)
            ->with('photos:id,school_report_id,role')->withExists('contacts')->latest()->get();
        $surLaPage = ProposerRubrique::photosDeReleveEnLigne($actuels->pluck('campus_id')->filter()->unique()->values());
        $actuels = $actuels->map(function (SchoolReport $rapport) use ($numeros, $surLaPage): array {
            $preuve = $rapport->evidence;

            return $this->resume($preuve, [
                'id' => $rapport->request_id, 'nomEnseigne' => $rapport->school_name, 'typeEcole' => $rapport->kind,
                'statut' => match ($rapport->status) {
                    'rattache' => 'accepte','refuse','retire' => 'refuse','precision' => 'a_corriger',default => 'a_valider',
                },
                'messageAuRelais' => $this->message($rapport, $numeros->has($rapport->campus_id)),
                'campusId' => $rapport->campus_id, 'pageEnLigne' => $numeros->get($rapport->campus_id),
                'photos' => $rapport->photos->pluck('role')->all(),
                'photosSurLaPage' => $numeros->has($rapport->campus_id) ? $rapport->photos->whereIn('id', $surLaPage)->pluck('role')->values()->all() : [],
                'aContact' => (bool) $rapport->contacts_exists,
            ]);
        });
        // Les témoins historiques restent les originaux de l'import. Aucune réouverture d'une décision.
        $anciens = DB::table('field_submissions')->where('relay_id', $auteur->id)
            ->whereNotExists(fn ($requete) => $requete
                ->selectRaw('1')
                ->from('school_reports')
                ->where('field_submissions.origin', 'import')
                ->where('field_submissions.status', 'a_valider')
                ->where('school_reports.origin', 'relais')
                ->whereColumn('school_reports.request_id', 'field_submissions.id')
                ->whereColumn('school_reports.author_id', 'field_submissions.relay_id'))
            ->orderByDesc('received_at')->get()
            ->map(function (object $ancien) use ($numeros): array {
                $donnees = json_decode($ancien->payload, true, flags: JSON_THROW_ON_ERROR);

                return $this->resume([], [
                    'id' => $ancien->id, 'nomEnseigne' => $ancien->sign_name, 'typeEcole' => $donnees['school_kind'] ?? 'non_indique',
                    'niveaux' => $donnees['levels'] ?? [], 'type' => $donnees['kind'] ?? 'releve', 'statut' => $ancien->status,
                    'prisLe' => CarbonImmutable::parse($ancien->taken_at)->toISOString(),
                    'messageAuRelais' => $donnees['message_to_relay'] ?? null,
                    'campusId' => $ancien->campus_id, 'pageEnLigne' => $numeros->get($ancien->campus_id),
                    'position' => $ancien->latitude === null ? null : ['latitude' => (float) $ancien->latitude, 'longitude' => (float) $ancien->longitude],
                    'precisionM' => $ancien->accuracy_m === null ? null : (float) $ancien->accuracy_m,
                ]);
            });

        return $actuels->concat($anciens)->sortByDesc('prisLe')->values()->all();
    }

    /** Une fois la page en ligne, « elle sera relue avant de paraître » serait faux. */
    private function message(SchoolReport $rapport, bool $enLigne): ?string
    {
        $texte = collect($rapport->dialogue)->last()['texte'] ?? null;

        return $enLigne && $texte !== null
            ? (trim(str_replace([SchoolReport::MESSAGE_CREATION, SchoolReport::AVANT_PARUTION], '', $texte)) ?: null)
            : $texte;
    }

    /** @param array<string,mixed> $preuve
     * @param  array<string,mixed>  $proprietes
     * @return array<string,mixed>
     */
    private function resume(array $preuve, array $proprietes): array
    {
        $champs = ['type', 'prisLe', 'direction', 'repasser', 'programme', 'programmesVus', 'repere', 'numeroEnseigne', 'position', 'precisionM', 'corrigeReleveId'];
        $donnees = [];
        foreach ($champs as $cle) {
            $donnees[$cle] = $preuve[$cle] ?? null;
        }

        return $proprietes + $donnees + [
            'motif' => null, 'ficheLiaisonRemise' => false, 'contactConfirmeLe' => null, 'contactFonction' => null,
            'niveaux' => $preuve['niveaux'] ?? [], 'programmesEnPhoto' => $preuve['programmesEnPhoto'] ?? false,
            'formationsVues' => $preuve['formationsVues'] ?? [], 'photos' => [], 'aContact' => false,
        ];
    }
}
