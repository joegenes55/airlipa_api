<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationsAndPreferencesApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifications_can_be_listed_read_and_cleared(): void
    {
        config(['airlipa.kyc.auto_verify' => true]);
        $user = $this->user();

        $this->actAs($user)->postJson('/api/identity', [
            'full_name' => 'Neema Joseph',
            'national_id' => '19900101123456789012',
            'date_of_birth' => '1990-01-01',
            'document_type' => 'NATIONAL_ID',
        ])->assertCreated();

        $this->actAs($user)->postJson('/api/support/messages', [
            'subject' => 'Where is my refund?',
            'message' => 'I opened a dispute yesterday.',
        ])->assertCreated();

        $index = $this->actAs($user)->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('unread', 2)
            ->assertJsonCount(2, 'notifications');

        $firstId = (int) $index->json('notifications.0.id');

        $this->actAs($user)->postJson('/api/notifications/'.$firstId.'/read')
            ->assertOk()
            ->assertJsonPath('notification.read', true)
            ->assertJsonPath('unread', 1);

        $this->actAs($user)->getJson('/api/notifications?unread=1')
            ->assertJsonPath('unread', 1)
            ->assertJsonCount(1, 'notifications');

        $this->actAs($user)->postJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('unread', 0);

        $this->assertSame(0, AppNotification::query()->whereNull('read_at')->count());
    }

    public function test_another_accounts_notification_cannot_be_marked_read(): void
    {
        $owner = $this->user();
        $other = $this->user();

        $notification = $owner->appNotifications()->create([
            'type' => 'payment',
            'title' => 'Private',
            'body' => 'Not yours.',
        ]);

        $this->actAs($other)->postJson('/api/notifications/'.$notification->id.'/read')->assertNotFound();
    }

    public function test_disabled_categories_stop_notifications_being_written(): void
    {
        config(['airlipa.kyc.auto_verify' => false]);
        $user = $this->user();
        $user->forceFill([
            'notification_preferences' => ['payments' => true, 'security' => false, 'offers' => false],
        ])->save();

        $this->actAs($user)->postJson('/api/identity', [
            'full_name' => 'Neema Joseph',
            'national_id' => '19900101123456789012',
            'date_of_birth' => '1990-01-01',
            'document_type' => 'NATIONAL_ID',
        ])->assertCreated();

        // Identity messages are security messages, and that category is off.
        $this->assertDatabaseMissing('app_notifications', [
            'user_id' => $user->id,
            'title' => 'Identity submitted',
        ]);

        $this->actAs($user)->postJson('/api/support/messages', [
            'subject' => 'Help',
            'message' => 'Account question.',
        ])->assertCreated();

        // Account messages ride the security category too, so they are also off.
        $this->assertDatabaseMissing('app_notifications', [
            'user_id' => $user->id,
            'title' => 'Support request received',
        ]);
    }

    public function test_preferences_round_trip_and_validate(): void
    {
        $user = $this->user();

        $this->actAs($user)->getJson('/api/preferences')
            ->assertOk()
            ->assertJsonPath('preferences.locale', 'en')
            ->assertJsonPath('preferences.notification_preferences.payments', true)
            ->assertJsonPath('preferences.notification_preferences.offers', false);

        $this->actAs($user)->putJson('/api/preferences', [
            'locale' => 'sw',
            'notification_preferences' => ['payments' => false, 'offers' => true],
        ])->assertOk()
            ->assertJsonPath('preferences.locale', 'sw')
            ->assertJsonPath('preferences.notification_preferences.payments', false)
            ->assertJsonPath('preferences.notification_preferences.security', true)
            ->assertJsonPath('preferences.notification_preferences.offers', true);

        $this->actAs($user)->putJson('/api/preferences', ['locale' => 'fr'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('locale');

        $this->actAs($user)->putJson('/api/preferences', [
            'notification_preferences' => ['marketing' => true],
        ])->assertStatus(422);
    }

    public function test_the_dashboard_summarises_identity_notifications_and_agreements(): void
    {
        $user = $this->user();

        $this->actAs($user)->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('identity.status', 'UNSUBMITTED')
            ->assertJsonPath('identity.verified', false)
            ->assertJsonPath('notifications.unread', 0)
            ->assertJsonPath('protected_payments.awaiting_you', 0)
            ->assertJsonPath('user.locale', 'en');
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
