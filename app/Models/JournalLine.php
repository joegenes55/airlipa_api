<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['journal_entry_id', 'account_code', 'side', 'amount'])]
class JournalLine extends Model
{
    public const DEBIT = 'DEBIT';

    public const CREDIT = 'CREDIT';

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
        ];
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
