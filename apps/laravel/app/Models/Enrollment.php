<?php

namespace App\Models;

use Database\Factories\EnrollmentFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 */
class Enrollment extends Model
{
    /** @use HasFactory<EnrollmentFactory> */
    use HasFactory,HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class, 'campus_id');
    }

    /** @return BelongsTo<StudentRecord,$this> */
    public function dossier(): BelongsTo
    {
        return $this->belongsTo(StudentRecord::class, 'student_record_id');
    }

    /** @return BelongsTo<AcademicGroup,$this> */
    public function groupe(): BelongsTo
    {
        return $this->belongsTo(AcademicGroup::class, 'academic_group_id');
    }

    /** @param Builder<Enrollment> $query */
    #[Scope]
    protected function enCours(Builder $query): void
    {
        $query->whereNull('closed_at')->where('starts_at', '<=', now())->where('ends_at', '>', now())
            ->whereHas('campus', fn ($site) => $site->ouvert());
    }

    /** @param Builder<Enrollment> $query */
    #[Scope]
    protected function terminees(Builder $query): void
    {
        $query->where(fn ($q) => $q->whereNotNull('closed_at')->orWhere('ends_at', '<=', now()));
    }

    public function terminee(): bool
    {
        return $this->closed_at !== null || ! $this->ends_at->isFuture();
    }

    /** @return HasMany<AcademicDocument,$this> */
    public function documents(): HasMany
    {
        return $this->hasMany(AcademicDocument::class);
    }
}
