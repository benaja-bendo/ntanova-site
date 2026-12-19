<?php

namespace App\Models;

use Database\Factories\PageConfirmationFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** @property Carbon $confirmed_at */
class PageConfirmation extends Model
{
    /** @use HasFactory<PageConfirmationFactory> */
    use HasFactory,HasUuids;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime'];
    }
}
