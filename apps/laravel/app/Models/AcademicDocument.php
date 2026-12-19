<?php

namespace App\Models;

use Database\Factories\AcademicDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Symfony\Component\HttpFoundation\Response;

#[Hidden(['body'])]
class AcademicDocument extends Model
{
    /** @use HasFactory<AcademicDocumentFactory> */
    use HasFactory,HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['body' => 'encrypted', 'approved_at' => 'datetime', 'withdrawn_at' => 'datetime'];
    }

    /** @return BelongsTo<Enrollment,$this> */
    public function inscription(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class, 'enrollment_id');
    }

    /** @param Builder<AcademicDocument> $query */
    #[Scope]
    protected function valides(Builder $query): void
    {
        $query->whereNull('withdrawn_at')->where('approved_at', '<=', now());
    }

    public function telecharger(User $beneficiaire, string $canal): Response
    {
        activity('scolarite')->performedOn($this)->causedBy($beneficiaire)->event('telecharger')->withProperties(['espace' => $canal])->log('Lecture d’un document');

        return response("SPÉCIMEN · DONNÉES FICTIVES\n".$this->title."\n\n".$this->body, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="document-fictif.txt"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
