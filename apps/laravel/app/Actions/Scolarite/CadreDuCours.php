<?php

namespace App\Actions\Scolarite;

use App\Models\AcademicLink;
use App\Models\AttendanceRecord;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\StudentRecord;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Support\Enseignement;
use App\Support\ServicesScolaires;
use Illuminate\Database\Eloquent\Builder;

class CadreDuCours
{
    /** @return Builder<Enrollment> */
    public function liste(TeachingAssignment $cours, User $professeur): Builder
    {
        // Un changement de rôle ou un retrait volontaire ne fait pas disparaître le conflit d'intérêts.
        $liens = AcademicLink::query()->where('user_id', $professeur->id)->whereNotNull('verified_at')
            ->whereNotNull('enrollment_id')->select('enrollment_id');
        $proches = Enrollment::query()->whereIn('id', $liens)->select('student_record_id');

        return Enrollment::query()->enCours()->where('academic_group_id', $cours->academic_group_id)
            ->whereNotIn('student_record_id', $proches);
    }

    /** Combien d'élèves de ce cours n'ont ni présence ni absence aujourd'hui. */
    public function aPointer(TeachingAssignment $cours, User $professeur): int
    {
        return $this->liste($cours, $professeur)->whereNotIn('id', AttendanceRecord::query()
            ->where('academic_group_id', $cours->academic_group_id)->where('subject', $cours->subject)
            ->where('lesson_on', now('Africa/Brazzaville')->toDateString())->select('enrollment_id'))->count();
    }

    /** Les mêmes mots avant et après l'enregistrement ; appel.js les tient à jour pendant l'appel. */
    public static function direRestent(int $nombre): string
    {
        return $nombre === 0 ? 'Tous les élèves sont pointés.' : Enseignement::nombre($nombre, 'élève reste', 'élèves restent').' à pointer.';
    }

    /** Le cours que ce professeur donne encore, pour ce geste. Introuvable dès qu'il n'y a plus droit. */
    public function cours(User $acteur, string $affectation, string $geste): TeachingAssignment
    {
        ServicesScolaires::exiger('professeur');
        $cours = TeachingAssignment::query()->where('user_id', $acteur->id)->enCours()->sharedLock()->findOrFail($affectation);
        abort_unless($cours->permet($geste), 404);
        Campus::query()->ouvert()->sharedLock()->findOrFail($cours->groupe->campus_id);

        return $cours;
    }

    /** À appeler dans la transaction du geste. L'inscription est le verrou commun aux professeurs d'une matière.
     * @return array{TeachingAssignment,Enrollment}
     */
    public function verifier(User $acteur, string $affectation, string $id, string $geste): array
    {
        $cours = $this->cours($acteur, $affectation, $geste);
        $inscription = Enrollment::query()->where('academic_group_id', $cours->academic_group_id)->lockForUpdate()->findOrFail($id);
        StudentRecord::query()->sharedLock()->findOrFail($inscription->student_record_id);
        abort_unless($cours->ends_at->isFuture() && $this->liste($cours, $acteur)->whereKey($id)->exists(), 404);

        return [$cours, $inscription];
    }
}
