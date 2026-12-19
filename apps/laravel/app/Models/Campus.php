<?php

namespace App\Models;

use App\Enums\Publication;
use App\Policies\CampusPolicy;
use Database\Factories\CampusFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property Publication $publication
 * @property Carbon|null $retired_at
 */
#[Fillable(['institution_id', 'label', 'publication', 'retired_at'])]
#[UsePolicy(CampusPolicy::class)]
class Campus extends Model
{
    /** @use HasFactory<CampusFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'publication' => Publication::class,
            'retired_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Institution, $this>
     */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    /**
     * Un site actif n'est ni dans la corbeille ni retiré (un brouillon est actif).
     *
     * @param  Builder<Campus>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('deleted_at'))
            ->where($this->qualifyColumn('publication'), '!=', Publication::Retiree->value);
    }

    public function isActive(): bool
    {
        return ! $this->trashed() && $this->publication !== Publication::Retiree;
    }

    /**
     * @return HasMany<SchoolMembership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(SchoolMembership::class);
    }
}
