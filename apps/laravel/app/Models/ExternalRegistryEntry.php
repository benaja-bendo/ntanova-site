<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Entrée issue d'un référentiel externe (ex. annuaire général e-MEPPSA),
 * conservée avec sa provenance, son code brut et son statut de rapprochement.
 *
 * @property list<string> $granted_cycles
 * @property list<string> $functional_cycles
 * @property array<string,mixed>|null $raw_payload
 */
#[Fillable([
    'source', 'external_code', 'snapshot_date', 'name', 'normalized_name', 'department',
    'circonscription', 'arrondissement', 'quartier', 'address', 'school_type', 'zone',
    'granted_cycles', 'functional_cycles', 'source_url', 'status', 'campus_id', 'raw_payload',
])]
class ExternalRegistryEntry extends Model
{
    use HasUuids;

    public const SOURCE_MEPPSA = 'meppsa';

    public const STATUTS = [
        'importe' => 'Importé dans le catalogue',
        'lie' => 'Relié à un site NTanova existant',
        'a_arbitrer' => 'À arbitrer (doublon potentiel)',
        'exclu_candidat_libre' => 'Exclu (candidats libres)',
    ];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'snapshot_date' => 'date',
            'granted_cycles' => 'array',
            'functional_cycles' => 'array',
            'raw_payload' => 'array',
        ];
    }

    /** @return BelongsTo<Campus, $this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** @return HasMany<CampusExternalLink, $this> */
    public function links(): HasMany
    {
        return $this->hasMany(CampusExternalLink::class);
    }
}
