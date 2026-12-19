<?php

namespace App\Models;

use Database\Factories\SchoolReportFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property array<string, mixed> $evidence
 * @property list<array{action:string,texte:string,le:string}> $dialogue
 */
#[Hidden(['evidence', 'dialogue'])]
class SchoolReport extends Model
{
    /** @use HasFactory<SchoolReportFactory> */
    use HasFactory, HasUuids;

    public const SOURCES = ['administration' => 'Ajout par NTanova', 'direction' => 'Déclaration de l’école', 'particulier' => 'Signalement', 'relais' => 'Relevé de terrain'];

    public const ETATS = ['soumis' => 'À examiner', 'precision' => 'Précision demandée', 'examen' => 'Vérification complémentaire', 'rattache' => 'École identifiée', 'refuse' => 'Refusé', 'retire' => 'Retiré'];

    public const TYPES = ['publique' => 'Publique', 'privee' => 'Privée', 'confessionnelle' => 'Confessionnelle', 'communautaire' => 'Communautaire', 'autre' => 'Autre', 'non_indique' => 'Je ne sais pas'];

    protected $attributes = ['revision' => 1, 'status' => 'soumis'];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['evidence' => 'encrypted:array', 'dialogue' => 'encrypted:array'];
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }
}
