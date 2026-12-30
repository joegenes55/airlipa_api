<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'reference',
    'buyer_id',
    'seller_id',
    'title',
    'description',
    'amount',
    'platform_fee',
    'partner_fee',
    'tax',
    'seller_amount',
    'currency',
    'state',
    'version',
    'dimensions',
    'fee_policy',
    'courier_reference',
    'buyer_accepted_at',
    'seller_accepted_at',
    'funded_at',
    'dispatched_at',
    'delivered_at',
    'released_at',
    'settled_at',
    'cancelled_at',
    'funding_deadline',
    'acceptance_deadline',
    'dispute',
    'pre_dispute_state',
    'outcome_type',
    'last_action',
])]
class ProtectedPayment extends Model
{
    // Canonical aggregate states (AIR-ARCH-001 §6.3.3). The API uses the same
    // names the mobile engine uses so no screen has to translate between them.
    public const DRAFT = 'DRAFT';

    public const PAYMENT_PENDING = 'PAYMENT_PENDING';

    public const FUNDED_PROTECTED = 'FUNDED_PROTECTED';

    public const FULFILMENT_IN_PROGRESS = 'FULFILMENT_IN_PROGRESS';

    public const AWAITING_ACCEPTANCE = 'AWAITING_ACCEPTANCE';

    public const DISPUTE_FROZEN = 'DISPUTE_FROZEN';

    public const OUTCOME_COMMITTED = 'OUTCOME_COMMITTED';

    public const EXECUTION_PENDING = 'EXECUTION_PENDING';

    public const EXECUTION_EXCEPTION = 'EXECUTION_EXCEPTION';

    public const FUNDING_EXCEPTION = 'FUNDING_EXCEPTION';

    public const SETTLED = 'SETTLED';

    public const CANCELLED = 'CANCELLED';

    public const EXPIRED = 'EXPIRED';

    /** States where protected value may still exist. */
    public const OPEN_STATES = [
        self::DRAFT,
        self::PAYMENT_PENDING,
        self::FUNDED_PROTECTED,
        self::FULFILMENT_IN_PROGRESS,
        self::AWAITING_ACCEPTANCE,
        self::DISPUTE_FROZEN,
        self::OUTCOME_COMMITTED,
        self::EXECUTION_PENDING,
        self::EXECUTION_EXCEPTION,
        self::FUNDING_EXCEPTION,
    ];

    /** States the dashboard counts as "in progress". */
    public const ACTIVE_STATES = [
        self::DRAFT,
        self::PAYMENT_PENDING,
        self::FUNDED_PROTECTED,
        self::FULFILMENT_IN_PROGRESS,
        self::AWAITING_ACCEPTANCE,
        self::DISPUTE_FROZEN,
    ];

    public const OUTCOME_FULL_RELEASE = 'FULL_RELEASE';

    public const OUTCOME_FULL_REFUND = 'FULL_REFUND';

    public const OUTCOME_SPLIT = 'SPLIT';

    public const DISPUTE_REASONS = [
        'NOT_AS_DESCRIBED',
        'NEVER_ARRIVED',
        'DAMAGED',
        'WRONG_ITEM',
        'OTHER',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'platform_fee' => 'integer',
            'partner_fee' => 'integer',
            'tax' => 'integer',
            'seller_amount' => 'integer',
            'version' => 'integer',
            'dimensions' => 'array',
            'fee_policy' => 'array',
            'dispute' => 'array',
            'buyer_accepted_at' => 'datetime',
            'seller_accepted_at' => 'datetime',
            'funded_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'delivered_at' => 'datetime',
            'released_at' => 'datetime',
            'settled_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'funding_deadline' => 'datetime',
            'acceptance_deadline' => 'datetime',
        ];
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ProtectedPaymentEvent::class);
    }

    public function journalEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->state, self::OPEN_STATES, true);
    }

    public function isFunded(): bool
    {
        return in_array($this->state, [
            self::FUNDED_PROTECTED,
            self::FULFILMENT_IN_PROGRESS,
            self::AWAITING_ACCEPTANCE,
            self::DISPUTE_FROZEN,
        ], true);
    }

    /**
     * Amount still held for this agreement, derived from the ledger (not from the client).
     */
    public function heldAmount(): int
    {
        return app(\App\Services\LedgerService::class)->protectedHeld($this);
    }

    public function refundedAmount(): int
    {
        return (int) ($this->dispute['decision']['buyer_amount'] ?? 0)
            + ($this->outcome_type === self::OUTCOME_FULL_REFUND ? $this->amount : 0);
    }

    public function releasedAmount(): int
    {
        return (int) ($this->dispute['decision']['seller_net'] ?? 0)
            + ($this->outcome_type === self::OUTCOME_FULL_RELEASE ? $this->seller_amount : 0);
    }
}
