<?php

namespace App\Models;

use App\Support\ServicesScolaires;
use Database\Factories\ArchiveGrantFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/** @property Carbon $expires_at */
class ArchiveGrant extends Model
{
    /** @use HasFactory<ArchiveGrantFactory> */
    use HasFactory,HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['granted_at' => 'datetime', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<AcademicDocument,$this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(AcademicDocument::class, 'academic_document_id');
    }

    /** @return BelongsTo<Enrollment,$this> */
    public function inscription(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class, 'enrollment_id');
    }

    /** @return BelongsTo<AcademicLink,$this> */
    public function lien(): BelongsTo
    {
        return $this->belongsTo(AcademicLink::class, 'academic_link_id');
    }

    /** @return BelongsTo<User,$this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    protected $attributes = ['revision' => 1];

    /** @param Builder<ArchiveGrant> $query */
    #[Scope]
    protected function valides(Builder $query): void
    {
        if (! ServicesScolaires::actif('archives')) {
            $query->whereRaw('false');

            return;
        }
        $query->where('granted_at', '<=', now())->where('expires_at', '>', now())->whereNull('revoked_at')
            ->whereHas('document', fn ($q) => $q->valides())->whereHas('lien', fn ($q) => $q->anciens());
    }

    /** @param Builder<ArchiveGrant> $query */
    #[Scope]
    protected function accessibles(Builder $query, User $compte): void
    {
        $query->valides()->where('user_id', $compte->id);
    }

    /** @return HasOne<ArchiveCorrection,$this> */
    public function attente(): HasOne
    {
        return $this->hasOne(ArchiveCorrection::class)->whereNull('decided_at');
    }

    public function retirer(User $acteur): void
    {
        $this->revoked_at = now();
        $this->revision++;
        $this->save();
        $this->tracer($acteur, 'retirer_archive');
    }

    public function tracer(User $acteur, string $geste): void
    {
        activity('scolarite')->performedOn($this)->causedBy($acteur)->event($geste)
            ->withProperties(['revision' => $this->revision])->log('Autorisation d’archive');
    }
}
