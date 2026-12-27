<?php

namespace App\Actions\Scolarite;

use App\Enums\PermissionEcole;
use App\Models\AcademicDocument;
use App\Models\AcademicGroup;
use App\Models\AcademicLink;
use App\Models\ArchiveGrant;
use App\Models\Enrollment;
use App\Models\Institution;
use App\Models\StudentRecord;
use App\Models\User;
use App\Support\DatesScolaires;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GererInscription
{
    public function __construct(private PerimetreScolaire $perimetre, private LienFamilial $famille) {}

    public static function verifierAnnee(string $annee): void
    {
        if (! preg_match('/^([0-9]{4})-([0-9]{4})$/D', $annee, $parties) || (int) $parties[1] + 1 !== (int) $parties[2]) {
            throw ValidationException::withMessages(['annee' => 'Indiquez deux années consécutives, par exemple 2026-2027.']);
        }
    }

    /** @param array<string,mixed> $champs */
    public function inscrire(User $acteur, string $mandatId, string $siteId, array $champs): Enrollment
    {
        return DB::transaction(function () use ($acteur, $mandatId, $siteId, $champs): Enrollment {
            [$mandat,$site] = $this->perimetre->exiger($acteur, $mandatId, $siteId, PermissionEcole::PreparerDossier);
            self::verifierAnnee($champs['annee']);
            Institution::query()->lockForUpdate()->findOrFail($site->institution_id);
            $reference = strtoupper(trim($champs['reference']));
            $alias = Str::squish($champs['alias']);
            $dossier = StudentRecord::query()->where('institution_id', $site->institution_id)->where('reference', $reference)->lockForUpdate()->first();
            if ($dossier) {
                if (! ($champs['reinscription'] ?? false) || $dossier->alias !== $alias) {
                    throw ValidationException::withMessages(['reference' => 'Vérifiez la référence auprès de l’école. Pour une nouvelle inscription, confirmez le dossier existant.']);
                }
            } else {
                if ($champs['reinscription'] ?? false) {
                    throw ValidationException::withMessages(['reference' => 'Le dossier à réinscrire doit exister.']);
                }
                $dossier = new StudentRecord;
                $dossier->forceFill(['institution_id' => $site->institution_id, 'reference' => $reference, 'alias' => $alias])->save();
            }
            $groupe = AcademicGroup::query()->where('campus_id', $siteId)->where('school_year', $champs['annee'])
                ->where('program', Str::squish($champs['formation']))->where('label', Str::squish($champs['groupe']))->first();
            if (! $groupe) {
                $groupe = new AcademicGroup;
                $groupe->forceFill(['campus_id' => $siteId, 'school_year' => $champs['annee'], 'program' => Str::squish($champs['formation']), 'label' => Str::squish($champs['groupe'])])->save();
            }
            if (Enrollment::query()->where('student_record_id', $dossier->id)->where('academic_group_id', $groupe->id)->exists()) {
                throw ValidationException::withMessages(['reference' => 'Cette inscription existe déjà.']);
            }
            $inscription = new Enrollment;
            $inscription->forceFill(['institution_id' => $site->institution_id, 'campus_id' => $siteId, 'academic_group_id' => $groupe->id,
                'student_record_id' => $dossier->id, 'school_year' => $champs['annee'], 'prepared_by' => $acteur->id,
                'starts_at' => DatesScolaires::aMinuit($champs['debut']),
                'ends_at' => DatesScolaires::aMinuit($champs['fin'])])->save();
            activity('scolarite')->performedOn($inscription)->causedBy($acteur)->event('inscrire')
                ->withProperties(['mandat' => $mandat->id])->log('Inscription fictive');

            return $inscription;
        }, 3);
    }

    /** Seule la classe change : l'inscription, ses notes, ses documents et ses accès restent les mêmes. */
    public function changerDeClasse(User $acteur, string $mandatId, string $siteId, string $id, string $de, string $vers): void
    {
        DB::transaction(function () use ($acteur, $mandatId, $siteId, $id, $de, $vers): void {
            [$mandat] = $this->perimetre->exiger($acteur, $mandatId, $siteId, PermissionEcole::DeciderLien);
            $inscription = Enrollment::query()->where('campus_id', $siteId)->lockForUpdate()->findOrFail($id);
            abort_if($inscription->terminee(), 409);
            $this->famille->verifierIndependance($acteur, $inscription);
            $groupe = AcademicGroup::query()->where('campus_id', $siteId)->where('school_year', $inscription->school_year)->findOrFail($vers);
            // Un double appui ne laisse qu'une trace ; un écran dépassé ne défait pas le choix d'un collègue.
            if ($inscription->academic_group_id === $groupe->id) {
                return;
            }
            if ($inscription->academic_group_id !== $de) {
                throw ValidationException::withMessages(['vers' => 'La classe de cet élève vient de changer : '.$inscription->groupe->classe().'. Vérifiez, puis recommencez si besoin.']);
            }
            if (Enrollment::query()->where('student_record_id', $inscription->student_record_id)->where('academic_group_id', $groupe->id)->exists()) {
                throw ValidationException::withMessages(['vers' => 'Ce dossier a déjà eu une autre inscription dans cette classe. Choisissez une autre classe.']);
            }
            $inscription->academic_group_id = $groupe->id;
            $inscription->save();
            activity('scolarite')->performedOn($inscription)->causedBy($acteur)->event('changer_classe')
                ->withProperties(['mandat' => $mandat->id, 'de' => $de, 'vers' => $groupe->id])->log('Changement de classe');
        }, 3);
    }

    public function clore(User $acteur, string $mandatId, string $siteId, string $id): void
    {
        DB::transaction(function () use ($acteur, $mandatId, $siteId, $id): void {
            [$mandat] = $this->perimetre->exiger($acteur, $mandatId, $siteId, PermissionEcole::DeciderLien);
            $inscription = Enrollment::query()->where('campus_id', $siteId)->lockForUpdate()->findOrFail($id);
            abort_if($inscription->terminee(), 409);
            $liens = AcademicLink::query()->where('enrollment_id', $id)->whereIn('status', AcademicLink::OUVERTS)->orderBy('id')->lockForUpdate()->get();
            $this->famille->verifierIndependance($acteur, $inscription);
            $inscription->closed_at = now();
            $inscription->save();
            foreach ($liens as $lien) {
                $lien->retirer($acteur, 'termine');
            }
            activity('scolarite')->performedOn($inscription)->causedBy($acteur)->event('clore')
                ->withProperties(['mandat' => $mandat->id])->log('Fin de l’inscription');
        }, 3);
    }

    public function document(User $acteur, string $mandatId, string $siteId, string $id, string $titre, string $texte): AcademicDocument
    {
        return DB::transaction(function () use ($acteur, $mandatId, $siteId, $id, $titre, $texte): AcademicDocument {
            [$mandat] = $this->perimetre->exiger($acteur, $mandatId, $siteId, PermissionEcole::GererDocuments);
            $inscription = Enrollment::query()->where('campus_id', $siteId)->sharedLock()->findOrFail($id);
            $this->famille->verifierIndependance($acteur, $inscription);
            $document = new AcademicDocument;
            $document->forceFill(['enrollment_id' => $inscription->id, 'title' => $titre, 'body' => $texte, 'approved_by' => $acteur->id, 'approved_at' => now()])->save();
            activity('scolarite')->performedOn($document)->causedBy($acteur)->event('valider')
                ->withProperties(['mandat' => $mandat->id])->log('Document fictif validé');

            return $document;
        }, 3);
    }

    public function retirerDocument(User $acteur, string $mandatId, string $siteId, string $id): void
    {
        DB::transaction(function () use ($acteur, $mandatId, $siteId, $id): void {
            [$mandat] = $this->perimetre->exiger($acteur, $mandatId, $siteId, PermissionEcole::GererDocuments);
            $document = AcademicDocument::query()->valides()->whereHas('inscription', fn ($q) => $q->where('campus_id', $siteId))->lockForUpdate()->findOrFail($id);
            $this->famille->verifierIndependance($acteur, $document->inscription);
            $autorisations = ArchiveGrant::query()->where('academic_document_id', $document->id)->whereNull('revoked_at')
                ->where('expires_at', '>', now())->orderBy('id')->lockForUpdate()->get();
            foreach ($autorisations as $autorisation) {
                $autorisation->retirer($acteur);
            }
            $document->withdrawn_at = now();
            $document->save();
            activity('scolarite')->performedOn($document)->causedBy($acteur)->event('retirer_document')
                ->withProperties(['mandat' => $mandat->id])->log('Accès au document retiré');
        }, 3);
    }
}
