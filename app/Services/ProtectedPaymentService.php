<?php

namespace App\Services;

use App\Exceptions\DomainRejection;
use App\Models\ProtectedPayment;
use App\Models\User;
use App\Support\Reference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Server-side Protected Payment lifecycle.
 *
 * The mobile app used to hold this state in memory. Here it is durable: every
 * command locks the agreement row, checks the caller's role, posts a balanced
 * journal for anything that moves money, bumps the aggregate version and records
 * an audit event. Anything that does not move money writes no journal.
 *
 * Sandbox boundary: the licensed partner is simulated. Funding debits the
 * caller's sandbox wallet, release/refund credit sandbox wallets. No operator,
 * bank or biller is contacted.
 */
class ProtectedPaymentService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly WalletService $wallet,
        private readonly AppNotificationService $notifications,
    ) {}

    /**
     * §6.7 fee disclosure: computed from the gross amount, integer arithmetic only.
     *
     * @return array{platform_fee: int, partner_fee: int, tax: int, seller_amount: int, fee_policy: array<string, mixed>}
     */
    public static function quote(int $amount): array
    {
        $policy = (array) config('airlipa.protected_payment.fee_policy');

        $platform = intdiv($amount * (int) $policy['platform_fee_bps'], 10_000);
        $partner = intdiv($amount * (int) $policy['partner_fee_bps'], 10_000);
        $tax = intdiv($amount * (int) $policy['tax_bps'], 10_000);

        return [
            'platform_fee' => $platform,
            'partner_fee' => $partner,
            'tax' => $tax,
            'seller_amount' => $amount - $platform - $partner - $tax,
            'fee_policy' => [
                'version' => $policy['version'],
                'platform_fee_bps' => (int) $policy['platform_fee_bps'],
                'partner_fee_bps' => (int) $policy['partner_fee_bps'],
                'tax_bps' => (int) $policy['tax_bps'],
            ],
        ];
    }

    /**
     * Create an agreement. Creating it records the buyer's acceptance — the seller
     * accepts from their own account, which is the only proof of their consent.
     */
    public function create(User $buyer, array $data): ProtectedPayment
    {
        if (! $buyer->identityIsVerified()) {
            throw new DomainRejection(
                'IDENTITY_REQUIRED',
                'Verify your identity before starting a protected payment.',
                422,
                'identity',
            );
        }

        $seller = $this->resolveSeller($buyer, $data);

        $amount = (int) $data['amount'];
        $minimum = (int) config('airlipa.protected_payment.min_amount');
        $maximum = (int) config('airlipa.protected_payment.max_amount');

        if ($amount < $minimum || $amount > $maximum) {
            throw new DomainRejection(
                'AMOUNT_OUT_OF_RANGE',
                sprintf(
                    'Protected payments run from TZS %s to TZS %s.',
                    number_format($minimum),
                    number_format($maximum),
                ),
                422,
                'amount',
            );
        }

        $open = ProtectedPayment::query()
            ->where('buyer_id', $buyer->id)
            ->whereIn('state', ProtectedPayment::OPEN_STATES)
            ->count();

        if ($open >= (int) config('airlipa.protected_payment.max_open_per_buyer')) {
            throw new DomainRejection(
                'TOO_MANY_OPEN_AGREEMENTS',
                'Finish or cancel an open agreement before starting another.',
                422,
            );
        }

        $quote = self::quote($amount);
        $acceptanceDays = (int) config('airlipa.protected_payment.acceptance_window_days');

        $payment = DB::transaction(function () use ($buyer, $seller, $data, $amount, $quote, $acceptanceDays): ProtectedPayment {
            $payment = ProtectedPayment::query()->create([
                'reference' => Reference::unique('PP', 'protected_payments', groups: 2),
                'buyer_id' => $buyer->id,
                'seller_id' => $seller->id,
                'title' => trim((string) $data['title']),
                'description' => isset($data['description']) ? trim((string) $data['description']) : null,
                'amount' => $amount,
                'platform_fee' => $quote['platform_fee'],
                'partner_fee' => $quote['partner_fee'],
                'tax' => $quote['tax'],
                'seller_amount' => $quote['seller_amount'],
                'currency' => (string) config('airlipa.currency'),
                'state' => ProtectedPayment::DRAFT,
                'version' => 1,
                'dimensions' => $this->dimensions([
                    'agreement' => 'OFFERED',
                    'terms_acceptance' => [[
                        'role' => 'BUYER',
                        'terms_version' => 1,
                        'channel' => 'APP',
                        'language' => 'en',
                        'accepted_at' => now()->toIso8601String(),
                    ]],
                ]),
                'fee_policy' => $quote['fee_policy'],
                'buyer_accepted_at' => now(),
                'acceptance_deadline' => now()->addDays($acceptanceDays),
                'last_action' => 'created',
            ]);

            $this->record($payment, $buyer, 'BUYER', 'created', 'NONE', ProtectedPayment::DRAFT,
                'Terms drafted and accepted by the buyer.');

            $this->notifications->send(
                $seller,
                'payment',
                'New protected payment',
                sprintf('%s wants to protect TZS %s for "%s". Open AirLipa to accept.', $buyer->name, number_format($amount), $payment->title),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '▣',
            );

            return $payment;
        });

        return $this->load($payment);
    }

    public function accept(
        User $actor,
        ProtectedPayment $payment,
        ?int $expectedVersion = null,
        string $channel = 'APP',
        string $language = 'en',
    ): ProtectedPayment {
        return DB::transaction(function () use ($actor, $payment, $expectedVersion, $channel, $language): ProtectedPayment {
            $payment = $this->lock($payment);
            $this->guardVersion($payment, $expectedVersion);
            $role = $this->roleFor($actor, $payment);

            if (! $payment->isOpen() || in_array($payment->state, [ProtectedPayment::CANCELLED, ProtectedPayment::EXPIRED], true)) {
                throw new DomainRejection('STATE_CONFLICT', 'These terms are no longer open for acceptance.');
            }

            $acceptance = $payment->dimensions['terms_acceptance'] ?? [];

            if (collect($acceptance)->contains(fn (array $entry): bool => ($entry['role'] ?? null) === $role)) {
                return $payment; // Re-acceptance has no financial effect and consumes no version.
            }

            if ($role === 'SELLER' && ! $actor->identityIsVerified()) {
                throw new DomainRejection(
                    'IDENTITY_REQUIRED',
                    'Verify your identity before accepting a protected payment.',
                    422,
                    'identity',
                );
            }

            $acceptance[] = [
                'role' => $role,
                'terms_version' => $payment->version,
                'channel' => $channel,
                'language' => $language,
                'accepted_at' => now()->toIso8601String(),
            ];

            $attributes = [
                $role === 'SELLER' ? 'seller_accepted_at' : 'buyer_accepted_at' => now(),
            ];

            $dimensions = ['terms_acceptance' => $acceptance];
            $bothAccepted = collect($acceptance)->pluck('role')->unique()->count() === 2;

            if (! $bothAccepted) {
                $attributes['dimensions'] = $this->dimensions(
                    ['agreement' => 'OFFERED', 'terms_acceptance' => $acceptance],
                    $payment->dimensions,
                );

                return $this->advance($payment, $payment->state, $attributes, $actor, $role,
                    'terms_accepted', 'Terms accepted; waiting for the other party.');
            }

            $dimensions['agreement'] = 'ACCEPTED';
            $attributes['dimensions'] = $this->dimensions($dimensions, $payment->dimensions);
            $attributes['funding_deadline'] = now()->addHours((int) config('airlipa.protected_payment.funding_window_hours'));

            $payment = $this->advance($payment, ProtectedPayment::PAYMENT_PENDING, $attributes, $actor, $role,
                'terms_accepted', 'Both parties accepted the same terms; the funding window is open.');

            $this->notifications->send(
                $payment->buyer,
                'payment',
                'Terms accepted',
                sprintf('%s accepted "%s". Pay TZS %s to protect it.', $payment->seller->name, $payment->title, number_format($payment->amount)),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '✓',
            );

            return $payment;
        });
    }

    /**
     * Debit the buyer's sandbox wallet into protection. Funding is recognized in
     * one step here because the licensed partner is simulated; a real deployment
     * would wait for authenticated provider evidence before this journal exists.
     */
    public function fund(User $actor, ProtectedPayment $payment, ?int $expectedVersion = null): ProtectedPayment
    {
        return DB::transaction(function () use ($actor, $payment, $expectedVersion): ProtectedPayment {
            $payment = $this->lock($payment);
            $this->guardVersion($payment, $expectedVersion);
            $role = $this->roleFor($actor, $payment);

            if ($role !== 'BUYER') {
                throw new DomainRejection('UNAUTHORIZED_ACTOR', 'Only the buyer can pay into this agreement.', 403);
            }

            if ($payment->state !== ProtectedPayment::PAYMENT_PENDING) {
                throw new DomainRejection(
                    'STATE_CONFLICT',
                    $payment->state === ProtectedPayment::DRAFT
                        ? 'The seller has not accepted these terms yet.'
                        : 'This agreement is not waiting for a payment.',
                );
            }

            if ($payment->funding_deadline !== null && $payment->funding_deadline->isPast()) {
                // The scheduler expires it; this transaction must not half-expire it.
                throw new DomainRejection('FUNDING_WINDOW_CLOSED', 'The funding window has closed. Start a new agreement.');
            }

            $this->wallet->debit(
                $actor,
                $payment->amount,
                0,
                [
                    'kind' => 'sent',
                    'category' => 'protected_payment',
                    'title' => 'Protected payment',
                    'detail' => $payment->reference.' · '.$payment->title,
                ],
                [['account' => LedgerService::ESCROW_PAYABLE, 'side' => 'CREDIT', 'amount' => $payment->amount]],
                'escrow.funding',
                $payment,
                'Funding confirmed for '.$payment->reference,
            );

            $payment = $this->advance($payment, ProtectedPayment::FUNDED_PROTECTED, [
                'funded_at' => now(),
                'dimensions' => $this->dimensions(
                    ['funding' => 'CONFIRMED', 'allocation' => 'HELD'],
                    $payment->dimensions,
                ),
            ], $actor, $role, 'funded', 'Funding confirmed; money is held for this agreement.');

            $this->notifications->send(
                $payment->seller,
                'payment',
                'Money is protected',
                sprintf('TZS %s is held for "%s". Dispatch the order when you are ready.', number_format($payment->amount), $payment->title),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '▣',
            );

            $this->notifications->send(
                $payment->buyer,
                'payment',
                'Payment protected',
                sprintf('TZS %s is protected. Release it only after you receive "%s".', number_format($payment->amount), $payment->title),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '🔒',
            );

            return $payment;
        });
    }

    public function dispatch(User $actor, ProtectedPayment $payment, ?int $expectedVersion = null, ?string $courierReference = null): ProtectedPayment
    {
        return DB::transaction(function () use ($actor, $payment, $expectedVersion, $courierReference): ProtectedPayment {
            $payment = $this->lock($payment);
            $this->guardVersion($payment, $expectedVersion);
            $role = $this->roleFor($actor, $payment);

            if ($role !== 'SELLER') {
                throw new DomainRejection('UNAUTHORIZED_ACTOR', 'Only the seller can dispatch this order.', 403);
            }

            if ($payment->state !== ProtectedPayment::FUNDED_PROTECTED) {
                throw new DomainRejection('STATE_CONFLICT', 'Only a funded agreement can be dispatched.');
            }

            $attributes = [
                'dispatched_at' => now(),
                'dimensions' => $this->dimensions(['fulfilment' => 'IN_PROGRESS'], $payment->dimensions),
            ];

            if ($courierReference !== null && trim($courierReference) !== '') {
                $attributes['courier_reference'] = trim($courierReference);
            }

            $payment = $this->advance($payment, ProtectedPayment::FULFILMENT_IN_PROGRESS, $attributes, $actor, $role,
                'dispatched', 'The seller dispatched the order.');

            $this->notifications->send(
                $payment->buyer,
                'payment',
                'Order on its way',
                sprintf('%s dispatched "%s". Your money is still protected.', $payment->seller->name, $payment->title),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '↗',
            );

            return $payment;
        });
    }

    /**
     * The seller records delivery with a courier reference. Delivery evidence is
     * what opens the buyer's release window; it does not move money.
     */
    public function deliver(User $actor, ProtectedPayment $payment, ?int $expectedVersion = null, ?string $courierReference = null): ProtectedPayment
    {
        return DB::transaction(function () use ($actor, $payment, $expectedVersion, $courierReference): ProtectedPayment {
            $payment = $this->lock($payment);
            $this->guardVersion($payment, $expectedVersion);
            $role = $this->roleFor($actor, $payment);

            if ($role !== 'SELLER') {
                throw new DomainRejection('UNAUTHORIZED_ACTOR', 'Only the seller can record delivery.', 403);
            }

            if (! in_array($payment->state, [ProtectedPayment::FUNDED_PROTECTED, ProtectedPayment::FULFILMENT_IN_PROGRESS], true)) {
                throw new DomainRejection('STATE_CONFLICT', 'Delivery can only be recorded while the order is funded.');
            }

            $reference = $courierReference ?? $payment->courier_reference;

            if ($reference === null || trim($reference) === '') {
                throw new DomainRejection(
                    'EVIDENCE_REQUIRED',
                    'Add a courier or tracking reference so delivery can be verified.',
                    422,
                    'courier_reference',
                );
            }

            $payment = $this->advance($payment, ProtectedPayment::AWAITING_ACCEPTANCE, [
                'delivered_at' => now(),
                'courier_reference' => trim($reference),
                'acceptance_deadline' => now()->addDays((int) config('airlipa.protected_payment.acceptance_window_days')),
                'dimensions' => $this->dimensions(['fulfilment' => 'ACCEPTANCE_PENDING'], $payment->dimensions),
            ], $actor, $role, 'delivered', 'Delivery recorded with courier reference '.trim($reference).'.');

            $this->notifications->send(
                $payment->buyer,
                'payment',
                'Confirm delivery',
                sprintf('%s recorded delivery of "%s". Confirm to release the money, or raise a dispute.', $payment->seller->name, $payment->title),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '✓',
            );

            return $payment;
        });
    }

    /**
     * The buyer releases the money. The release journal (seller payable + fees) is
     * posted first, then the simulated payout credits the seller's wallet.
     */
    public function release(User $actor, ProtectedPayment $payment, ?int $expectedVersion = null, ?string $reason = null, ?string $pin = null): ProtectedPayment
    {
        return DB::transaction(function () use ($actor, $payment, $expectedVersion, $reason, $pin): ProtectedPayment {
            $payment = $this->lock($payment);
            $this->guardVersion($payment, $expectedVersion);
            $role = $this->roleFor($actor, $payment);

            if ($role !== 'BUYER') {
                throw new DomainRejection('UNAUTHORIZED_ACTOR', 'Only the buyer can release this payment.', 403);
            }

            if ($payment->state !== ProtectedPayment::AWAITING_ACCEPTANCE) {
                throw new DomainRejection('STATE_CONFLICT', 'Delivery must be verified before the money can be released.');
            }

            if (($payment->dimensions['dispute'] ?? 'NONE') !== 'NONE') {
                throw new DomainRejection('ACTIVE_DISPUTE', 'A dispute is open on this agreement.');
            }

            if ($pin !== null && $actor->pin_hash !== null && ! Hash::check($pin, $actor->pin_hash)) {
                throw new DomainRejection('INVALID_PIN', 'That PIN is not correct.', 422, 'pin');
            }

            $lines = [
                ['account' => LedgerService::ESCROW_PAYABLE, 'side' => 'DEBIT', 'amount' => $payment->amount],
                ['account' => LedgerService::WALLET_CONTROL, 'side' => 'CREDIT', 'amount' => $payment->seller_amount],
                ['account' => LedgerService::REVENUE_PLATFORM, 'side' => 'CREDIT', 'amount' => $payment->platform_fee],
                ['account' => LedgerService::REVENUE_PARTNER, 'side' => 'CREDIT', 'amount' => $payment->partner_fee],
                ['account' => LedgerService::TAX_PAYABLE, 'side' => 'CREDIT', 'amount' => $payment->tax],
            ];

            $this->ledger->post('escrow.release', $this->positiveLines($lines), $payment, 'Release '.$payment->reference);

            $this->wallet->credit(
                $payment->seller,
                $payment->seller_amount,
                [
                    'kind' => 'received',
                    'category' => 'protected_payment',
                    'title' => 'Protected payment released',
                    'detail' => $payment->reference.' · '.$payment->title,
                    'fee' => $payment->platform_fee + $payment->partner_fee + $payment->tax,
                ],
                null,
                'escrow.release',
                $payment,
            );

            $payment = $this->advance($payment, ProtectedPayment::OUTCOME_COMMITTED, [
                'released_at' => now(),
                'outcome_type' => ProtectedPayment::OUTCOME_FULL_RELEASE,
                'dimensions' => $this->dimensions([
                    'allocation' => 'FULLY_ALLOCATED',
                    'outcomeType' => 'FULL_RELEASE',
                ], $payment->dimensions),
            ], $actor, $role, 'release_committed', $reason ?? 'Buyer confirmed delivery and released the money.');

            $payment = $this->advance($payment, ProtectedPayment::EXECUTION_PENDING, [
                'dimensions' => $this->dimensions(['transfer' => 'SUBMITTED'], $payment->dimensions),
            ], $actor, 'SYSTEM', 'payout_submitted', 'The licensed partner was instructed to pay the seller.');

            $payment = $this->advance($payment, ProtectedPayment::SETTLED, [
                'settled_at' => now(),
                'dimensions' => $this->dimensions([
                    'transfer' => 'FINAL_SUCCESS',
                    'reconciliation' => 'MATCHED',
                ], $payment->dimensions),
            ], $actor, 'SYSTEM', 'settled', 'Payout confirmed and reconciled.');

            $this->notifications->send(
                $payment->seller,
                'payment',
                'Payment released',
                sprintf('TZS %s was released and paid into your wallet.', number_format($payment->seller_amount)),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '✓',
            );

            $this->notifications->send(
                $payment->buyer,
                'payment',
                'Agreement complete',
                sprintf('"%s" is settled. Your receipt is in your transactions.', $payment->title),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '✓',
            );

            return $payment;
        });
    }

    public function openDispute(User $actor, ProtectedPayment $payment, array $data, ?int $expectedVersion = null): ProtectedPayment
    {
        return DB::transaction(function () use ($actor, $payment, $data, $expectedVersion): ProtectedPayment {
            $payment = $this->lock($payment);
            $this->guardVersion($payment, $expectedVersion);
            $role = $this->roleFor($actor, $payment);

            if ($role !== 'BUYER') {
                throw new DomainRejection('UNAUTHORIZED_ACTOR', 'Only the buyer can open a dispute.', 403);
            }

            if (! in_array($payment->state, [
                ProtectedPayment::FUNDED_PROTECTED,
                ProtectedPayment::FULFILMENT_IN_PROGRESS,
                ProtectedPayment::AWAITING_ACCEPTANCE,
            ], true)) {
                throw new DomainRejection('STATE_CONFLICT', 'No protected money can be disputed in this state.');
            }

            if (in_array($payment->dimensions['dispute'] ?? 'NONE', ['OPEN', 'INVESTIGATING'], true)) {
                throw new DomainRejection('STATE_CONFLICT', 'A dispute is already open on this agreement.');
            }

            $reasonCode = (string) ($data['reason_code'] ?? 'OTHER');

            if (! in_array($reasonCode, ProtectedPayment::DISPUTE_REASONS, true)) {
                throw new DomainRejection('POLICY_NOT_SATISFIED', 'Choose a valid dispute reason.', 422, 'reason_code');
            }

            $held = $payment->amount;
            $amount = (int) ($data['amount'] ?? $held);

            if ($amount <= 0 || $amount > $held) {
                throw new DomainRejection(
                    'AMOUNT_MISMATCH',
                    sprintf('You can dispute up to TZS %s.', number_format($held)),
                    422,
                    'amount',
                );
            }

            $payment = $this->advance($payment, ProtectedPayment::DISPUTE_FROZEN, [
                'pre_dispute_state' => $payment->state,
                'dispute' => [
                    'reference' => Reference::unique('DSP', 'protected_payments', 'reference', 1),
                    'reason_code' => $reasonCode,
                    'description' => trim((string) ($data['description'] ?? '')),
                    'amount' => $amount,
                    'state' => 'OPEN',
                    'evidence_refs' => array_values((array) ($data['evidence_refs'] ?? [])),
                    'opened_at' => now()->toIso8601String(),
                ],
                'dimensions' => $this->dimensions(['dispute' => 'OPEN'], $payment->dimensions),
            ], $actor, $role, 'dispute_opened', 'Dispute opened; the money is frozen while it is reviewed.');

            $this->notifications->send(
                $payment->seller,
                'payment',
                'Dispute opened',
                sprintf('The buyer disputed "%s". The money stays frozen until the case is decided.', $payment->title),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '⚑',
            );

            return $payment;
        });
    }

    public function withdrawDispute(User $actor, ProtectedPayment $payment, ?int $expectedVersion = null): ProtectedPayment
    {
        return DB::transaction(function () use ($actor, $payment, $expectedVersion): ProtectedPayment {
            $payment = $this->lock($payment);
            $this->guardVersion($payment, $expectedVersion);
            $role = $this->roleFor($actor, $payment);

            if ($role !== 'BUYER') {
                throw new DomainRejection('UNAUTHORIZED_ACTOR', 'Only the buyer can withdraw this dispute.', 403);
            }

            if ($payment->state !== ProtectedPayment::DISPUTE_FROZEN) {
                throw new DomainRejection('STATE_CONFLICT', 'There is no open dispute to withdraw.');
            }

            $dispute = (array) $payment->dispute;
            $dispute['state'] = 'WITHDRAWN';
            $dispute['withdrawn_at'] = now()->toIso8601String();
            $resumed = $payment->pre_dispute_state ?? ProtectedPayment::AWAITING_ACCEPTANCE;

            $payment = $this->advance($payment, $resumed, [
                'dispute' => $dispute,
                'pre_dispute_state' => null,
                'dimensions' => $this->dimensions(['dispute' => 'WITHDRAWN'], $payment->dimensions),
            ], $actor, $role, 'dispute_withdrawn', 'Dispute withdrawn; the agreement resumed where it stopped.');

            $this->notifications->send(
                $payment->seller,
                'payment',
                'Dispute withdrawn',
                sprintf('The buyer withdrew the dispute on "%s".', $payment->title),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '✓',
            );

            return $payment;
        });
    }

    /**
     * A seller who cannot fulfil declines, and the buyer is refunded in full.
     */
    public function sellerDecline(User $actor, ProtectedPayment $payment, ?int $expectedVersion = null): ProtectedPayment
    {
        return DB::transaction(function () use ($actor, $payment, $expectedVersion): ProtectedPayment {
            $payment = $this->lock($payment);
            $this->guardVersion($payment, $expectedVersion);
            $role = $this->roleFor($actor, $payment);

            if ($role !== 'SELLER') {
                throw new DomainRejection('UNAUTHORIZED_ACTOR', 'Only the seller can decline this order.', 403);
            }

            if ($payment->state !== ProtectedPayment::FUNDED_PROTECTED) {
                throw new DomainRejection('STATE_CONFLICT', 'Only a funded agreement can be declined.');
            }

            $this->ledger->post('escrow.refund', [
                ['account' => LedgerService::ESCROW_PAYABLE, 'side' => 'DEBIT', 'amount' => $payment->amount],
                ['account' => LedgerService::WALLET_CONTROL, 'side' => 'CREDIT', 'amount' => $payment->amount],
            ], $payment, 'Refund '.$payment->reference);

            $this->wallet->credit(
                $payment->buyer,
                $payment->amount,
                [
                    'kind' => 'received',
                    'category' => 'protected_payment',
                    'title' => 'Protected payment refund',
                    'detail' => $payment->reference.' · '.$payment->title,
                ],
                null,
                'escrow.refund',
                $payment,
            );

            $payment = $this->advance($payment, ProtectedPayment::OUTCOME_COMMITTED, [
                'outcome_type' => ProtectedPayment::OUTCOME_FULL_REFUND,
                'released_at' => now(),
                'dimensions' => $this->dimensions([
                    'fulfilment' => 'FAILED',
                    'allocation' => 'FULLY_ALLOCATED',
                    'outcomeType' => 'FULL_REFUND',
                ], $payment->dimensions),
            ], $actor, $role, 'seller_declined', 'The seller declined the order; a full refund was committed.');

            $payment = $this->advance($payment, ProtectedPayment::EXECUTION_PENDING, [
                'dimensions' => $this->dimensions(['transfer' => 'SUBMITTED'], $payment->dimensions),
            ], $actor, 'SYSTEM', 'refund_submitted', 'The refund was instructed to the buyer.');

            $payment = $this->advance($payment, ProtectedPayment::SETTLED, [
                'settled_at' => now(),
                'dimensions' => $this->dimensions([
                    'transfer' => 'FINAL_SUCCESS',
                    'reconciliation' => 'MATCHED',
                ], $payment->dimensions),
            ], $actor, 'SYSTEM', 'settled', 'Refund confirmed and reconciled.');

            $this->notifications->send(
                $payment->buyer,
                'payment',
                'Refunded',
                sprintf('%s declined "%s". TZS %s was refunded to your wallet.', $payment->seller->name, $payment->title, number_format($payment->amount)),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '✓',
            );

            return $payment;
        });
    }

    /**
     * Operations decides a frozen dispute. Fees are charged only on the portion
     * released to the seller.
     */
    public function decideDispute(User $actor, ProtectedPayment $payment, array $data, ?int $expectedVersion = null): ProtectedPayment
    {
        return DB::transaction(function () use ($actor, $payment, $data, $expectedVersion): ProtectedPayment {
            $payment = $this->lock($payment);
            $this->guardVersion($payment, $expectedVersion);

            if (! $actor->is_operations) {
                throw new DomainRejection('UNAUTHORIZED_ACTOR', 'Only operations can decide a dispute.', 403);
            }

            if ($payment->state !== ProtectedPayment::DISPUTE_FROZEN) {
                throw new DomainRejection('STATE_CONFLICT', 'There is no frozen dispute to decide.');
            }

            $frozen = (int) ($payment->dispute['amount'] ?? 0);
            $sellerGross = (int) ($data['seller_amount'] ?? 0);
            $buyerRefund = (int) ($data['buyer_amount'] ?? 0);

            if ($sellerGross < 0 || $buyerRefund < 0 || $sellerGross + $buyerRefund !== $frozen) {
                throw new DomainRejection(
                    'AMOUNT_MISMATCH',
                    sprintf('The decision must split the frozen TZS %s exactly.', number_format($frozen)),
                    422,
                    'seller_amount',
                );
            }

            $policy = (array) $payment->fee_policy;
            $platform = intdiv($sellerGross * (int) $policy['platform_fee_bps'], 10_000);
            $partner = intdiv($sellerGross * (int) $policy['partner_fee_bps'], 10_000);
            $tax = intdiv($sellerGross * (int) $policy['tax_bps'], 10_000);
            $sellerNet = $sellerGross - $platform - $partner - $tax;

            $lines = [
                ['account' => LedgerService::ESCROW_PAYABLE, 'side' => 'DEBIT', 'amount' => $frozen],
                ['account' => LedgerService::WALLET_CONTROL, 'side' => 'CREDIT', 'amount' => $sellerNet + $buyerRefund],
                ['account' => LedgerService::REVENUE_PLATFORM, 'side' => 'CREDIT', 'amount' => $platform],
                ['account' => LedgerService::REVENUE_PARTNER, 'side' => 'CREDIT', 'amount' => $partner],
                ['account' => LedgerService::TAX_PAYABLE, 'side' => 'CREDIT', 'amount' => $tax],
            ];

            $this->ledger->post('escrow.dispute_decision', $this->positiveLines($lines), $payment, 'Dispute decision '.$payment->reference);

            if ($sellerNet > 0) {
                $this->wallet->credit($payment->seller, $sellerNet, [
                    'kind' => 'received',
                    'category' => 'protected_payment',
                    'title' => 'Dispute payout',
                    'detail' => $payment->reference.' · '.$payment->title,
                    'fee' => $platform + $partner + $tax,
                ], null, 'escrow.dispute_decision', $payment);
            }

            if ($buyerRefund > 0) {
                $this->wallet->credit($payment->buyer, $buyerRefund, [
                    'kind' => 'received',
                    'category' => 'protected_payment',
                    'title' => 'Dispute refund',
                    'detail' => $payment->reference.' · '.$payment->title,
                ], null, 'escrow.dispute_decision', $payment);
            }

            $outcome = match (true) {
                $buyerRefund === 0 => ProtectedPayment::OUTCOME_FULL_RELEASE,
                $sellerGross === 0 => ProtectedPayment::OUTCOME_FULL_REFUND,
                default => ProtectedPayment::OUTCOME_SPLIT,
            };

            $dispute = (array) $payment->dispute;
            $dispute['state'] = 'DECIDED';
            $dispute['decision'] = [
                'seller_amount' => $sellerGross,
                'buyer_amount' => $buyerRefund,
                'seller_net' => $sellerNet,
                'platform_fee' => $platform,
                'partner_fee' => $partner,
                'tax' => $tax,
                'reason' => trim((string) ($data['reason'] ?? '')),
                'decided_by' => $actor->id,
                'decided_at' => now()->toIso8601String(),
            ];

            $payment = $this->advance($payment, ProtectedPayment::OUTCOME_COMMITTED, [
                'dispute' => $dispute,
                'outcome_type' => $outcome,
                'released_at' => now(),
                'dimensions' => $this->dimensions([
                    'dispute' => 'DECIDED',
                    'allocation' => 'FULLY_ALLOCATED',
                    'outcomeType' => match ($outcome) {
                        ProtectedPayment::OUTCOME_FULL_RELEASE => 'FULL_RELEASE',
                        ProtectedPayment::OUTCOME_FULL_REFUND => 'FULL_REFUND',
                        default => 'SPLIT',
                    },
                ], $payment->dimensions),
            ], $actor, 'OPS', 'dispute_decided', 'Operations decided the dispute.');

            $payment = $this->advance($payment, ProtectedPayment::EXECUTION_PENDING, [
                'dimensions' => $this->dimensions(['transfer' => 'SUBMITTED'], $payment->dimensions),
            ], $actor, 'SYSTEM', 'payout_submitted', 'The decision payout was instructed.');

            $payment = $this->advance($payment, ProtectedPayment::SETTLED, [
                'settled_at' => now(),
                'dimensions' => $this->dimensions([
                    'transfer' => 'FINAL_SUCCESS',
                    'reconciliation' => 'MATCHED',
                ], $payment->dimensions),
            ], $actor, 'SYSTEM', 'settled', 'Dispute outcome paid out and reconciled.');

            $this->notifications->send(
                $payment->buyer,
                'payment',
                'Dispute decided',
                sprintf('The dispute on "%s" was decided. TZS %s was refunded to you.', $payment->title, number_format($buyerRefund)),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '⚑',
            );

            $this->notifications->send(
                $payment->seller,
                'payment',
                'Dispute decided',
                sprintf('The dispute on "%s" was decided. TZS %s was paid to you.', $payment->title, number_format($sellerNet)),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '⚑',
            );

            return $payment;
        });
    }

    public function cancel(User $actor, ProtectedPayment $payment, ?int $expectedVersion = null): ProtectedPayment
    {
        return DB::transaction(function () use ($actor, $payment, $expectedVersion): ProtectedPayment {
            $payment = $this->lock($payment);
            $this->guardVersion($payment, $expectedVersion);
            $role = $this->roleFor($actor, $payment);

            if (! in_array($payment->state, [ProtectedPayment::DRAFT, ProtectedPayment::PAYMENT_PENDING], true)) {
                throw new DomainRejection('STATE_CONFLICT', 'Only an agreement with no money in it can be cancelled.');
            }

            $payment = $this->advance($payment, ProtectedPayment::CANCELLED, [
                'cancelled_at' => now(),
                'dimensions' => $this->dimensions(['agreement' => 'CANCELLED'], $payment->dimensions),
            ], $actor, $role, 'cancelled', 'The agreement was cancelled before any money was confirmed.');

            $counterparty = $role === 'BUYER' ? $payment->seller : $payment->buyer;

            $this->notifications->send(
                $counterparty,
                'payment',
                'Agreement cancelled',
                sprintf('"%s" was cancelled. No money moved.', $payment->title),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '✕',
            );

            return $payment;
        });
    }

    /**
     * Expire agreements whose funding window has closed. Run from the scheduler.
     */
    public function expireDue(): int
    {
        $expired = 0;

        ProtectedPayment::query()
            ->where('state', ProtectedPayment::PAYMENT_PENDING)
            ->whereNotNull('funding_deadline')
            ->where('funding_deadline', '<=', now())
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->each(function (ProtectedPayment $candidate) use (&$expired): void {
                DB::transaction(function () use ($candidate, &$expired): void {
                    $payment = $this->lock($candidate);

                    if ($payment->state !== ProtectedPayment::PAYMENT_PENDING
                        || $payment->funding_deadline === null
                        || ! $payment->funding_deadline->isPast()) {
                        return;
                    }

                    $this->expireLocked($payment);
                    $expired++;
                });
            });

        return $expired;
    }

    private function expireLocked(ProtectedPayment $payment): ProtectedPayment
    {
        $payment = $this->advance($payment, ProtectedPayment::EXPIRED, [
            'dimensions' => $this->dimensions(['agreement' => 'EXPIRED'], $payment->dimensions),
        ], null, 'SYSTEM', 'expired', 'The funding window closed with no payment confirmed.');

        foreach ([$payment->buyer, $payment->seller] as $party) {
            $this->notifications->send(
                $party,
                'payment',
                'Funding window closed',
                sprintf('"%s" expired before it was funded. No money moved.', $payment->title),
                ['reference' => $payment->reference, 'state' => $payment->state],
                '⌛',
            );
        }

        return $payment;
    }

    private function resolveSeller(User $buyer, array $data): User
    {
        $email = isset($data['seller_email']) ? strtolower(trim((string) $data['seller_email'])) : null;
        $phone = isset($data['seller_phone']) ? preg_replace('/\s+/', '', trim((string) $data['seller_phone'])) : null;

        if (($email === null || $email === '') && ($phone === null || $phone === '')) {
            throw new DomainRejection(
                'SELLER_REQUIRED',
                'Add the email address or phone number the seller uses on AirLipa.',
                422,
                'seller_email',
            );
        }

        $seller = User::query()
            ->when($email, fn ($query) => $query->where('email', $email))
            ->when(! $email && $phone, fn ($query) => $query->where('phone', $phone))
            ->first();

        if ($seller === null) {
            throw new DomainRejection(
                'SELLER_NOT_FOUND',
                'No AirLipa account uses those details. Ask the seller to register first.',
                422,
                $email ? 'seller_email' : 'seller_phone',
            );
        }

        if ($seller->id === $buyer->id) {
            throw new DomainRejection('SAME_PARTY', 'You cannot be both the buyer and the seller.', 422, 'seller_email');
        }

        if ($seller->email_verified_at === null) {
            throw new DomainRejection(
                'SELLER_NOT_VERIFIED',
                'The seller must verify their email address before an agreement can start.',
                422,
                'seller_email',
            );
        }

        return $seller;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>|null  $existing
     * @return array<string, mixed>
     */
    private function dimensions(array $overrides = [], ?array $existing = null): array
    {
        $base = $existing ?? [
            'agreement' => 'DRAFT',
            'funding' => 'NOT_STARTED',
            'fulfilment' => 'NOT_STARTED',
            'dispute' => 'NONE',
            'allocation' => 'NONE',
            'transfer' => 'NOT_CREATED',
            'reconciliation' => 'UNRECONCILED',
            'outcomeType' => 'NONE',
            'terms_acceptance' => [],
        ];

        return array_merge($base, $overrides);
    }

    private function lock(ProtectedPayment $payment): ProtectedPayment
    {
        return ProtectedPayment::query()
            ->with(['buyer', 'seller'])
            ->whereKey($payment->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function guardVersion(ProtectedPayment $payment, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && $expectedVersion !== $payment->version) {
            throw new DomainRejection(
                'STALE_VERSION',
                'This agreement changed since you loaded it. Refresh and try again.',
                409,
                'expected_version',
            );
        }
    }

    private function roleFor(User $actor, ProtectedPayment $payment): string
    {
        return match (true) {
            $actor->id === $payment->buyer_id => 'BUYER',
            $actor->id === $payment->seller_id => 'SELLER',
            $actor->is_operations => 'OPS',
            default => throw new DomainRejection('UNAUTHORIZED_ACTOR', 'You are not a party to this agreement.', 403),
        };
    }

    /**
     * Apply one transition: bump the version, save, and write the audit event.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function advance(
        ProtectedPayment $payment,
        string $to,
        array $attributes,
        ?User $actor,
        string $role,
        string $action,
        string $message,
        array $metadata = [],
    ): ProtectedPayment {
        $from = $payment->state;

        $payment->fill(array_merge($attributes, [
            'state' => $to,
            'version' => $payment->version + 1,
            'last_action' => $action,
        ]));
        $payment->save();

        $this->record($payment, $actor, $role, $action, $from, $to, $message, $metadata);

        return $payment;
    }

    private function record(
        ProtectedPayment $payment,
        ?User $actor,
        string $role,
        string $action,
        string $from,
        string $to,
        ?string $message,
        array $metadata = [],
    ): void {
        $payment->events()->create([
            'actor_id' => $actor?->id,
            'actor_role' => $role,
            'action' => $action,
            'from_state' => $from,
            'to_state' => $to,
            'message' => $message,
            'metadata' => $metadata,
        ]);
    }

    /**
     * Drop zero-amount lines: a journal line with nothing in it is not a posting.
     *
     * @param  array<int, array{account: string, side: string, amount: int}>  $lines
     * @return array<int, array{account: string, side: string, amount: int}>
     */
    private function positiveLines(array $lines): array
    {
        return array_values(array_filter($lines, fn (array $line): bool => $line['amount'] > 0));
    }

    private function load(ProtectedPayment $payment): ProtectedPayment
    {
        return $payment->load(['buyer', 'seller', 'events.actor']);
    }
}
