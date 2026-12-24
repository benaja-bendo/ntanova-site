<?php

namespace App\Models;

use Database\Factories\PageConfirmationFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Le oui de l'école à sa page : la direction l'a donné dans son espace, ou NTanova l'a noté pour une école sans compte.
 *
 * @property string|null $membership_id
 * @property string|null $page_fingerprint La version de la page que ce oui couvre aujourd'hui.
 * @property list<string> $carried_by Les directions dont les changements ont prolongé ce oui.
 * @property array{fonction:string,canal:string,nom:string|null,trace:string|null}|null $evidence
 * @property Carbon $confirmed_at
 * @property Carbon|null $closed_at
 */
#[Hidden(['evidence', 'closed_reason', 'fingerprint', 'page_fingerprint'])]
class PageConfirmation extends Model
{
    /** @use HasFactory<PageConfirmationFactory> */
    use HasFactory,HasUuids;

    public const NOTE = 'ntanova';

    protected $attributes = ['source' => 'espace_ecole', 'carried_by' => '[]'];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime', 'closed_at' => 'datetime', 'evidence' => 'encrypted:array', 'closed_reason' => 'encrypted', 'carried_by' => 'array'];
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** Le jour du oui, à Brazzaville. */
    public function jour(): string
    {
        return $this->confirmed_at->timezone('Africa/Brazzaville')->toDateString();
    }

    /** NTanova l'a noté pour l'école : il n'est pas passé par son espace. */
    public function note(): bool
    {
        return $this->source === self::NOTE;
    }
}
