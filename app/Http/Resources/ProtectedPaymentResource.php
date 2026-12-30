<?php

namespace App\Http\Resources;

use App\Models\ProtectedPayment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The customer view of an agreement.
 *
 * Labels mirror the mobile app's copy so a screen does not have to translate
 * between server and client state names. Machine fields are separate from the
 * copy: `state` is authoritative; `state_label` is presentation.
 *
 * @mixin ProtectedPayment
 */
class ProtectedPaymentResource extends JsonResource
{
    private const BADGES = [
        ProtectedPayment::DRAFT => 'WAITING FOR THE SELLER',
        ProtectedPayment::PAYMENT_PENDING => 'READY TO PAY',
        ProtectedPayment::FUNDED_PROTECTED => 'MONEY IN ESCROW',
        ProtectedPayment::FULFILMENT_IN_PROGRESS => 'ON ITS WAY',
        ProtectedPayment::AWAITING_ACCEPTANCE => 'YOUR DECISION',
        ProtectedPayment::DISPUTE_FROZEN => 'DISPUTE OPEN',
        ProtectedPayment::OUTCOME_COMMITTED => 'RELEASING',
        ProtectedPayment::EXECUTION_PENDING => 'RELEASING',
        ProtectedPayment::EXECUTION_EXCEPTION => 'UNDER REVIEW',
        ProtectedPayment::FUNDING_EXCEPTION => 'UNDER REVIEW',
        ProtectedPayment::CANCELLED => 'CANCELLED',
        ProtectedPayment::EXPIRED => 'EXPIRED',
        ProtectedPayment::SETTLED => 'COMPLETED',
    ];

    private const STEP_CURSOR = [
        ProtectedPayment::DRAFT => 1,
        ProtectedPayment::PAYMENT_PENDING => 2,
        ProtectedPayment::FUNDING_EXCEPTION => 2,
        ProtectedPayment::EXPIRED => 2,
        ProtectedPayment::FUNDED_PROTECTED => 3,
        ProtectedPayment::FULFILMENT_IN_PROGRESS => 4,
        ProtectedPayment::AWAITING_ACCEPTANCE => 5,
        ProtectedPayment::OUTCOME_COMMITTED => 5,
        ProtectedPayment::EXECUTION_PENDING => 5,
        ProtectedPayment::EXECUTION_EXCEPTION => 5,
        ProtectedPayment::DISPUTE_FROZEN => 5,
        ProtectedPayment::CANCELLED => 1,
        ProtectedPayment::SETTLED => 6,
    ];

    public function __construct(
        ProtectedPayment $resource,
        private readonly User $viewer,
        private readonly bool $detailed = false,
    ) {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        /** @var ProtectedPayment $payment */
        $payment = $this->resource;
        $role = $this->roleFor($payment);
        $dispute = $payment->dispute;

        return [
            'id' => $payment->reference,
            'reference' => $payment->reference,
            'title' => $payment->title,
            'description' => $payment->description,
            'state' => $payment->state,
            'state_label' => self::BADGES[$payment->state] ?? $payment->state,
            'status_line' => $this->statusLine($payment, $role),
            'version' => $payment->version,
            'role' => $role,
            'currency' => $payment->currency,
            'amount' => $payment->amount,
            'fees' => [
                'platform' => $payment->platform_fee,
                'partner' => $payment->partner_fee,
                'tax' => $payment->tax,
                'total' => $payment->platform_fee + $payment->partner_fee + $payment->tax,
                'seller_receives' => $payment->seller_amount,
            ],
            'fee_policy' => $payment->fee_policy,
            'allocations' => [
                'held' => $this->held($payment),
                'released' => $payment->releasedAmount(),
                'refunded' => $payment->refundedAmount(),
            ],
            'buyer' => $this->party($payment->buyer),
            'seller' => $this->party($payment->seller),
            'counterparty' => $this->party($role === 'SELLER' ? $payment->buyer : $payment->seller),
            'accepted' => [
                'buyer' => $payment->buyer_accepted_at !== null,
                'seller' => $payment->seller_accepted_at !== null,
            ],
            'dispute' => $dispute === null ? null : [
                'reference' => $dispute['reference'] ?? null,
                'reason_code' => $dispute['reason_code'] ?? null,
                'description' => $dispute['description'] ?? '',
                'amount' => $dispute['amount'] ?? 0,
                'state' => $dispute['state'] ?? 'OPEN',
                'evidence_refs' => $dispute['evidence_refs'] ?? [],
                'decision' => $dispute['decision'] ?? null,
                'opened_at' => $dispute['opened_at'] ?? null,
                'withdrawn_at' => $dispute['withdrawn_at'] ?? null,
            ],
            'courier_reference' => $payment->courier_reference,
            'outcome_type' => $payment->outcome_type,
            'timeline' => $this->timeline($payment),
            'actions' => $this->actions($payment, $role),
            'funding_deadline' => $payment->funding_deadline?->toIso8601String(),
            'acceptance_deadline' => $payment->acceptance_deadline?->toIso8601String(),
            'created_at' => $payment->created_at?->toIso8601String(),
            'updated_at' => $payment->updated_at?->toIso8601String(),
            'funded_at' => $payment->funded_at?->toIso8601String(),
            'delivered_at' => $payment->delivered_at?->toIso8601String(),
            'settled_at' => $payment->settled_at?->toIso8601String(),
            'share' => $this->share($payment),
            'events' => $this->when($this->detailed, fn () => $this->events($payment)),
        ];
    }

    private function roleFor(ProtectedPayment $payment): string
    {
        return match (true) {
            $this->viewer->id === $payment->buyer_id => 'BUYER',
            $this->viewer->id === $payment->seller_id => 'SELLER',
            $this->viewer->is_operations => 'OPS',
            default => 'VIEWER',
        };
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private function party(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => $user->name];
    }

    private function held(ProtectedPayment $payment): int
    {
        return match (true) {
            in_array($payment->state, [
                ProtectedPayment::FUNDED_PROTECTED,
                ProtectedPayment::FULFILMENT_IN_PROGRESS,
                ProtectedPayment::AWAITING_ACCEPTANCE,
            ], true) => $payment->amount,
            $payment->state === ProtectedPayment::DISPUTE_FROZEN => (int) ($payment->dispute['amount'] ?? 0),
            in_array($payment->state, [
                ProtectedPayment::OUTCOME_COMMITTED,
                ProtectedPayment::EXECUTION_PENDING,
                ProtectedPayment::EXECUTION_EXCEPTION,
                ProtectedPayment::FUNDING_EXCEPTION,
            ], true) => $payment->amount,
            default => 0,
        };
    }

    private function statusLine(ProtectedPayment $payment, string $role): string
    {
        $held = number_format($this->held($payment));
        $seller = $payment->seller?->name ?? 'the seller';

        return match ($payment->state) {
            ProtectedPayment::DRAFT => $role === 'SELLER'
                ? 'Read the terms and accept them to continue. Nothing is paid yet.'
                : "Waiting for {$seller} to accept the terms. Nothing is charged until they do.",
            ProtectedPayment::PAYMENT_PENDING => $role === 'SELLER'
                ? 'Terms accepted. Waiting for the buyer to pay.'
                : 'Pay into protection when you are ready. The money only moves once the seller is committed.',
            ProtectedPayment::FUNDED_PROTECTED => $role === 'SELLER'
                ? 'The money is protected. Dispatch the order when you are ready.'
                : "TZS {$held} is protected. Release it only when you receive the order.",
            ProtectedPayment::FULFILMENT_IN_PROGRESS => 'The seller dispatched the order. Your money is still protected.',
            ProtectedPayment::AWAITING_ACCEPTANCE => $role === 'SELLER'
                ? 'Delivery was recorded. Waiting for the buyer to confirm and release.'
                : 'Delivery was recorded. Confirm to release the money, or raise a dispute.',
            ProtectedPayment::DISPUTE_FROZEN => "TZS {$held} is frozen while the case is reviewed. Nothing moves until it is decided.",
            ProtectedPayment::OUTCOME_COMMITTED => 'The outcome is recorded. The payout is being arranged.',
            ProtectedPayment::EXECUTION_PENDING => 'The payout is on its way. It is final when the partner confirms.',
            ProtectedPayment::EXECUTION_EXCEPTION => 'We are verifying this payout with the provider.',
            ProtectedPayment::FUNDING_EXCEPTION => 'Money arrived outside the funding window and is being returned.',
            ProtectedPayment::SETTLED => $payment->outcome_type === ProtectedPayment::OUTCOME_FULL_REFUND
                ? 'Refunded and reconciled. This agreement is closed.'
                : 'Paid out and reconciled. This agreement is complete.',
            ProtectedPayment::CANCELLED => 'Cancelled before any money moved.',
            ProtectedPayment::EXPIRED => 'The funding window closed with no payment confirmed.',
            default => '',
        };
    }

    /**
     * Six steps, one of them the viewer's move. Anything the customer cannot act
     * on stays out of this list.
     *
     * @return array<int, array{key: string, label: string, detail: string, status: string}>
     */
    private function timeline(ProtectedPayment $payment): array
    {
        $cursor = self::STEP_CURSOR[$payment->state] ?? 0;
        $seller = $payment->seller?->name ?? 'the seller';
        $sellerAccepted = $payment->seller_accepted_at !== null;
        $refunded = $payment->refundedAmount();
        $released = $payment->releasedAmount();

        $steps = [
            [
                'key' => 'created',
                'label' => 'Contract created',
                'done' => $payment->created_at?->format('d M Y') ?? '',
                'now' => '',
            ],
            [
                'key' => 'accepted',
                'label' => $sellerAccepted ? "{$seller} accepted" : "{$seller} accepts the contract",
                'done' => 'Accepted from their AirLipa account',
                'now' => "Waiting for {$seller} to accept",
            ],
            [
                'key' => 'funded',
                'label' => 'Money in escrow',
                'done' => sprintf('TZS %s held for you', number_format($payment->amount)),
                'now' => 'Waiting for your payment',
            ],
            [
                'key' => 'dispatched',
                'label' => 'Order on its way',
                'done' => "Dispatched by {$seller}",
                'now' => "Waiting for {$seller} to dispatch",
            ],
            [
                'key' => 'delivered',
                'label' => 'Delivered',
                'done' => 'Delivery recorded',
                'now' => "Waiting for {$seller} to record delivery",
            ],
            [
                'key' => 'released',
                'label' => $refunded > 0 ? 'Money back to you' : 'Money released to the seller',
                'done' => $refunded > 0
                    ? sprintf('TZS %s refunded to you', number_format($refunded))
                    : sprintf('TZS %s sent to %s', number_format($released), $seller),
                'now' => 'You release it once you have the item',
            ],
        ];

        return array_map(function (array $step, int $index) use ($cursor): array {
            return [
                'key' => $step['key'],
                'label' => $step['label'],
                'detail' => $index < $cursor ? $step['done'] : ($index === $cursor ? $step['now'] : ''),
                'status' => $index < $cursor ? 'done' : ($index === $cursor ? 'current' : 'todo'),
            ];
        }, $steps, array_keys($steps));
    }

    /**
     * @return array<string, bool>
     */
    private function actions(ProtectedPayment $payment, string $role): array
    {
        $disputeState = $payment->dimensions['dispute'] ?? 'NONE';
        $funded = in_array($payment->state, [
            ProtectedPayment::FUNDED_PROTECTED,
            ProtectedPayment::FULFILMENT_IN_PROGRESS,
            ProtectedPayment::AWAITING_ACCEPTANCE,
        ], true);

        return [
            'can_accept' => $role === 'SELLER' && $payment->state === ProtectedPayment::DRAFT,
            'can_fund' => $role === 'BUYER' && $payment->state === ProtectedPayment::PAYMENT_PENDING,
            'can_dispatch' => $role === 'SELLER' && $payment->state === ProtectedPayment::FUNDED_PROTECTED,
            'can_deliver' => $role === 'SELLER' && in_array($payment->state, [
                ProtectedPayment::FUNDED_PROTECTED,
                ProtectedPayment::FULFILMENT_IN_PROGRESS,
            ], true),
            'can_release' => $role === 'BUYER' && $payment->state === ProtectedPayment::AWAITING_ACCEPTANCE,
            'can_dispute' => $role === 'BUYER' && $funded,
            'can_withdraw_dispute' => $role === 'BUYER'
                && $payment->state === ProtectedPayment::DISPUTE_FROZEN
                && in_array($disputeState, ['OPEN', 'INVESTIGATING'], true),
            'can_decline' => $role === 'SELLER' && $payment->state === ProtectedPayment::FUNDED_PROTECTED,
            'can_cancel' => in_array($role, ['BUYER', 'SELLER'], true)
                && in_array($payment->state, [ProtectedPayment::DRAFT, ProtectedPayment::PAYMENT_PENDING], true),
            'can_decide_dispute' => $role === 'OPS' && $payment->state === ProtectedPayment::DISPUTE_FROZEN,
            'can_share' => in_array($payment->state, [
                ProtectedPayment::DRAFT,
                ProtectedPayment::PAYMENT_PENDING,
                ProtectedPayment::FUNDED_PROTECTED,
                ProtectedPayment::FULFILMENT_IN_PROGRESS,
            ], true),
        ];
    }

    /**
     * A link that opens the agreement in the app. It grants nothing by itself:
     * the recipient must be signed in as a party to act.
     *
     * @return array{deep_link: string, message: string}
     */
    private function share(ProtectedPayment $payment): array
    {
        return [
            'deep_link' => 'airlipa://protected-payments/'.$payment->reference,
            'message' => sprintf(
                'Protected payment %s: "%s", TZS %s. Open AirLipa to review it. This message is not proof of payment.',
                $payment->reference,
                $payment->title,
                number_format($payment->amount),
            ),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function events(ProtectedPayment $payment): array
    {
        return $payment->events
            ->sortBy('id')
            ->values()
            ->map(fn ($event): array => [
                'id' => $event->id,
                'action' => $event->action,
                'actor_role' => $event->actor_role,
                'actor' => $event->actor?->name,
                'from_state' => $event->from_state,
                'to_state' => $event->to_state,
                'message' => $event->message,
                'metadata' => $event->metadata,
                'at' => $event->created_at?->toIso8601String(),
            ])
            ->all();
    }
}
