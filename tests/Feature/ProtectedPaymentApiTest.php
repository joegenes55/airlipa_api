<?php

namespace Tests\Feature;

use App\Models\IdentityVerification;
use App\Models\ProtectedPayment;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\ProtectedPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProtectedPaymentApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['airlipa.kyc.auto_verify' => true]);
        $this->travelTo(now()->startOfSecond());
    }

    public function test_full_lifecycle_moves_money_and_balances_the_ledger(): void
    {
        $buyer = $this->party(balance: 500_000);
        $seller = $this->party();

        $reference = $this->createAgreement($buyer, $seller, 100_000);

        $this->actAs($buyer)
            ->getJson('/api/protected-payments/'.$reference)
            ->assertOk()
            ->assertJsonPath('protected_payment.state', ProtectedPayment::DRAFT)
            ->assertJsonPath('protected_payment.role', 'BUYER')
            ->assertJsonPath('protected_payment.fees.platform', 3_000)
            ->assertJsonPath('protected_payment.fees.partner', 2_000)
            ->assertJsonPath('protected_payment.fees.tax', 1_000)
            ->assertJsonPath('protected_payment.fees.seller_receives', 94_000)
            ->assertJsonPath('protected_payment.actions.can_fund', false);

        $this->actAs($seller)
            ->postJson('/api/protected-payments/'.$reference.'/accept')
            ->assertOk()
            ->assertJsonPath('protected_payment.state', ProtectedPayment::PAYMENT_PENDING)
            ->assertJsonPath('protected_payment.accepted.seller', true);

        $this->actAs($buyer)
            ->postJson('/api/protected-payments/'.$reference.'/fund')
            ->assertOk()
            ->assertJsonPath('protected_payment.state', ProtectedPayment::FUNDED_PROTECTED)
            ->assertJsonPath('protected_payment.allocations.held', 100_000);

        $this->assertSame(400_000, $buyer->wallet()->first()->balance);

        $this->actAs($seller)
            ->postJson('/api/protected-payments/'.$reference.'/dispatch', ['courier_reference' => 'NMB-77821'])
            ->assertOk()
            ->assertJsonPath('protected_payment.state', ProtectedPayment::FULFILMENT_IN_PROGRESS);

        $this->actAs($seller)
            ->postJson('/api/protected-payments/'.$reference.'/deliver')
            ->assertOk()
            ->assertJsonPath('protected_payment.state', ProtectedPayment::AWAITING_ACCEPTANCE)
            ->assertJsonPath('protected_payment.courier_reference', 'NMB-77821');

        $this->actAs($buyer)
            ->postJson('/api/protected-payments/'.$reference.'/release', ['reason' => 'Item checked and working'])
            ->assertOk()
            ->assertJsonPath('protected_payment.state', ProtectedPayment::SETTLED)
            ->assertJsonPath('protected_payment.outcome_type', 'FULL_RELEASE')
            ->assertJsonPath('protected_payment.allocations.held', 0)
            ->assertJsonPath('protected_payment.timeline.5.status', 'done');

        $payment = ProtectedPayment::query()->where('reference', $reference)->firstOrFail();

        $this->assertSame(0, app(LedgerService::class)->protectedHeld($payment));
        $this->assertTrue(app(LedgerService::class)->isBalanced());
        $this->assertSame(94_000, $seller->wallet()->first()->balance);
        $this->assertSame(400_000, $buyer->wallet()->first()->balance);
        $this->assertSame(6_000, app(LedgerService::class)->creditBalance(LedgerService::REVENUE_PLATFORM)
            + app(LedgerService::class)->creditBalance(LedgerService::REVENUE_PARTNER)
            + app(LedgerService::class)->creditBalance(LedgerService::TAX_PAYABLE));

        $this->assertDatabaseHas('wallet_transactions', [
            'kind' => 'received',
            'category' => 'protected_payment',
            'amount' => 94_000,
        ]);
    }

    public function test_the_seller_can_decline_and_the_buyer_is_refunded_in_full(): void
    {
        $buyer = $this->party(balance: 200_000);
        $seller = $this->party();
        $reference = $this->fundedAgreement($buyer, $seller, 100_000);

        $this->actAs($seller)
            ->postJson('/api/protected-payments/'.$reference.'/decline')
            ->assertOk()
            ->assertJsonPath('protected_payment.state', ProtectedPayment::SETTLED)
            ->assertJsonPath('protected_payment.outcome_type', 'FULL_REFUND')
            ->assertJsonPath('protected_payment.allocations.refunded', 100_000);

        $this->assertSame(200_000, $buyer->wallet()->first()->balance);
        $this->assertSame(0, $seller->wallet()->first()->balance);
        $this->assertSame(0, app(LedgerService::class)->protectedHeld(
            ProtectedPayment::query()->where('reference', $reference)->firstOrFail(),
        ));
    }

    public function test_a_dispute_freezes_the_money_and_withdrawing_resumes_the_agreement(): void
    {
        $buyer = $this->party(balance: 200_000);
        $seller = $this->party();
        $reference = $this->fundedAgreement($buyer, $seller, 100_000);

        $this->actAs($buyer)
            ->postJson('/api/protected-payments/'.$reference.'/dispute', [
                'reason_code' => 'NOT_AS_DESCRIBED',
                'description' => 'The screen is cracked.',
            ])
            ->assertOk()
            ->assertJsonPath('protected_payment.state', ProtectedPayment::DISPUTE_FROZEN)
            ->assertJsonPath('protected_payment.dispute.state', 'OPEN')
            ->assertJsonPath('protected_payment.allocations.held', 100_000);

        $this->actAs($buyer)
            ->postJson('/api/protected-payments/'.$reference.'/dispute/withdraw')
            ->assertOk()
            ->assertJsonPath('protected_payment.state', ProtectedPayment::FUNDED_PROTECTED)
            ->assertJsonPath('protected_payment.dispute.state', 'WITHDRAWN')
            ->assertJsonPath('protected_payment.actions.can_dispute', true);
    }

    public function test_operations_can_decide_a_dispute_and_split_the_money(): void
    {
        $buyer = $this->party(balance: 200_000);
        $seller = $this->party();
        $ops = $this->party(operations: true);
        $reference = $this->fundedAgreement($buyer, $seller, 100_000);

        $this->actAs($buyer)->postJson('/api/protected-payments/'.$reference.'/dispute', [
            'reason_code' => 'DAMAGED',
            'description' => 'Broken on arrival.',
        ])->assertOk();

        $this->actAs($buyer)->postJson('/api/protected-payments/'.$reference.'/dispute/decision', [
            'seller_amount' => 60_000,
            'buyer_amount' => 40_000,
            'reason' => 'Partial damage agreed.',
        ])->assertForbidden();

        $this->actAs($ops)
            ->postJson('/api/protected-payments/'.$reference.'/dispute/decision', [
                'seller_amount' => 60_000,
                'buyer_amount' => 40_000,
                'reason' => 'Partial damage agreed.',
            ])
            ->assertOk()
            ->assertJsonPath('protected_payment.state', ProtectedPayment::SETTLED)
            ->assertJsonPath('protected_payment.outcome_type', 'SPLIT')
            ->assertJsonPath('protected_payment.dispute.decision.seller_net', 56_400)
            ->assertJsonPath('protected_payment.dispute.decision.buyer_amount', 40_000);

        $this->assertSame(56_400, $seller->wallet()->first()->balance);
        $this->assertSame(140_000, $buyer->wallet()->first()->balance);
        $this->assertSame(0, app(LedgerService::class)->protectedHeld(
            ProtectedPayment::query()->where('reference', $reference)->firstOrFail(),
        ));
        $this->assertTrue(app(LedgerService::class)->isBalanced());
    }

    public function test_only_the_bound_party_can_act_on_an_agreement(): void
    {
        $buyer = $this->party(balance: 200_000);
        $seller = $this->party();
        $outsider = $this->party();
        $reference = $this->createAgreement($buyer, $seller, 100_000);

        $this->actAs($outsider)
            ->postJson('/api/protected-payments/'.$reference.'/accept')
            ->assertForbidden()
            ->assertJsonPath('code', 'UNAUTHORIZED_ACTOR');

        $this->actAs($outsider)
            ->getJson('/api/protected-payments/'.$reference)
            ->assertForbidden();

        $this->actAs($seller)
            ->postJson('/api/protected-payments/'.$reference.'/accept')
            ->assertOk();

        $this->actAs($seller)
            ->postJson('/api/protected-payments/'.$reference.'/fund')
            ->assertForbidden();
    }

    public function test_a_stale_version_is_rejected_instead_of_overwriting(): void
    {
        $buyer = $this->party(balance: 200_000);
        $seller = $this->party();
        $reference = $this->createAgreement($buyer, $seller, 100_000);

        // The seller's dashboard counts it as work waiting for them.
        $this->actAs($seller)->getJson('/api/dashboard')
            ->assertJsonPath('protected_payments.open', 1)
            ->assertJsonPath('protected_payments.awaiting_you', 1);

        // The outbound share copy follows the app's rule: never "escrow", and
        // always says the artifact is not proof of payment.
        $share = $this->actAs($buyer)->getJson('/api/protected-payments/'.$reference.'/share')
            ->assertOk()
            ->json('share');
        $this->assertStringContainsString($reference, $share['deep_link']);
        $this->assertStringNotContainsStringIgnoringCase('escrow', $share['message']);
        $this->assertStringContainsString('not proof of payment', $share['message']);

        $this->actAs($seller)
            ->postJson('/api/protected-payments/'.$reference.'/accept')
            ->assertOk();

        $this->actAs($buyer)
            ->postJson('/api/protected-payments/'.$reference.'/fund', ['expected_version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'STALE_VERSION');

        $this->assertSame(200_000, $buyer->wallet()->first()->balance);
    }

    public function test_funding_is_rejected_before_the_seller_accepts(): void
    {
        $buyer = $this->party(balance: 200_000);
        $seller = $this->party();
        $reference = $this->createAgreement($buyer, $seller, 100_000);

        $this->actAs($buyer)
            ->postJson('/api/protected-payments/'.$reference.'/fund')
            ->assertStatus(409)
            ->assertJsonPath('code', 'STATE_CONFLICT');
    }

    public function test_funding_is_rejected_when_the_wallet_cannot_cover_it(): void
    {
        $buyer = $this->party(balance: 1_000);
        $seller = $this->party();
        $reference = $this->createAgreement($buyer, $seller, 100_000);

        $this->actAs($seller)->postJson('/api/protected-payments/'.$reference.'/accept')->assertOk();

        $this->actAs($buyer)
            ->postJson('/api/protected-payments/'.$reference.'/fund')
            ->assertStatus(422)
            ->assertJsonPath('code', 'INSUFFICIENT_FUNDS')
            ->assertJsonValidationErrors('amount');

        $this->assertSame(1_000, $buyer->wallet()->first()->balance);
        $this->assertDatabaseHas('protected_payments', ['reference' => $reference, 'state' => 'PAYMENT_PENDING']);
    }

    public function test_a_buyer_without_a_verified_identity_cannot_start_an_agreement(): void
    {
        $buyer = User::factory()->create();
        $buyer->wallet()->create(['balance' => 200_000]);
        $seller = $this->party();

        $this->actAs($buyer)
            ->postJson('/api/protected-payments', [
                'title' => 'Laptop',
                'amount' => 100_000,
                'seller_email' => $seller->email,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'IDENTITY_REQUIRED');
    }

    public function test_the_seller_must_hold_an_airlipa_account(): void
    {
        $buyer = $this->party(balance: 200_000);

        $this->actAs($buyer)
            ->postJson('/api/protected-payments', [
                'title' => 'Laptop',
                'amount' => 100_000,
                'seller_email' => 'nobody@example.com',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SELLER_NOT_FOUND')
            ->assertJsonValidationErrors('seller_email');
    }

    public function test_an_unfunded_agreement_expires_when_its_window_closes(): void
    {
        $buyer = $this->party(balance: 200_000);
        $seller = $this->party();
        $reference = $this->createAgreement($buyer, $seller, 100_000);

        $this->actAs($seller)->postJson('/api/protected-payments/'.$reference.'/accept')->assertOk();

        $this->travel(25)->hours();
        $expired = app(ProtectedPaymentService::class)->expireDue();

        $this->assertSame(1, $expired);
        $this->assertDatabaseHas('protected_payments', ['reference' => $reference, 'state' => 'EXPIRED']);
        $this->assertDatabaseHas('app_notifications', ['user_id' => $buyer->id, 'title' => 'Funding window closed']);
    }

    public function test_a_draft_can_be_cancelled_before_any_money_moves(): void
    {
        $buyer = $this->party(balance: 200_000);
        $seller = $this->party();
        $reference = $this->createAgreement($buyer, $seller, 100_000);

        $this->actAs($seller)
            ->postJson('/api/protected-payments/'.$reference.'/cancel')
            ->assertOk()
            ->assertJsonPath('protected_payment.state', ProtectedPayment::CANCELLED);

        $this->assertDatabaseHas('app_notifications', ['user_id' => $buyer->id, 'title' => 'Agreement cancelled']);
    }

    private function createAgreement(User $buyer, User $seller, int $amount): string
    {
        $response = $this->actAs($buyer)
            ->postJson('/api/protected-payments', [
                'title' => 'Refurbished laptop',
                'description' => '16GB / 512GB, inspected on delivery.',
                'amount' => $amount,
                'seller_email' => $seller->email,
            ])
            ->assertCreated();

        return (string) $response->json('protected_payment.reference');
    }

    private function fundedAgreement(User $buyer, User $seller, int $amount): string
    {
        $reference = $this->createAgreement($buyer, $seller, $amount);

        $this->actAs($seller)
            ->postJson('/api/protected-payments/'.$reference.'/accept')
            ->assertOk();

        $this->actAs($buyer)
            ->postJson('/api/protected-payments/'.$reference.'/fund')
            ->assertOk();

        return $reference;
    }

    private function party(int $balance = 0, bool $operations = false): User
    {
        $user = User::factory()->create();

        $user->wallet()->create(['balance' => $balance]);

        IdentityVerification::query()->create([
            'user_id' => $user->id,
            'status' => IdentityVerification::VERIFIED,
            'full_name' => $user->name,
            'national_id' => '19900101123456789012',
            'date_of_birth' => '1990-01-01',
            'document_type' => 'NATIONAL_ID',
            'submitted_at' => now(),
            'reviewed_at' => now(),
        ]);

        if ($operations) {
            $user->forceFill(['is_operations' => true])->save();
        }

        return $user->refresh();
    }

    private function actAs(User $user): static
    {
        // Sanctum caches the resolved user for the life of the application
        // instance, which a real request never shares with the next one.
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('test')->plainTextToken);
    }
}
