<?php

namespace App\Models;

use Database\Factories\SchoolReportFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property-read bool $contacts_exists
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

    /** Ce que NTanova propose d'écrire en créant l'école. Ne vaut que jusqu'à la mise en ligne. */
    public const MESSAGE_CREATION = 'Merci. Ces renseignements servent à préparer la fiche de cette école. '.self::AVANT_PARUTION;

    public const AVANT_PARUTION = 'Elle sera relue avant de paraître.';

    protected $attributes = ['revision' => 1, 'status' => 'soumis'];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['evidence' => 'encrypted:array', 'dialogue' => 'encrypted:array'];
    }

    /** @return HasMany<SchoolReportPhoto,$this> */
    public function photos(): HasMany
    {
        return $this->hasMany(SchoolReportPhoto::class);
    }

    /** @return HasMany<SchoolReportContact,$this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(SchoolReportContact::class);
    }

    /** @return BelongsTo<User,$this> */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }
}
