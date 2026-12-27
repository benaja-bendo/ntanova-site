<?php

namespace App\Actions\Scolarite;

use App\Models\AcademicGroup;
use App\Models\Enrollment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

/** Ce que l'école, l'élève et sa famille lisent d'un changement de classe. Jamais qui l'a fait : cela reste au journal. */
class ClassesDeLInscription
{
    /**
     * Le dernier changement de chaque inscription qui en a un.
     *
     * @param  Collection<int,string>  $inscriptions
     * @return Collection<array-key,array{avant:string,apres:string,le:Carbon}>
     */
    public function dernierChangement(Collection $inscriptions): Collection
    {
        $traces = Activity::query()->where('log_name', 'scolarite')->where('event', 'changer_classe')
            ->where('subject_type', (new Enrollment)->getMorphClass())->whereIn('subject_id', $inscriptions)
            ->orderBy('id')->get()->keyBy('subject_id');
        $groupes = AcademicGroup::query()->whereIn('id', $traces->flatMap(fn (Activity $trace) => $trace->properties->only(['de', 'vers'])->values()))->get()->keyBy('id');

        return $traces->mapWithKeys(fn (Activity $trace): array => [$trace->subject_id => [
            'avant' => $groupes[$trace->properties['de']]->classe(),
            'apres' => $groupes[$trace->properties['vers']]->classe(),
            'le' => Carbon::parse($trace->created_at),
        ]]);
    }
}
