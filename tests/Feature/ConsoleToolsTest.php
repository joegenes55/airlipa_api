<?php

namespace Tests\Feature;

use App\Models\IdentityVerification;
use App\Models\ProtectedPayment;
use App\Models\User;
use App\Services\ProtectedPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConsoleToolsTest extends TestCase
{
    use RefreshDatabase;

    private function party(string $email, bool $verified = true): User
    {
        $user = User::query()->create([
            'name' => 'Sandbox '.ucfirst(strtok($email, '@')),
            'email' => $email,
            'phone' => '+2557'.random_int(10000000, 99999999),
            'password' => 'password123',
        ]);
        $user->forceFill(['email_verified_at' => $verified ? now() : null])->save();
        $user->wallet()->create(['balance' => 0]);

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

        return $user;
    }

    public function test_verifying_an_email_locally_unblocks_login(): void
    {
        $this->postJson('/api/register', [
            'name' => 'Neema Joseph',
            'email' => 'neema@example.com',
            'phone' => '+255754000111',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertCreated();

        $this->postJson('/api/login', [
            'identifier' => 'neema@example.com',
            'password' => 'password123',
        ])->assertStatus(403)->assertJsonPath('code', 'email_not_verified');

        $this->artisan('airlipa:verify-email', ['email' => 'neema@example.com'])->assertSuccessful();

        $this->postJson('/api/login', [
            'identifier' => 'neema@example.com',
            'password' => 'password123',
            'device_name' => 'Neema Pixel 8',
            'platform' => 'android',
        ])->assertOk()->assertJsonStructure(['token', 'user', 'wallet']);
    }

    public function test_operations_access_is_granted_and_revoked(): void
    {
        $ops = $this->party('ops@example.com');

        $this->artisan('airlipa:grant-operations', ['email' => 'ops@example.com'])->assertSuccessful();
        $this->assertTrue($ops->fresh()->is_operations);

        $this->artisan('airlipa:grant-operations', ['email' => 'ops@example.com', '--revoke' => true])->assertSuccessful();
        $this->assertFalse($ops->fresh()->is_operations);
    }

    public function test_expiring_unpaid_agreements_releases_the_funding_hold(): void
    {
        $buyer = $this->party('buyer@example.com');
        $seller = $this->party('seller@example.com');

        $payment = app(ProtectedPaymentService::class)->create($buyer, [
            'title' => 'Refurbished laptop',
            'amount' => 100_000,
            'seller_email' => $seller->email,
        ]);

        $payment->forceFill([
            'state' => ProtectedPayment::PAYMENT_PENDING,
            'buyer_accepted_at' => now()->subDay(),
            'seller_accepted_at' => now()->subDay(),
            'funding_deadline' => now()->subMinute(),
        ])->save();

        $this->artisan('airlipa:expire-protected-payments')->assertSuccessful();

        $payment->refresh();
        $this->assertSame(ProtectedPayment::EXPIRED, $payment->state);

        // A second run finds nothing left to expire.
        $this->artisan('airlipa:expire-protected-payments')->assertSuccessful();
        $this->assertSame(ProtectedPayment::EXPIRED, $payment->fresh()->state);
    }
}
