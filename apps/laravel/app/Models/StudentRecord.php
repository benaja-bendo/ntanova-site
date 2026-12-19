<?php

namespace App\Models;

use Database\Factories\StudentRecordFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['alias', 'reference'])]
class StudentRecord extends Model
{
    /** @use HasFactory<StudentRecordFactory> */
    use HasFactory,HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['alias' => 'encrypted'];
    }

    /** @return BelongsTo<Institution,$this> */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class, 'institution_id');
    }
}
