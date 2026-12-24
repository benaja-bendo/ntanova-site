<?php

namespace App\Models;

use Database\Factories\PublicRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property array<int,array{received_at:string,content:array<string,mixed>,late:bool}> $versions
 * @property array<string,mixed> $handling
 * @property Carbon $received_at
 * @property ?Carbon $opened_at
 * @property ?Carbon $spam_since
 * @property ?Carbon $closed_at
 * @property ?Carbon $replied_on
 * @property ?Carbon $notified_at
 */
#[Hidden(['key_hash', 'versions', 'handling'])]
class PublicRequest extends Model
{
    /** @use HasFactory<PublicRequestFactory> */
    use HasFactory;

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $attributes = ['state' => 'recue', 'row_version' => 1, 'current_revision' => 1, 'notice_attempts' => 0];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'versions' => 'encrypted:array', 'handling' => 'encrypted:array',
            'received_at' => 'datetime', 'opened_at' => 'datetime', 'closed_at' => 'datetime', 'spam_since' => 'datetime',
            'notice_due_at' => 'datetime', 'notified_at' => 'datetime', 'replied_on' => 'date',
        ];
    }

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class)->withTrashed();
    }

    public static function reference(string $nature): string
    {
        $prefixe = match ($nature) {
            'contact' => 'C','retrait' => 'R','absente','erreur' => 'A',
            default => throw new \InvalidArgumentException('Nature inconnue.'),
        };
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $prefixe.'-'.substr($code, 0, 4).'-'.substr($code, 4);
    }

    /** @return array<string,mixed> */
    public function contenu(): array
    {
        return $this->versions[$this->current_revision]['content'];
    }
}
