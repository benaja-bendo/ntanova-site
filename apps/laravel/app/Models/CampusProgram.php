<?php

namespace App\Models;

use Database\Factories\CampusProgramFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property list<string> $schedules
 * @property list<array<string,mixed>> $sessions
 */
#[Fillable(['campus_id', 'cycle', 'title', 'diploma', 'domain', 'domain_name', 'track', 'schedules', 'sessions',
    'duration', 'duration_unit', 'admission_level', 'selection', 'diploma_issuer', 'details_declared_on', 'public_code'])]
class CampusProgram extends Model
{
    /** @use HasFactory<CampusProgramFactory> */
    use HasFactory, HasUuids;

    protected $attributes = ['schedules' => '[]', 'sessions' => '[]', 'revision' => 1, 'source' => 'ntanova'];

    protected static function booted(): void
    {
        static::creating(function (self $formation): void {
            $formation->public_code ??= Str::lower(Str::random(16));
        });
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['schedules' => 'array', 'sessions' => 'array', 'duration' => 'float', 'retired_at' => 'datetime'];
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** @param Builder<CampusProgram> $query */
    #[Scope]
    protected function actifs(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('retired_at'))->whereExists(CampusCycle::cycleActif($this->getTable()));
    }
}
