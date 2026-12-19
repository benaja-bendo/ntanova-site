<?php

namespace App\Models;

use Database\Factories\SchoolOwnershipFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $revoked_at
 * @property Carbon|null $accepted_at
 */
#[Hidden(['evidence', 'revocation_reason'])]
class SchoolOwnership extends Model
{
    /** @use HasFactory<SchoolOwnershipFactory> */
    use HasFactory, HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['evidence' => 'encrypted', 'revocation_reason' => 'encrypted', 'verified_on' => 'date', 'accepted_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<Institution,$this> */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class)->withTrashed();
    }

    /** @return BelongsTo<User,$this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param Builder<SchoolOwnership> $query */
    #[Scope]
    protected function enExercice(Builder $query): void
    {
        $query->whereNotNull('accepted_at')->whereNull('revoked_at')
            ->whereHas('institution')->where(fn ($q) => $q->whereNull('campus_id')->orWhereHas('campus', fn ($s) => $s->ouvert()));
    }

    /** @param Builder<SchoolOwnership> $query */
    #[Scope]
    protected function concerne(Builder $query, string $ecole, ?string $site): void
    {
        $query->where('institution_id', $ecole)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site));
    }
}
