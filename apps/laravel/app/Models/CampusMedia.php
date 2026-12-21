<?php

namespace App\Models;

use Database\Factories\CampusMediaFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

#[Hidden(['storage_path', 'thumb_path', 'sha256', 'thumb_sha256'])]
class CampusMedia extends Model
{
    /** @use HasFactory<CampusMediaFactory> */
    use HasFactory, HasUuids;

    protected $table = 'campus_media';

    protected static function booted(): void
    {
        static::creating(function (self $media): void {
            $media->public_code ??= Str::lower(Str::random(16));
        });
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['taken_at' => 'datetime', 'retired_at' => 'datetime'];
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** @return BelongsTo<Institution,$this> */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    /** @param Builder<CampusMedia> $query */
    #[Scope]
    protected function actifs(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('retired_at'));
    }
}
