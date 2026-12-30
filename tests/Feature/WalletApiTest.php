<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_movements_keep_the_journal_balanced_and_are_categorised(): void
    {
        $user = User::factory()->create();
        $user->wallet()->create(['balance' => 0]);

        $this->actAs($user)->postJson('/api/wallet/deposits', [
            'provider' => 'M-PESA',
            'destination' => '+255754000111',
            'amount' => 100_000,
        ])->assertCreated()
            ->assertJsonPath('wallet.balance', 100_000)
            ->assertJsonPath('transaction.category', 'top_up');

        $this->actAs($user)->postJson('/api/wallet/transfers', [
            'recipient' => 'Asha Mushi',
            'channel' => 'bank',
            'provider' => 'NMB Bank',
            'destination' => '0123456789',
            'amount' => 40_000,
        ])->assertCreated()
            ->assertJsonPath('wallet.balance', 59_500)
            ->assertJsonPath('transaction.fee', 500)
            ->assertJsonPath('transaction.category', 'transfer');

        $this->actAs($user)->postJson('/api/wallet/bills', [
            'provider' => 'TRA - Tax payment',
            'reference' => '0420 6812',
            'amount' => 10_000,
            'category' => 'government',
        ])->assertCreated()
            ->assertJsonPath('wallet.balance', 49_000)
            ->assertJsonPath('transaction.category', 'government')
            ->assertJsonPath('transaction.kind', 'bill');

        $ledger = app(LedgerService::class);

        $this->assertTrue($ledger->isBalanced());
        $this->assertSame(49_000, $ledger->creditBalance(LedgerService::WALLET_CONTROL));
        // A bank transfer fee of 500 plus a bill fee of 500.
        $this->assertSame(1_000, $ledger->creditBalance(LedgerService::REVENUE_PLATFORM));
    }

    public function test_transactions_can_be_filtered_and_opened_by_their_owner(): void
    {
        $user = User::factory()->create();
        $user->wallet()->create(['balance' => 0]);
        $other = User::factory()->create();
        $other->wallet()->create(['balance' => 0]);

        $this->actAs($user)->postJson('/api/wallet/deposits', [
            'provider' => 'Airtel Money',
            'destination' => '+255754000111',
            'amount' => 50_000,
        ])->assertCreated();

        $bill = $this->actAs($user)->postJson('/api/wallet/bills', [
            'provider' => 'TANESCO - Electricity (LUKU)',
            'reference' => '0420 6812',
            'amount' => 20_000,
        ])->assertCreated();

        $transactionId = (string) $bill->json('transaction.id');

        $this->actAs($user)->getJson('/api/transactions?kind=bill')
            ->assertOk()
            ->assertJsonCount(1, 'transactions')
            ->assertJsonPath('transactions.0.category', 'bill');

        $this->actAs($user)->getJson('/api/transactions?q=TANESCO')
            ->assertOk()
            ->assertJsonCount(1, 'transactions');

        $this->actAs($user)->getJson('/api/transactions/'.$transactionId)
            ->assertOk()
            ->assertJsonPath('transaction.amount', 20_000);

        $this->actAs($other)->getJson('/api/transactions/'.$transactionId)->assertNotFound();
    }

    public function test_wallet_routes_stay_disabled_outside_the_sandbox(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $user = User::factory()->create();
        $user->wallet()->create(['balance' => 0]);

        $this->actAs($user)->postJson('/api/wallet/deposits', [
            'provider' => 'M-PESA',
            'destination' => '+255754000111',
            'amount' => 10_000,
        ])->assertForbidden();

        // Account-level features still work in production.
        $this->actAs($user)->getJson('/api/catalog')->assertOk();
    }

    private function actAs(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('test')->plainTextToken);
    }
}
