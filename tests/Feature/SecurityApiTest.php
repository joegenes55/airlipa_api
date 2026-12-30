<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_records_a_trusted_device(): void
    {
        $user = User::factory()->create(['phone' => '+255754000111']);
        $user->wallet()->create(['balance' => 0]);

        $login = $this->postJson('/api/login', [
            'identifier' => $user->email,
            'password' => 'password',
            'device_name' => 'Neema Pixel',
            'platform' => 'android',
        ])->assertOk();

        $token = (string) $login->json('token');

        $this->assertDatabaseHas('trusted_devices', [
            'user_id' => $user->id,
            'name' => 'Neema Pixel',
            'platform' => 'android',
            'revoked_at' => null,
        ]);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->getJson('/api/security')
            ->assertOk()
            ->assertJsonPath('security.pin_set', false)
            ->assertJsonPath('security.biometrics_enabled', false)
            ->assertJsonPath('security.devices.0.name', 'Neema Pixel')
            ->assertJsonPath('security.devices.0.current', true);
    }

    public function test_a_pin_can_be_set_verified_and_changed(): void
    {
        $user = $this->user();

        $this->actAs($user)->putJson('/api/security/pin', [
            'pin' => '4821',
            'pin_confirmation' => '4821',
        ])->assertOk()->assertJsonPath('security.pin_set', true);

        $this->actAs($user)->postJson('/api/security/pin/verify', ['pin' => '4821'])
            ->assertOk()
            ->assertJsonPath('valid', true);

        $this->actAs($user)->postJson('/api/security/pin/verify', ['pin' => '0000'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_PIN');

        $this->actAs($user)->putJson('/api/security/pin', [
            'current_pin' => '0000',
            'pin' => '9911',
            'pin_confirmation' => '9911',
        ])->assertStatus(422)->assertJsonValidationErrors('current_pin');

        $this->actAs($user)->putJson('/api/security/pin', [
            'current_pin' => '4821',
            'pin' => '9911',
            'pin_confirmation' => '9911',
        ])->assertOk();

        $this->actAs($user)->postJson('/api/security/pin/verify', ['pin' => '9911'])->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id, 'pin_hash' => null]);
    }

    public function test_biometric_login_can_be_turned_off_and_on(): void
    {
        $user = $this->user();

        $this->actAs($user)->putJson('/api/security/biometrics', ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('security.biometrics_enabled', true);

        $this->actAs($user)->getJson('/api/security')
            ->assertJsonPath('security.biometrics_enabled', true);

        $this->actAs($user)->putJson('/api/security/biometrics', ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('security.biometrics_enabled', false);
    }

    public function test_revoking_a_device_signs_that_session_out(): void
    {
        $user = User::factory()->create(['phone' => '+255754000111']);
        $user->wallet()->create(['balance' => 0]);

        $first = $this->postJson('/api/login', [
            'identifier' => $user->email,
            'password' => 'password',
            'device_name' => 'Old phone',
            'platform' => 'android',
        ])->assertOk();

        $second = $this->postJson('/api/login', [
            'identifier' => $user->email,
            'password' => 'password',
            'device_name' => 'New phone',
            'platform' => 'ios',
        ])->assertOk();

        $oldToken = (string) $first->json('token');
        $newToken = (string) $second->json('token');

        $this->app['auth']->forgetGuards();
        $devices = $this->withToken($newToken)->getJson('/api/security/devices')->assertOk()->json('devices');
        $oldDevice = collect($devices)->firstWhere('name', 'Old phone');
        $this->assertNotNull($oldDevice);

        $this->app['auth']->forgetGuards();
        $this->withToken($newToken)
            ->deleteJson('/api/security/devices/'.$oldDevice['id'])
            ->assertOk();

        $this->assertDatabaseHas('trusted_devices', ['id' => $oldDevice['id'], 'revoked_at' => now()]);

        $this->app['auth']->forgetGuards();
        $this->withToken($oldToken)->getJson('/api/dashboard')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken($newToken)->getJson('/api/dashboard')->assertOk();
    }

    private function user(): User
    {
        $user = User::factory()->create();
        $user->wallet()->create(['balance' => 0]);

        return $user;
    }

    private function actAs(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('test')->plainTextToken);
    }
}
