<?php

namespace App\Models;

use App\Enums\RoleEcole;
use Database\Factories\RepresentationRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property RoleEcole $role
 * @property list<array{texte:string,auteur:string,le:string}> $dialogue
 */
#[Hidden(['dialogue', 'verification_note'])]
class RepresentationRequest extends Model
{
    /** @use HasFactory<RepresentationRequestFactory> */
    use HasFactory, HasUuids;

    public const ETATS = ['envoyee' => 'En examen', 'precision' => 'À compléter', 'acceptee' => 'Vérification terminée', 'refusee' => 'Demande refusée', 'retiree' => 'Demande retirée'];

    public const OUVERTES = ['envoyee', 'precision'];

    protected $attributes = ['status' => 'envoyee', 'revision' => 1];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['role' => RoleEcole::class, 'dialogue' => 'encrypted:array', 'verification_note' => 'encrypted', 'verified_on' => 'date', 'decided_at' => 'datetime'];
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

    /** @return BelongsTo<SchoolInvitation,$this> */
    public function invitation(): BelongsTo
    {
        return $this->belongsTo(SchoolInvitation::class, 'school_invitation_id');
    }

    /** @param Builder<RepresentationRequest> $query */
    #[Scope]
    protected function ouvertes(Builder $query): void
    {
        $query->whereIn('status', self::OUVERTES);
    }

    /** L'accès né de cette demande mène encore à l'école : la même règle que la porte d'entrée, espace fermé compris. */
    public function ouvreEncore(): bool
    {
        $acces = $this->invitation?->membership;

        return $acces !== null && SchoolMembership::query()->disponibles($acces->user)->whereKey($acces->id)->exists();
    }

    public function tracer(User $acteur, string $geste): void
    {
        activity('representation')->performedOn($this)->causedBy($acteur)->event($geste)
            ->withProperties(['site' => $this->campus_id, 'role' => $this->role->value, 'revision' => $this->revision])->log('Représentation de l’école');
    }
}
