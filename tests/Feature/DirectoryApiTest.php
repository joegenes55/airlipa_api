<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DirectoryApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_beneficiaries_are_private_and_normalize_mobile_numbers(): void
    {
        $user = User::factory()->create();
        $user->wallet()->create(['balance' => 0]);
        $other = User::factory()->create();
        $other->wallet()->create(['balance' => 0]);

        $this->actAs($user)->postJson('/api/beneficiaries', [
            'name' => 'Juma Ally',
            'channel' => 'mobile',
            'provider' => 'M-PESA',
            'destination' => '0754 000 111',
        ])->assertCreated()
            ->assertJsonPath('beneficiary.destination', '+255754000111');

        $this->actAs($user)->postJson('/api/beneficiaries', [
            'name' => 'Asha Mushi',
            'channel' => 'bank',
            'provider' => 'NMB Bank',
            'destination' => '0123456789',
        ])->assertCreated();

        $this->actAs($user)->postJson('/api/beneficiaries', [
            'name' => 'Duplicate Juma',
            'channel' => 'mobile',
            'provider' => 'M-PESA',
            'destination' => '+255754000111',
        ])->assertStatus(422)->assertJsonValidationErrors('destination');

        $list = $this->actAs($user)->getJson('/api/beneficiaries')->assertOk()->json('beneficiaries');
        $this->assertCount(2, $list);

        $id = (int) $list[0]['id'];

        $this->actAs($other)->deleteJson('/api/beneficiaries/'.$id)->assertNotFound();
        $this->actAs($user)->deleteJson('/api/beneficiaries/'.$id)->assertOk();
        $this->actAs($user)->getJson('/api/beneficiaries')->assertJsonCount(1, 'beneficiaries');
    }

    public function test_the_catalog_publishes_the_closed_sets_the_app_draws(): void
    {
        $user = User::factory()->create();
        $user->wallet()->create(['balance' => 0]);

        $this->actAs($user)->getJson('/api/catalog')
            ->assertOk()
            ->assertJsonCount(4, 'catalog.deposit_providers')
            ->assertJsonCount(6, 'catalog.banks')
            ->assertJsonPath('catalog.deposit_providers.1.name', 'M-PESA')
            ->assertJsonPath('catalog.protected_payment.fee_policy.platform_fee_bps', 300)
            ->assertJsonCount(5, 'catalog.protected_payment.dispute_reasons')
            ->assertJsonPath('catalog.protected_payment.states.0', 'DRAFT');
    }

    public function test_fee_quotes_are_computed_server_side_in_integers(): void
    {
        $user = User::factory()->create();
        $user->wallet()->create(['balance' => 0]);

        $this->actAs($user)->getJson('/api/fees/quote?amount=100000')
            ->assertOk()
            ->assertJsonPath('fees.platform_fee', 3000)
            ->assertJsonPath('fees.partner_fee', 2000)
            ->assertJsonPath('fees.tax', 1000)
            ->assertJsonPath('fees.seller_amount', 94000);

        $this->actAs($user)->getJson('/api/fees/quote?amount=-5')->assertStatus(422);
    }

    public function test_support_messages_are_stored_and_confirmed(): void
    {
        $user = User::factory()->create();
        $user->wallet()->create(['balance' => 0]);

        $this->actAs($user)->postJson('/api/support/messages', [
            'subject' => 'Transfer not showing',
            'message' => 'I sent TZS 75,000 and it is not in my history.',
        ])->assertCreated()
            ->assertJsonPath('message.status', 'OPEN');

        $this->actAs($user)->getJson('/api/support/messages')
            ->assertOk()
            ->assertJsonCount(1, 'messages');

        $this->assertDatabaseHas('support_messages', ['user_id' => $user->id, 'status' => 'OPEN']);
    }

    private function actAs(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('test')->plainTextToken);
    }
}
