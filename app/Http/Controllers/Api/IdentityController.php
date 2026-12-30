<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DomainRejection;
use App\Http\Controllers\Controller;
use App\Models\IdentityVerification;
use App\Models\User;
use App\Services\AppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class IdentityController extends Controller
{
    public function __construct(private readonly AppNotificationService $notifications) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'identity' => $this->serialize($request->user()->identityVerification()->first()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $existing = $user->identityVerification()->first();

        if ($existing?->status === IdentityVerification::VERIFIED) {
            throw new DomainRejection('IDENTITY_ALREADY_VERIFIED', 'Your identity is already verified.', 409);
        }

        $request->merge([
            'national_id' => strtoupper(preg_replace('/\s+/', '', (string) $request->input('national_id')) ?? ''),
            'full_name' => trim((string) $request->input('full_name')),
        ]);

        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:120'],
            'national_id' => ['required', 'string', 'regex:/^[A-Z0-9-]{5,30}$/'],
            'date_of_birth' => ['required', 'date', 'before:today', 'after:1900-01-01'],
            'document_type' => ['required', 'in:'.implode(',', IdentityVerification::DOCUMENT_TYPES)],
            'document_reference' => ['nullable', 'string', 'max:80'],
        ]);

        $autoVerify = (bool) config('airlipa.kyc.auto_verify');

        $identity = DB::transaction(function () use ($user, $data, $autoVerify): IdentityVerification {
            $identity = IdentityVerification::query()->updateOrCreate(
                ['user_id' => $user->id],
                [
                    'status' => $autoVerify ? IdentityVerification::VERIFIED : IdentityVerification::PENDING,
                    'full_name' => $data['full_name'],
                    'national_id' => $data['national_id'],
                    'date_of_birth' => $data['date_of_birth'],
                    'document_type' => $data['document_type'],
                    'document_reference' => $data['document_reference'] ?? null,
                    'submitted_at' => now(),
                    'reviewed_at' => $autoVerify ? now() : null,
                    'rejection_reason' => null,
                ],
            );

            $this->notifications->send(
                $user,
                'security',
                $autoVerify ? 'Identity verified' : 'Identity submitted',
                $autoVerify
                    ? 'Your identity was verified. You can start protected payments.'
                    : 'We received your identity documents. Review usually takes one business day.',
                ['status' => $identity->status],
                '▣',
            );

            return $identity;
        });

        return response()->json([
            'identity' => $this->serialize($identity),
        ], 201);
    }

    /**
     * Operations review. Rejecting an identity records why, so the customer can resubmit.
     */
    public function review(Request $request, User $user): JsonResponse
    {
        if (! $request->user()->is_operations) {
            throw new DomainRejection('UNAUTHORIZED_ACTOR', 'Only operations can review identities.', 403);
        }

        $data = $request->validate([
            'status' => ['required', 'in:VERIFIED,REJECTED'],
            'rejection_reason' => ['nullable', 'required_if:status,REJECTED', 'string', 'max:240'],
        ]);

        $identity = $user->identityVerification()->first();

        if ($identity === null) {
            throw new DomainRejection('STATE_CONFLICT', 'This account has not submitted an identity.', 409);
        }

        $identity->update([
            'status' => $data['status'],
            'reviewed_at' => now(),
            'rejection_reason' => $data['status'] === IdentityVerification::REJECTED
                ? $data['rejection_reason']
                : null,
        ]);

        $this->notifications->send(
            $user,
            'security',
            $data['status'] === IdentityVerification::VERIFIED ? 'Identity verified' : 'Identity could not be verified',
            $data['status'] === IdentityVerification::VERIFIED
                ? 'Your identity was verified. You can start protected payments.'
                : 'Please review the reason and resubmit your identity details.',
            ['status' => $identity->status],
            '▣',
        );

        return response()->json(['identity' => $this->serialize($identity->fresh())]);
    }

    private function serialize(?IdentityVerification $identity): array
    {
        if ($identity === null) {
            return [
                'status' => IdentityVerification::UNSUBMITTED,
                'verified' => false,
                'can_submit' => true,
            ];
        }

        return [
            'status' => $identity->status,
            'verified' => $identity->status === IdentityVerification::VERIFIED,
            'can_submit' => in_array($identity->status, [IdentityVerification::PENDING, IdentityVerification::REJECTED], true),
            'full_name' => $identity->full_name,
            'date_of_birth' => $identity->date_of_birth?->toDateString(),
            'document_type' => $identity->document_type,
            'document_reference' => $identity->document_reference,
            'national_id_masked' => $identity->maskedNationalId(),
            'submitted_at' => $identity->submitted_at?->toIso8601String(),
            'reviewed_at' => $identity->reviewed_at?->toIso8601String(),
            'rejection_reason' => $identity->rejection_reason,
        ];
    }
}
