<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProtectedPayment;
use App\Models\User;
use App\Services\AccountCodeService;
use App\Services\AppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    public function register(
        Request $request,
        AccountCodeService $codes,
        AppNotificationService $notifications,
    ): JsonResponse {
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'email' => strtolower(trim((string) $request->input('email'))),
            'phone' => preg_replace('/\s+/', '', trim((string) $request->input('phone'))),
        ]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'regex:/^\+255[0-9]{9}$/', 'unique:users,phone'],
            'password' => ['required', 'string', 'min:8', 'max:72', 'confirmed'],
        ]);

        $user = DB::transaction(function () use ($data): User {
            $user = User::create([
                'name' => trim($data['name']),
                'email' => strtolower($data['email']),
                'phone' => $data['phone'],
                'password' => $data['password'],
            ]);
            $user->wallet()->create(['balance' => 0]);

            return $user;
        });

        $notifications->send(
            $user,
            'account',
            'Welcome to AirLipa',
            'Your wallet is ready. Verify your email, then make your first payment.',
            null,
            '✦',
        );

        $codes->issue($user, AccountCodeService::EMAIL_VERIFICATION);

        return response()->json([
            'message' => 'If the address is eligible, an email verification code has been sent.',
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:80'],
            'platform' => ['nullable', 'in:android,ios,web'],
        ]);

        $identifier = trim($data['identifier']);
        $phoneIdentifier = preg_replace('/\s+/', '', $identifier);
        $user = User::query()
            ->where('email', strtolower($identifier))
            ->orWhere('phone', $phoneIdentifier)
            ->first();

        if ($user === null || ! Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => 'The supplied credentials are incorrect.'], 401);
        }

        if ($user->email_verified_at === null) {
            return response()->json([
                'message' => 'Verify your email before logging in.',
                'code' => 'email_not_verified',
            ], 403);
        }

        return $this->authenticatedResponse($user, $request, $data);
    }

    public function resendEmailVerification(Request $request, AccountCodeService $codes): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $user = User::query()
            ->where('email', $data['email'])
            ->whereNull('email_verified_at')
            ->first();

        if ($user !== null) {
            $codes->issue($user, AccountCodeService::EMAIL_VERIFICATION);
        }

        return response()->json([
            'message' => 'If the account is eligible, an email verification code has been sent.',
        ], 202);
    }

    public function verifyEmail(Request $request, AccountCodeService $codes): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'code' => ['required', 'regex:/^[0-9]{6}$/'],
        ]);

        $user = User::query()->where('email', $data['email'])->first();

        if (
            $user === null
            || $user->email_verified_at !== null
            || ! $codes->consume($user, AccountCodeService::EMAIL_VERIFICATION, $data['code'])
        ) {
            return response()->json(['message' => 'The code is invalid or expired.'], 422);
        }

        return response()->json(['message' => 'Email verified.']);
    }

    public function requestPasswordReset(Request $request, AccountCodeService $codes): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $user = User::query()
            ->where('email', $data['email'])
            ->whereNotNull('email_verified_at')
            ->first();

        if ($user !== null) {
            $codes->issue($user, AccountCodeService::PASSWORD_RESET);
        }

        return response()->json([
            'message' => 'If an account matches this email, a password recovery code has been sent.',
        ], 202);
    }

    public function resetPassword(Request $request, AccountCodeService $codes): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'code' => ['required', 'regex:/^[0-9]{6}$/'],
            'password' => ['required', 'string', 'min:8', 'max:72', 'confirmed'],
        ]);

        $user = User::query()
            ->where('email', $data['email'])
            ->whereNotNull('email_verified_at')
            ->first();

        $reset = $user !== null && DB::transaction(function () use ($user, $data, $codes): bool {
            if (! $codes->consume($user, AccountCodeService::PASSWORD_RESET, $data['code'])) {
                return false;
            }

            $user->forceFill(['password' => $data['password']])->save();
            $user->tokens()->delete();
            $user->trustedDevices()->whereNull('revoked_at')->update(['revoked_at' => now()]);

            return true;
        });

        if (! $reset) {
            return response()->json(['message' => 'The code is invalid or expired.'], 422);
        }

        return response()->json(['message' => 'Password has been reset.']);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        $request->user()->trustedDevices()
            ->where('personal_access_token_id', $token?->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        $token?->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    public function dashboard(Request $request): JsonResponse
    {
        return response()->json($this->dashboardData($request->user()));
    }

    public function updateProfile(Request $request, AccountCodeService $codes): JsonResponse
    {
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'email' => strtolower(trim((string) $request->input('email'))),
            'phone' => preg_replace('/\s+/', '', trim((string) $request->input('phone'))),
        ]);
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'phone' => [
                'required',
                'regex:/^\+255[0-9]{9}$/',
                Rule::unique('users', 'phone')->ignore($user->id),
            ],
        ]);

        if ($user->email !== $data['email']) {
            DB::transaction(function () use ($user, $data): void {
                $user->forceFill([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'email_verified_at' => null,
                ])->save();
                $user->tokens()->delete();
                $user->trustedDevices()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            });

            $codes->issue($user, AccountCodeService::EMAIL_VERIFICATION);

            return response()->json([
                'user' => $user->only(['id', 'name', 'email', 'phone']),
                'verification_required' => true,
                'message' => 'Verify the new email address before signing in again.',
            ], 202);
        }

        $user->update($data);

        return response()->json([
            'user' => $user->only(['id', 'name', 'email', 'phone']),
            'verification_required' => false,
        ]);
    }

    private function authenticatedResponse(User $user, Request $request, array $data, int $status = 200): JsonResponse
    {
        $newToken = $user->createToken('airlipa-mobile', ['*'], now()->addDays(30));

        $user->forceFill(['last_active_at' => now()])->save();

        $user->trustedDevices()->create([
            'name' => $this->deviceName($request, $data),
            'platform' => $this->devicePlatform($request, $data),
            'personal_access_token_id' => $newToken->accessToken->id,
            'last_active_at' => now(),
        ]);

        return response()->json(
            $this->dashboardData($user) + ['token' => $newToken->plainTextToken],
            $status,
        );
    }

    private function dashboardData(User $user): array
    {
        $wallet = $user->wallet()->firstOrCreate([], ['balance' => 0]);
        $transactions = $wallet->transactions()
            ->latest('id')
            ->limit(100)
            ->get()
            ->map(fn ($transaction) => [
                'id' => sprintf('TX-%06d', $transaction->id),
                'title' => $transaction->title,
                'detail' => $transaction->detail,
                'amount' => $transaction->amount,
                'fee' => $transaction->fee,
                'kind' => $transaction->kind,
                'category' => $transaction->category,
                'status' => $transaction->status,
                'date' => $transaction->created_at->format('d M Y, H:i'),
                'at' => $transaction->created_at->toIso8601String(),
            ]);

        $payments = ProtectedPayment::query()
            ->where(fn ($query) => $query->where('buyer_id', $user->id)->orWhere('seller_id', $user->id));

        $awaiting = (clone $payments)->where(function ($query) use ($user): void {
            $query
                ->where(function ($buyer) use ($user): void {
                    $buyer->where('buyer_id', $user->id)
                        ->whereIn('state', [ProtectedPayment::PAYMENT_PENDING, ProtectedPayment::AWAITING_ACCEPTANCE]);
                })
                ->orWhere(function ($seller) use ($user): void {
                    $seller->where('seller_id', $user->id)
                        ->whereIn('state', [
                            ProtectedPayment::DRAFT,
                            ProtectedPayment::FUNDED_PROTECTED,
                            ProtectedPayment::FULFILMENT_IN_PROGRESS,
                        ]);
                });
        });

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'date_of_birth' => $user->date_of_birth?->toDateString(),
                'locale' => $user->locale ?? 'en',
                'biometrics_enabled' => (bool) $user->biometrics_enabled,
            ],
            'wallet' => ['balance' => $wallet->balance, 'currency' => 'TZS'],
            'identity' => [
                'status' => $user->identityStatus(),
                'verified' => $user->identityIsVerified(),
            ],
            'notifications' => [
                'unread' => $user->appNotifications()->whereNull('read_at')->count(),
            ],
            'protected_payments' => [
                'open' => (clone $payments)->whereIn('state', ProtectedPayment::ACTIVE_STATES)->count(),
                'awaiting_you' => $awaiting->count(),
            ],
            'transactions' => $transactions,
        ];
    }

    private function deviceName(Request $request, array $data): string
    {
        $name = trim((string) ($data['device_name'] ?? ''));

        if ($name !== '') {
            return Str::limit($name, 80, '');
        }

        $agent = $request->userAgent();

        return $agent === null || trim($agent) === ''
            ? 'AirLipa app'
            : Str::limit($agent, 80, '');
    }

    private function devicePlatform(Request $request, array $data): string
    {
        if (isset($data['platform']) && in_array($data['platform'], ['android', 'ios', 'web'], true)) {
            return $data['platform'];
        }

        $agent = strtolower((string) $request->userAgent());

        return match (true) {
            str_contains($agent, 'android') => 'android',
            str_contains($agent, 'iphone'), str_contains($agent, 'ipad'), str_contains($agent, 'ios') => 'ios',
            default => 'unknown',
        };
    }
}
