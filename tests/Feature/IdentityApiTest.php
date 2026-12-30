<?php

namespace Tests\Feature;

use App\Models\IdentityVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IdentityApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_sandbox_submission_verifies_the_identity_and_masks_the_national_id(): void
    {
        config(['airlipa.kyc.auto_verify' => true]);
        $user = $this->user();

        $this->actAs($user)
            ->getJson('/api/identity')
            ->assertOk()
            ->assertJsonPath('identity.status', IdentityVerification::UNSUBMITTED)
            ->assertJsonPath('identity.verified', false);

        $response = $this->actAs($user)
            ->postJson('/api/identity', [
                'full_name' => 'Neema Joseph',
                'national_id' => '19900101-12345-67890-12',
                'date_of_birth' => '1990-01-01',
                'document_type' => 'NATIONAL_ID',
            ])
            ->assertCreated()
            ->assertJsonPath('identity.status', IdentityVerification::VERIFIED)
            ->assertJsonPath('identity.verified', true)
            ->assertJsonPath('identity.national_id_masked', str_repeat('•', 19).'9012');

        $this->assertArrayNotHasKey('national_id', $response->json('identity'));

        // The column holds ciphertext, not the document number.
        $stored = DB::table('identity_verifications')->value('national_id');
        $this->assertNotSame('19900101-12345-67890-12', $stored);
        $this->assertSame('19900101-12345-67890-12', IdentityVerification::query()->firstOrFail()->national_id);

        $this->actAs($user)
            ->getJson('/api/identity')
            ->assertJsonPath('identity.verified', true);
    }

    public function test_operations_review_verifies_an_identity_when_auto_verification_is_off(): void
    {
        config(['airlipa.kyc.auto_verify' => false]);
        $user = $this->user();
        $ops = $this->user(operations: true);

        $this->actAs($user)->postJson('/api/identity', [
            'full_name' => 'Neema Joseph',
            'national_id' => '19900101123456789012',
            'date_of_birth' => '1990-01-01',
            'document_type' => 'NATIONAL_ID',
        ])->assertCreated()->assertJsonPath('identity.status', IdentityVerification::PENDING);

        $this->actAs($user)
            ->getJson('/api/identity')
            ->assertJsonPath('identity.verified', false)
            ->assertJsonPath('identity.can_submit', true);

        $this->actAs($user)
            ->putJson('/api/identity/'.$user->id.'/review', ['status' => 'VERIFIED'])
            ->assertForbidden();

        $this->actAs($ops)
            ->putJson('/api/identity/'.$user->id.'/review', ['status' => 'VERIFIED'])
            ->assertOk()
            ->assertJsonPath('identity.status', IdentityVerification::VERIFIED);

        $this->assertDatabaseHas('app_notifications', [
            'user_id' => $user->id,
            'title' => 'Identity verified',
        ]);
    }

    public function test_a_rejected_identity_can_be_resubmitted(): void
    {
        config(['airlipa.kyc.auto_verify' => false]);
        $user = $this->user();
        $ops = $this->user(operations: true);

        $this->actAs($user)->postJson('/api/identity', [
            'full_name' => 'Neema Joseph',
            'national_id' => '19900101123456789012',
            'date_of_birth' => '1990-01-01',
            'document_type' => 'NATIONAL_ID',
        ])->assertCreated();

        $this->actAs($ops)->putJson('/api/identity/'.$user->id.'/review', [
            'status' => 'REJECTED',
            'rejection_reason' => 'The document photo is unreadable.',
        ])->assertOk()->assertJsonPath('identity.status', IdentityVerification::REJECTED);

        $this->actAs($user)->postJson('/api/identity', [
            'full_name' => 'Neema Joseph',
            'national_id' => '19900101123456789012',
            'date_of_birth' => '1990-01-01',
            'document_type' => 'PASSPORT',
        ])->assertCreated()->assertJsonPath('identity.status', IdentityVerification::PENDING);
    }

    public function test_a_verified_identity_cannot_be_submitted_again(): void
    {
        config(['airlipa.kyc.auto_verify' => true]);
        $user = $this->user();

        $payload = [
            'full_name' => 'Neema Joseph',
            'national_id' => '19900101123456789012',
            'date_of_birth' => '1990-01-01',
            'document_type' => 'NATIONAL_ID',
        ];

        $this->actAs($user)->postJson('/api/identity', $payload)->assertCreated();
        $this->actAs($user)->postJson('/api/identity', $payload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDENTITY_ALREADY_VERIFIED');
    }

    private function user(bool $operations = false): User
    {
        $user = User::factory()->create();
        $user->wallet()->create(['balance' => 0]);

        if ($operations) {
            $user->forceFill(['is_operations' => true])->save();
        }

        return $user->refresh();
    }

    private function actAs(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('test')->plainTextToken);
    }
}
