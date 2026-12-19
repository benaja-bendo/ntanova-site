<?php

namespace App\Actions\Scolarite;

use App\Enums\PermissionEcole;
use App\Models\AcademicDocument;
use App\Models\AcademicLink;
use App\Models\ArchiveGrant;
use App\Models\User;
use App\Support\DatesScolaires;
use App\Support\ServicesScolaires;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AutoriserArchive
{
    public function __construct(private PerimetreScolaire $perimetre, private LienFamilial $famille) {}

    public function accorder(User $acteur, string $mandatId, string $siteId, string $idLien, string $idDocument, string $echeance): ArchiveGrant
    {
        ServicesScolaires::exiger('archives');

        return DB::transaction(function () use ($acteur, $mandatId, $siteId, $idLien, $idDocument, $echeance): ArchiveGrant {
            [$mandat] = $this->perimetre->exiger($acteur, $mandatId, $siteId, PermissionEcole::GererArchives);
            $lien = AcademicLink::query()->anciens()->where('campus_id', $siteId)->lockForUpdate()->findOrFail($idLien);
            $this->famille->verifierIndependance($acteur, $lien->inscription);
            $compte = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($lien->user_id);
            $document = AcademicDocument::query()->valides()->where('enrollment_id', $lien->enrollment_id)->lockForUpdate()->findOrFail($idDocument);
            abort_if($document->approved_by === $compte->id, 403);
            $fin = DatesScolaires::aMinuit($echeance);
            if (! $fin->isFuture()) {
                throw ValidationException::withMessages(['fin' => 'Indiquez le premier jour sans accès, après aujourd’hui.']);
            }
            $deja = ArchiveGrant::query()->where('academic_document_id', $document->id)->where('user_id', $compte->id)
                ->whereNull('revoked_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            if ($deja) {
                if ($deja->expires_at->eq($fin) && $deja->membership_id === $mandat->id) {
                    return $deja;
                }
                throw ValidationException::withMessages(['fin' => 'Ce document est déjà autorisé. Retirez d’abord la décision précédente pour modifier son échéance.']);
            }
            $acces = new ArchiveGrant;
            $acces->forceFill(['academic_document_id' => $document->id, 'enrollment_id' => $lien->enrollment_id,
                'academic_link_id' => $lien->id, 'user_id' => $compte->id, 'membership_id' => $mandat->id, 'granted_by' => $acteur->id,
                'granted_at' => now(), 'expires_at' => $fin])->save();
            $acces->tracer($acteur, 'autoriser_archive');

            return $acces;
        }, 3);
    }

    public function retirer(User $acteur, string $mandatId, string $siteId, string $id): void
    {
        ServicesScolaires::exiger('archives');
        DB::transaction(function () use ($acteur, $mandatId, $siteId, $id): void {
            $this->perimetre->exiger($acteur, $mandatId, $siteId, PermissionEcole::GererArchives);
            $acces = ArchiveGrant::query()->whereHas('inscription', fn ($i) => $i->where('campus_id', $siteId))->whereNull('revoked_at')
                ->lockForUpdate()->findOrFail($id);
            $this->famille->verifierIndependance($acteur, $acces->inscription);
            $acces->retirer($acteur);
        }, 3);
    }
}
