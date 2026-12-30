<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'status',
    'full_name',
    'national_id',
    'date_of_birth',
    'document_type',
    'document_reference',
    'submitted_at',
    'reviewed_at',
    'rejection_reason',
])]
#[Hidden(['national_id'])]
class IdentityVerification extends Model
{
    public const UNSUBMITTED = 'UNSUBMITTED';

    public const PENDING = 'PENDING';

    public const VERIFIED = 'VERIFIED';

    public const REJECTED = 'REJECTED';

    public const DOCUMENT_TYPES = ['NATIONAL_ID', 'PASSPORT', 'DRIVER_LICENSE', 'VOTER_ID'];

    protected function casts(): array
    {
        return [
            'national_id' => 'encrypted',
            'date_of_birth' => 'date',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Only the last four characters are ever shown back to a customer.
     */
    public function maskedNationalId(): string
    {
        $value = (string) $this->national_id;

        if ($value === '') {
            return '';
        }

        $digits = preg_replace('/\D/', '', $value) ?? '';

        return str_repeat('•', max(0, strlen($value) - 4)).substr($digits, -4);
    }
}
