<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lien traçable entre un site NTanova et une entrée d'un référentiel externe.
 * Un site peut porter plusieurs codes externes ; révoquer un lien n'efface jamais le site.
 */
#[Fillable([
    'campus_id', 'external_registry_entry_id', 'source', 'external_code',
    'match_type', 'confirmed_by', 'confirmed_at', 'revoked_at', 'note',
])]
class CampusExternalLink extends Model
{
    use HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'confirmed_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Campus, $this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** @return BelongsTo<ExternalRegistryEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(ExternalRegistryEntry::class, 'external_registry_entry_id');
    }
}
