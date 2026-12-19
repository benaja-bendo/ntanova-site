<?php

namespace App\Models;

use Database\Factories\RelayApplicationFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['answer'])]
class RelayApplication extends Model
{
    /** @use HasFactory<RelayApplicationFactory> */
    use HasFactory,HasUuids;

    public const ETATS = ['attente' => 'En attente', 'retiree' => 'Candidature retirée', 'refusee' => 'Candidature refusée', 'acceptee' => 'Candidature acceptée', 'suspendue' => 'Accès suspendu'];

    protected $attributes = ['status' => 'attente', 'revision' => 1];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['answer' => 'encrypted', 'decided_at' => 'datetime'];
    }

    /** @return BelongsTo<User,$this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tracer(User $acteur, string $geste): void
    {
        activity('relais')->performedOn($this)->causedBy($acteur)->event($geste)
            ->withProperties(['revision' => $this->revision, 'etat' => $this->status])->log('Candidature de relais');
    }
}
