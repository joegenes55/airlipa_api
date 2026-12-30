<?php

namespace Tests\Feature;

use App\Models\AccountChallenge;
use App\Models\User;
use App\Notifications\AccountCodeNotification;
use App\Services\AccountCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AirLipaApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_requires_email_verification_before_creating_a_session(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/register', [
            'name' => 'Neema Joseph',
            'email' => 'neema@example.com',
            'phone' => '+255754000111',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response
            ->assertCreated()
            ->assertJsonMissingPath('token')
            ->assertJsonPath('message', 'If the address is eligible, an email verification code has been sent.');

        $user = User::query()->where('email', 'neema@example.com')->firstOrFail();
        $this->assertNull($user->email_verified_at);
        $this->assertDatabaseHas('users', ['email' => 'neema@example.com', 'email_verified_at' => null]);
        $this->assertDatabaseHas('wallets', ['balance' => 0]);

        $code = $this->notificationCode($user, AccountCodeService::EMAIL_VERIFICATION);
        $this->assertSame(6, strlen($code));
        $this->assertDatabaseMissing('account_challenges', ['code_hash' => $code]);

        $this->postJson('/api/login', [
            'identifier' => $user->email,
            'password' => 'password123',
        ])->assertForbidden()->assertJsonPath('code', 'email_not_verified');

        $this->postJson('/api/verification/email/verify', [
            'email' => $user->email,
            'code' => $code,
        ])->assertOk();

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->postJson('/api/login', [
            'identifier' => $user->email,
            'password' => 'password123',
        ])->assertOk()->assertJsonStructure(['token', 'user', 'wallet', 'transactions']);
    }

    public function test_login_accepts_email_or_phone_and_logout_revokes_the_token(): void
    {
        $user = User::factory()->create(['phone' => '+255754000111']);

        $login = $this->postJson('/api/login', [
            'identifier' => $user->phone,
            'password' => 'password',
        ])->assertOk();

        $token = $login->json('token');
        $this->withToken($token)->getJson('/api/dashboard')->assertOk();
        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/dashboard')->assertUnauthorized();
    }

    public function test_authenticated_user_can_update_their_account_profile(): void
    {
        $user = User::factory()->create(['phone' => '+255754000111']);
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->putJson('/api/profile', [
            'name' => 'Neema Joseph',
            'email' => $user->email,
            'phone' => '+255 713 004 551',
        ])->assertOk()
            ->assertJsonPath('user.name', 'Neema Joseph')
            ->assertJsonPath('user.phone', '+255713004551');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'phone' => '+255713004551',
        ]);
    }

    public function test_changing_email_revokes_sessions_and_requires_verification_again(): void
    {
        Notification::fake();
        $user = User::factory()->create(['phone' => '+255754000111']);
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->putJson('/api/profile', [
            'name' => 'Neema Joseph',
            'email' => 'neema.new@example.com',
            'phone' => '+255754000111',
        ])->assertAccepted()
            ->assertJsonPath('verification_required', true)
            ->assertJsonPath('user.email', 'neema.new@example.com');

        $user->refresh();
        $this->assertNull($user->email_verified_at);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        Notification::assertSentTo($user, AccountCodeNotification::class);

        $this->postJson('/api/login', [
            'identifier' => $user->email,
            'password' => 'password',
        ])->assertForbidden();
    }

    public function test_unverified_users_cannot_use_protected_api_routes(): void
    {
        $user = User::factory()->unverified()->create();
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/dashboard')
            ->assertForbidden()
            ->assertJsonPath('code', 'email_not_verified');
    }

    public function test_account_routes_are_available_in_production_but_simulated_wallet_routes_are_not(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $user = User::factory()->create(['phone' => '+255754000111']);
        $token = $user->createToken('test')->plainTextToken;

        $this->postJson('/api/login', [
            'identifier' => $user->email,
            'password' => 'password',
        ])->assertOk();

        $this->withToken($token)->postJson('/api/wallet/deposits', [
            'provider' => 'M-PESA',
            'destination' => '+255754000111',
            'amount' => 10000,
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sandbox API routes are disabled outside local and testing environments.');
    }

    public function test_password_recovery_is_generic_and_resets_the_password_once(): void
    {
        Notification::fake();
        $user = User::factory()->create(['phone' => '+255754000111']);
        $token = $user->createToken('test')->plainTextToken;

        $known = $this->postJson('/api/password/forgot', ['email' => $user->email])->assertAccepted();
        $unknown = $this->postJson('/api/password/forgot', ['email' => 'unknown@example.com'])->assertAccepted();
        $this->assertSame($known->json('message'), $unknown->json('message'));

        $code = $this->notificationCode($user, AccountCodeService::PASSWORD_RESET);
        $wrongCode = $code === '000000' ? '000001' : '000000';
        $this->postJson('/api/password/reset', [
            'email' => $user->email,
            'code' => $wrongCode,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertUnprocessable();

        $this->postJson('/api/password/reset', [
            'email' => $user->email,
            'code' => $code,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-password-123', $user->fresh()->password));
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson('/api/password/reset', [
            'email' => $user->email,
            'code' => $code,
            'password' => 'another-password',
            'password_confirmation' => 'another-password',
        ])->assertUnprocessable();

        $this->postJson('/api/login', [
            'identifier' => $user->email,
            'password' => 'password',
        ])->assertUnauthorized();
        $this->postJson('/api/login', [
            'identifier' => $user->email,
            'password' => 'new-password-123',
        ])->assertOk();
    }

    public function test_email_verification_codes_expire_and_limit_failed_attempts(): void
    {
        Notification::fake();
        $this->postJson('/api/register', [
            'name' => 'Neema Joseph',
            'email' => 'neema@example.com',
            'phone' => '+255754000111',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertCreated();

        $user = User::query()->where('email', 'neema@example.com')->firstOrFail();
        $code = $this->notificationCode($user, AccountCodeService::EMAIL_VERIFICATION);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/verification/email/verify', [
                'email' => $user->email,
                'code' => $code === '000000' ? '000001' : '000000',
            ])->assertUnprocessable();
        }

        $challenge = AccountChallenge::query()->firstOrFail();
        $this->assertSame(5, $challenge->fresh()->attempts);
        $this->postJson('/api/verification/email/verify', [
            'email' => $user->email,
            'code' => $code,
        ])->assertUnprocessable();

        $this->postJson('/api/verification/email/resend', ['email' => $user->email])
            ->assertAccepted();
        $freshCode = $this->notificationCode($user, AccountCodeService::EMAIL_VERIFICATION);
        $this->travel(11)->minutes();
        $this->postJson('/api/verification/email/verify', [
            'email' => $user->email,
            'code' => $freshCode,
        ])->assertUnprocessable();
    }

    public function test_sandbox_deposits_transfers_and_bills_persist_with_server_calculated_fees(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson('/api/wallet/deposits', [
            'provider' => 'M-PESA',
            'destination' => '+255754000111',
            'amount' => 100000,
        ])->assertCreated()
            ->assertJsonPath('wallet.balance', 100000)
            ->assertJsonPath('transaction.status', 'Simulated');

        $this->withToken($token)->postJson('/api/wallet/transfers', [
            'recipient' => 'Asha Mushi',
            'channel' => 'mobile',
            'provider' => 'M-PESA',
            'destination' => '+255754000222',
            'amount' => 75000,
        ])->assertCreated()
            ->assertJsonPath('wallet.balance', 24250)
            ->assertJsonPath('transaction.fee', 750)
            ->assertJsonPath('transaction.kind', 'sent');

        $this->withToken($token)->postJson('/api/wallet/bills', [
            'provider' => 'TANESCO - Electricity (LUKU)',
            'reference' => '0420 6812',
            'amount' => 20000,
        ])->assertCreated()
            ->assertJsonPath('wallet.balance', 3750)
            ->assertJsonPath('transaction.fee', 500)
            ->assertJsonPath('transaction.status', 'Simulated');

        $this->assertDatabaseCount('wallet_transactions', 3);
    }

    public function test_wallet_rejects_spending_more_than_the_balance(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson('/api/wallet/transfers', [
            'recipient' => 'Asha Mushi',
            'channel' => 'bank',
            'provider' => 'NMB Bank',
            'destination' => '0123456789',
            'amount' => 1000,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    private function notificationCode(User $user, string $purpose): string
    {
        $notifications = Notification::sent(
            $user,
            AccountCodeNotification::class,
            fn (AccountCodeNotification $notification): bool => $notification->purpose === $purpose,
        );
        $this->assertNotEmpty($notifications);

        return $notifications->last()->code;
    }
}
