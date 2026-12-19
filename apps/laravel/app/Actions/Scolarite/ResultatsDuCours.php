<?php

namespace App\Actions\Scolarite;

use App\Models\AcademicResult;
use App\Models\Enrollment;
use App\Models\TeachingAssignment;
use App\Support\ServicesScolaires;
use Illuminate\Support\Collection;

class ResultatsDuCours
{
    /** @param Collection<int,string> $inscriptions
     * @return Collection<string,AcademicResult>
     */
    public function pourLeProfesseur(TeachingAssignment $cours, Collection $inscriptions): Collection
    {
        if (! array_intersect(['saisir', 'publier', 'corriger', 'valider'], $cours->permissions)) {
            return collect();
        }
        $brouillons = $cours->permet('saisir') || $cours->permet('publier');
        $corrections = $cours->permet('corriger') || $cours->permet('valider');

        return AcademicResult::query()->where('academic_group_id', $cours->academic_group_id)->where('subject', $cours->subject)
            ->whereIn('enrollment_id', $inscriptions)
            ->when(! $brouillons, fn ($q) => $q->whereNotNull('published_at'))
            ->when($corrections, fn ($q) => $q->with('attente'))
            ->get()->keyBy('enrollment_id');
    }

    /** @return array{matieres:Collection<int,string>,resultats:Collection<int,AcademicResult>} */
    public function pourEtudiant(Enrollment $inscription): array
    {
        if (! ServicesScolaires::actif('professeur')) {
            return ['matieres' => collect(), 'resultats' => collect()];
        }

        return [
            'matieres' => TeachingAssignment::query()->enCours()->where('academic_group_id', $inscription->academic_group_id)->distinct()->orderBy('subject')->pluck('subject'),
            'resultats' => AcademicResult::query()->communiques($inscription)->get(),
        ];
    }
}
