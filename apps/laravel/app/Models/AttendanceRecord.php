<?php

namespace App\Models;

use Database\Factories\AttendanceRecordFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** @property Carbon $lesson_on */
class AttendanceRecord extends Model
{
    /** @use HasFactory<AttendanceRecordFactory> */
    use HasFactory,HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['present' => 'boolean', 'lesson_on' => 'date'];
    }

    /** @return BelongsTo<TeachingAssignment,$this> */
    public function cours(): BelongsTo
    {
        return $this->belongsTo(TeachingAssignment::class, 'teaching_assignment_id');
    }

    /** @return BelongsTo<AcademicGroup,$this> */
    public function groupe(): BelongsTo
    {
        return $this->belongsTo(AcademicGroup::class, 'academic_group_id');
    }

    /** Écrit seulement quand l'élève a changé de classe depuis. */
    public function classeDAvant(Enrollment $inscription): string
    {
        return $this->academic_group_id === $inscription->academic_group_id ? '' : ' · classe d’avant : '.$this->groupe->classe();
    }

    /** @return BelongsTo<Enrollment,$this> */
    public function inscription(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class, 'enrollment_id');
    }
}
