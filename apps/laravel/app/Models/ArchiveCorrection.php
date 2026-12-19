<?php

namespace App\Models;

use Database\Factories\ArchiveCorrectionFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['reason'])]
class ArchiveCorrection extends Model
{
    /** @use HasFactory<ArchiveCorrectionFactory> */
    use HasFactory,HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['reason' => 'encrypted', 'decided_at' => 'datetime'];
    }

    /** @return BelongsTo<ArchiveGrant,$this> */
    public function autorisation(): BelongsTo
    {
        return $this->belongsTo(ArchiveGrant::class, 'archive_grant_id');
    }

    /** @return BelongsTo<ArchiveGrant,$this> */
    public function remplacement(): BelongsTo
    {
        return $this->belongsTo(ArchiveGrant::class, 'replacement_grant_id');
    }

    public const REPONSES = [
        'contact' => 'L’école demande une vérification complémentaire. Contactez son secrétariat.',
        'maintenu' => 'L’école maintient le document. Vous pouvez lui demander de réexaminer sa décision.',
        'remplace' => 'L’école a autorisé un autre document et retiré le précédent.',
    ];

    public function tracer(User $acteur, string $geste, ?string $mandat = null): void
    {
        activity('scolarite')->performedOn($this)->causedBy($acteur)->event($geste)
            ->withProperties(['mandat' => $mandat, 'decision' => $this->decision])->log('Correction d’archive');
    }
}
