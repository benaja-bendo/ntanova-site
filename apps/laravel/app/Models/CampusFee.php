<?php

namespace App\Models;

use App\Actions\Pages\FraisPublics;
use Database\Factories\CampusFeeFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Grille historique. Les nouveaux accords de la direction passent par PublicationAgreement. */
class CampusFee extends Model
{
    /** @use HasFactory<CampusFeeFactory> */
    use HasFactory, HasUuids;

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** @param Builder<CampusFee> $query */
    #[Scope]
    protected function actifs(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('retired_at'))->whereExists(CampusCycle::cycleActif($this->getTable()))
            ->where(fn (Builder $q) => $q->whereNull('program_id')->orWhereExists(
                CampusProgram::query()->actifs()->whereColumn('campus_programs.id', 'campus_fees.program_id')
            ));
    }

    public function texte(): string
    {
        return FraisPublics::texte(['annee' => $this->school_year ?? 'Année à confirmer'] + $this->ligne());
    }

    /** Ce tarif, écrit comme une ligne de grille.
     * @return array<string,mixed>
     */
    public function ligne(): array
    {
        return [
            'mode' => match (true) {
                $this->maximum === null => 'minimum',
                $this->maximum === $this->minimum => 'exact',
                default => 'fourchette',
            },
            'montant' => $this->minimum, 'maximum' => $this->maximum === $this->minimum ? null : $this->maximum, 'cycle' => $this->cycle,
            'classe' => $this->level_label, 'annee' => $this->school_year,
            'periode' => $this->period, 'detail' => $this->period_detail, 'mois' => $this->billed_months,
            'inscription' => $this->registration, 'reinscription' => $this->re_registration,
            'cantine' => $this->canteen, 'periode_cantine' => $this->canteen_period, 'conditions' => $this->note,
        ];
    }
}
