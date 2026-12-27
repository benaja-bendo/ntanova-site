<?php

namespace App\Models;

use App\Support\ServicesScolaires;
use Database\Factories\AcademicResultFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Hidden(['score'])]
class AcademicResult extends Model
{
    /** @use HasFactory<AcademicResultFactory> */
    use HasFactory,HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['score' => 'encrypted', 'published_at' => 'datetime', 'withdrawn_at' => 'datetime'];
    }

    /** @return BelongsTo<Enrollment,$this> */
    public function inscription(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class, 'enrollment_id');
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

    /** @return BelongsTo<TeachingAssignment,$this> */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(TeachingAssignment::class, 'author_assignment_id');
    }

    /** @return BelongsTo<TeachingAssignment,$this> */
    public function publication(): BelongsTo
    {
        return $this->belongsTo(TeachingAssignment::class, 'publisher_assignment_id');
    }

    protected $attributes = ['revision' => 1];

    /** @return HasOne<ResultCorrection,$this> */
    public function attente(): HasOne
    {
        return $this->hasOne(ResultCorrection::class)->where('status', 'attente');
    }

    /** @return HasMany<ResultCorrection,$this> */
    public function corrections(): HasMany
    {
        return $this->hasMany(ResultCorrection::class)->where('status', 'acceptee')->where('kind', 'note');
    }

    /** Celle qui vaut aujourd'hui. Une note retirée reste écrite, sans son chiffre, à côté de celle qui la suit.
     * @param  Builder<AcademicResult>  $query
     */
    #[Scope]
    protected function enVigueur(Builder $query): void
    {
        $query->whereNull('withdrawn_at');
    }

    /** @param Builder<AcademicResult> $query */
    #[Scope]
    protected function communiques(Builder $query, Enrollment $inscription): void
    {
        if (! ServicesScolaires::actif('professeur')) {
            $query->whereRaw('false');

            return;
        }
        $query->where('enrollment_id', $inscription->id)->whereNotNull('published_at')
            ->where('published_at', '<=', now())->with('groupe')->orderBy('subject')->orderBy('published_at');
    }

    public function tracer(User $acteur, TeachingAssignment $cours, string $geste, ?ResultCorrection $correction = null): void
    {
        activity('scolarite')->performedOn($this)->causedBy($acteur)->event($geste)
            ->withProperties(['affectation' => $cours->id, 'revision' => $this->revision, 'correction' => $correction?->id])
            ->log('Résultat du cours fictif');
    }
}
