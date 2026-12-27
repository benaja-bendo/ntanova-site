<?php

namespace App\Actions\Scolarite;

use App\Models\AcademicLink;
use App\Models\AcademicResult;
use App\Models\Enrollment;
use App\Models\TeachingAssignment;
use App\Support\ServicesScolaires;
use Illuminate\Support\Carbon;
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

        return AcademicResult::query()->enVigueur()->with('auteur')->where('academic_group_id', $cours->academic_group_id)->where('subject', $cours->subject)
            ->whereIn('enrollment_id', $inscriptions)
            ->when(! $brouillons, fn ($q) => $q->whereNotNull('published_at'))
            ->when($corrections, fn ($q) => $q->with('attente'))
            ->get()->keyBy('enrollment_id');
    }

    /**
     * Le jour du dernier retrait, pour les professeurs de ce cours : jamais le chiffre.
     *
     * @param  Collection<int,string>  $inscriptions
     * @return Collection<string,Carbon>
     */
    public function retraits(TeachingAssignment $cours, Collection $inscriptions): Collection
    {
        if (! array_intersect(['saisir', 'publier', 'corriger', 'valider'], $cours->permissions)) {
            return collect();
        }

        return AcademicResult::query()->whereNotNull('withdrawn_at')->where('academic_group_id', $cours->academic_group_id)
            ->where('subject', $cours->subject)->whereIn('enrollment_id', $inscriptions)->orderBy('withdrawn_at')->pluck('withdrawn_at', 'enrollment_id');
    }

    /** Qui lira la note, sans nommer personne : le professeur connaît déjà l'élève, pas ses parents.
     * @param  Collection<int,string>  $inscriptions
     * @return Collection<string,string>
     */
    public function lecteurs(Collection $inscriptions): Collection
    {
        $eleves = AcademicLink::query()->actifs('etudiant')->whereIn('enrollment_id', $inscriptions)->pluck('enrollment_id');
        $parents = AcademicLink::query()->actifs('famille')->whereIn('enrollment_id', $inscriptions)
            ->whereHas('autorisationFamiliale', fn ($q) => $q->whereJsonContains('permissions', 'resultats'))
            ->get(['enrollment_id', 'user_id'])->unique(fn (AcademicLink $lien) => $lien->enrollment_id.$lien->user_id)->countBy('enrollment_id');

        return $inscriptions->mapWithKeys(function (string $id) use ($eleves, $parents): array {
            $nombre = $parents->get($id, 0);

            return [$id => match (true) {
                $eleves->contains($id) && $nombre === 0 => 'L’élève la verra.',
                $eleves->contains($id) => $nombre === 1 ? 'L’élève et un parent la verront.' : 'L’élève et ses parents la verront.',
                $nombre > 0 => $nombre === 1 ? 'Un parent la verra.' : 'Ses parents la verront.',
                default => 'Personne ne la verra pour l’instant : aucun accès actif.',
            }];
        });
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
