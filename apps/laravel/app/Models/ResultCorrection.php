<?php

namespace App\Models;

use Database\Factories\ResultCorrectionFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['previous_score', 'proposed_score', 'reason'])]
class ResultCorrection extends Model
{
    /** @use HasFactory<ResultCorrectionFactory> */
    use HasFactory,HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['previous_score' => 'encrypted', 'proposed_score' => 'encrypted', 'reason' => 'encrypted', 'reviewed_at' => 'datetime'];
    }

    /** @return BelongsTo<AcademicResult,$this> */
    public function resultat(): BelongsTo
    {
        return $this->belongsTo(AcademicResult::class, 'academic_result_id');
    }

    /** @return BelongsTo<TeachingAssignment,$this> */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(TeachingAssignment::class, 'author_assignment_id');
    }

    /** @return BelongsTo<TeachingAssignment,$this> */
    public function validation(): BelongsTo
    {
        return $this->belongsTo(TeachingAssignment::class, 'reviewer_assignment_id');
    }

    protected $attributes = ['status' => 'attente', 'kind' => 'note'];

    public function retrait(): bool
    {
        return $this->kind === 'retrait';
    }

    public function recevable(): bool
    {
        return $this->status === 'attente' && $this->auteur()->enCours()->whereJsonContains('permissions', 'corriger')->exists();
    }
}
