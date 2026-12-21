<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Message de suivi chiffré dans un fil d'échange borné entre un visiteur connecté et un établissement.
 *
 * @property string $id
 * @property string $enquiry_id
 * @property string $sender_side
 * @property string $sender_user_id
 * @property string|null $membership_id
 * @property string $body
 * @property Carbon $created_at
 */
#[Hidden(['body', 'sender_user_id', 'membership_id'])]
class SchoolEnquiryMessage extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'body' => 'encrypted',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SchoolEnquiry, $this> */
    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(SchoolEnquiry::class, 'enquiry_id');
    }
}
