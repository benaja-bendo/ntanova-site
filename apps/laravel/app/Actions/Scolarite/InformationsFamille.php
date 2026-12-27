<?php

namespace App\Actions\Scolarite;

use App\Models\AcademicDocument;
use App\Models\AcademicLink;
use App\Models\AcademicResult;
use App\Models\AttendanceRecord;
use App\Models\User;

class InformationsFamille
{
    /** L'avis nomme le cours, jamais la note. Sa destination est contrôlée à chaque lecture. */
    public const CATEGORIES = [
        'documents' => 'Un document est disponible',
        'resultats' => 'Une note a été publiée',
        'presences' => 'Un appel est disponible',
    ];

    public function lien(User $compte, string $id): AcademicLink
    {
        return AcademicLink::query()->courants($compte, 'famille')
            ->with(['campus.institution', 'inscription.dossier', 'autorisationFamiliale'])->findOrFail($id);
    }

    /** @return list<array{titre:string,detail:string,url:string}> */
    public function avis(AcademicLink $lien): array
    {
        $messages = [];
        $droits = $lien->autorisationFamiliale;
        if ($droits->permet('documents')) {
            foreach ($droits->documents()->valides()->orderByDesc('approved_at')->get(['academic_documents.id', 'title']) as $doc) {
                $messages[] = $this->message($lien, 'documents', $doc->id, $doc->title);
            }
        }
        if ($droits->permet('resultats')) {
            foreach (AcademicResult::query()->communiques($lien->inscription)->withExists('corrections')->get() as $resultat) {
                $messages[] = $this->message($lien, 'resultats', $resultat->id, $resultat->subject.$resultat->classeDAvant($lien->inscription), match (true) {
                    $resultat->withdrawn_at !== null => 'Une note a été retirée',
                    (bool) $resultat->getAttribute('corrections_exists') => 'Une note a été corrigée',
                    default => null,
                });
            }
        }
        if ($droits->permet('presences')) {
            foreach (AttendanceRecord::query()->where('enrollment_id', $lien->enrollment_id)->with('groupe')->orderByDesc('lesson_on')->get(['id', 'lesson_on', 'subject', 'academic_group_id']) as $appel) {
                $messages[] = $this->message($lien, 'presences', $appel->id, $appel->subject.' · '.$appel->lesson_on->isoFormat('Do MMMM YYYY').$appel->classeDAvant($lien->inscription));
            }
        }

        return $messages;
    }

    public function lire(AcademicLink $lien, string $type, string $id): AcademicDocument|AcademicResult|AttendanceRecord
    {
        $droits = $lien->autorisationFamiliale;
        abort_unless($droits->permet($type), 404);

        return match ($type) {
            'documents' => $droits->documents()->valides()->findOrFail($id),
            'resultats' => AcademicResult::query()->communiques($lien->inscription)->findOrFail($id),
            'presences' => AttendanceRecord::query()->where('enrollment_id', $lien->enrollment_id)->findOrFail($id),
            default => abort(404),
        };
    }

    /** @return array{titre:string,detail:string,url:string} */
    private function message(AcademicLink $lien, string $type, string $id, string $detail, ?string $titre = null): array
    {
        return ['titre' => $titre ?? self::CATEGORIES[$type], 'detail' => $detail, 'url' => route('famille.avis', [$lien, $type, $id])];
    }
}
