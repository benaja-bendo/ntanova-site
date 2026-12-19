<?php

namespace App\Models;

use App\Support\ServicesScolaires;
use Database\Factories\FamilyAuthorizationFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property list<string> $permissions
 * @property Carbon $starts_at
 * @property Carbon $review_at
 * @property Carbon $ends_at
 */
class FamilyAuthorization extends Model
{
    /** @use HasFactory<FamilyAuthorizationFactory> */
    use HasFactory,HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['permissions' => 'array', 'starts_at' => 'datetime', 'review_at' => 'datetime', 'ends_at' => 'datetime', 'superseded_at' => 'datetime'];
    }

    /** @return BelongsTo<AcademicLink,$this> */
    public function lien(): BelongsTo
    {
        return $this->belongsTo(AcademicLink::class, 'academic_link_id');
    }

    public const DROITS = [
        'documents' => 'Documents choisis par l’école',
        'resultats' => 'Résultats communiqués pour cette inscription',
        'presences' => 'Appels de cette inscription',
    ];

    /** @return array<string,string> */
    public static function disponibles(): array
    {
        return ServicesScolaires::actif('professeur') ? self::DROITS : ['documents' => self::DROITS['documents']];
    }

    /** @return BelongsToMany<AcademicDocument,$this> */
    public function documents(): BelongsToMany
    {
        return $this->belongsToMany(AcademicDocument::class, 'family_documents')->withPivot('enrollment_id');
    }

    /** @param Builder<FamilyAuthorization> $query */
    #[Scope]
    protected function enCours(Builder $query): void
    {
        $query->whereNull('superseded_at')->where('starts_at', '<=', now())
            ->where('review_at', '>', now())->where('ends_at', '>', now());
    }

    public function permet(string $permission): bool
    {
        return ServicesScolaires::actif('famille') && isset(self::disponibles()[$permission])
            && in_array($permission, $this->permissions, true);
    }

    public function aReexaminer(): bool
    {
        return ! $this->review_at->isFuture() || ! $this->ends_at->isFuture();
    }
}
