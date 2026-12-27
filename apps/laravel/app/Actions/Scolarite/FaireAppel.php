<?php

namespace App\Actions\Scolarite;

use App\Models\AttendanceRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class FaireAppel
{
    public function __construct(private CadreDuCours $cadre) {}

    /**
     * L'appel choisi à l'écran s'enregistre en une fois : un seul élève refusé, et rien n'est gardé.
     *
     * @param  array<string, bool>  $presents  Par inscription.
     */
    public function groupe(User $acteur, string $affectation, string $jour, array $presents): void
    {
        // Toujours dans le même ordre : deux appels croisés ne se bloquent pas.
        ksort($presents);
        try {
            DB::transaction(function () use ($acteur, $affectation, $jour, $presents): void {
                foreach ($presents as $id => $present) {
                    $this->handle($acteur, $affectation, $id, $jour, $present);
                }
            }, 3);
        } catch (ModelNotFoundException|NotFoundHttpException) {
            // Sans droit sur le cours, il reste introuvable. Sinon c'est un élève qui n'est plus dans la liste.
            $this->cadre->cours($acteur, $affectation, 'appel');
            throw ValidationException::withMessages(['liste' => 'La liste de la classe a changé pendant votre appel : rien n’est enregistré. Vos choix sont gardés pour les élèves encore là. Relisez, puis enregistrez de nouveau.']);
        }
    }

    public function handle(User $acteur, string $affectation, string $id, string $jour, bool $present): AttendanceRecord
    {
        return DB::transaction(function () use ($acteur, $affectation, $id, $jour, $present): AttendanceRecord {
            [$cours,$inscription] = $this->cadre->verifier($acteur, $affectation, $id, 'appel');
            if ($jour !== now('Africa/Brazzaville')->toDateString()) {
                throw ValidationException::withMessages(['jour' => 'Le jour a changé. Rechargez la liste pour l’appel du jour.']);
            }
            $cle = ['enrollment_id' => $inscription->id, 'academic_group_id' => $cours->academic_group_id, 'subject' => $cours->subject, 'lesson_on' => $jour];
            $appel = AttendanceRecord::query()->where($cle)->first();
            if ($appel) {
                abort_unless($appel->present === $present && $appel->teaching_assignment_id === $cours->id, 409);

                return $appel;
            }
            $appel = new AttendanceRecord;
            $appel->forceFill([...$cle, 'teaching_assignment_id' => $cours->id, 'present' => $present])->save();
            activity('scolarite')->performedOn($appel)->causedBy($acteur)->event('appel')
                ->withProperties(['affectation' => $cours->id])->log('Appel du jour');

            return $appel;
        }, 3);
    }
}
