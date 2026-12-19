<?php

namespace App\Actions\Scolarite;

use App\Enums\PermissionEcole;
use App\Models\ArchiveCorrection;
use App\Models\ArchiveGrant;
use App\Models\User;
use App\Support\ServicesScolaires;
use Illuminate\Support\Facades\DB;

class CorrigerArchive
{
    public function __construct(private PerimetreScolaire $perimetre, private LienFamilial $famille) {}

    public function demander(User $compte, string $id, string $motif): ArchiveCorrection
    {
        ServicesScolaires::exiger('archives');

        return DB::transaction(function () use ($compte, $id, $motif): ArchiveCorrection {
            $acces = ArchiveGrant::query()->accessibles($compte)->lockForUpdate()->findOrFail($id);
            abort_unless($acces->expires_at->isFuture(), 404);
            $ouverte = $acces->attente()->first();
            if ($ouverte) {
                abort_unless($ouverte->reason === $motif, 409);

                return $ouverte;
            }
            $demande = new ArchiveCorrection;
            $demande->forceFill(['archive_grant_id' => $acces->id, 'reason' => $motif])->save();
            $demande->tracer($compte, 'demander_correction_archive');

            return $demande;
        }, 3);
    }

    /** Une réponse ne prolonge aucun droit. Un remplacement exige une autre autorisation déjà en vigueur. */
    public function repondre(User $acteur, string $mandatId, string $siteId, string $id, string $decision, ?string $remplacement): void
    {
        ServicesScolaires::exiger('archives');
        DB::transaction(function () use ($acteur, $mandatId, $siteId, $id, $decision, $remplacement): void {
            [$mandat] = $this->perimetre->exiger($acteur, $mandatId, $siteId, PermissionEcole::GererArchives);
            $demande = ArchiveCorrection::query()->whereHas('autorisation.inscription', fn ($i) => $i->where('campus_id', $siteId))
                ->lockForUpdate()->findOrFail($id);
            abort_if($demande->decided_at !== null, 409);
            $acces = ArchiveGrant::query()->lockForUpdate()->findOrFail($demande->archive_grant_id);
            $this->famille->verifierIndependance($acteur, $acces->inscription);
            abort_unless(isset(ArchiveCorrection::REPONSES[$decision]), 422);
            if ($decision === 'remplace') {
                $nouveau = ArchiveGrant::query()->valides()->where('user_id', $acces->user_id)
                    ->where('enrollment_id', $acces->enrollment_id)->where('academic_document_id', '!=', $acces->academic_document_id)
                    ->where('granted_at', '>=', $demande->created_at)->lockForUpdate()->findOrFail($remplacement);
                $demande->replacement_grant_id = $nouveau->id;
                if (! $acces->revoked_at && $acces->expires_at->isFuture()) {
                    $acces->retirer($acteur);
                }
            }
            $demande->decision = $decision;
            $demande->decided_by = $acteur->id;
            $demande->decided_at = now();
            $demande->save();
            $demande->tracer($acteur, 'repondre_correction_archive', $mandat->id);
        }, 3);
    }
}
