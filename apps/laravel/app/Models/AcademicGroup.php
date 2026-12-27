<?php

namespace App\Models;

use Database\Factories\AcademicGroupFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AcademicGroup extends Model
{
    /** @use HasFactory<AcademicGroupFactory> */
    use HasFactory,HasUuids;

    /** @return BelongsTo<Campus,$this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class, 'campus_id');
    }

    public function libelle(): string
    {
        return $this->school_year.' · '.$this->classe();
    }

    public function classe(): string
    {
        return $this->program.' · '.$this->label;
    }
}
