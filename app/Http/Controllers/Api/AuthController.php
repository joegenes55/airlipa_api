<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountCodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    public function register(Request $request, AccountCodeService $codes): JsonResponse
    {
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'email' => strtolower(trim((string) $request->input('email'))),
            'phone' => preg_replace('/\\s+/', '', trim((string) $request->input('phone'))),
        ]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'regex:/^\\+255[0-9]{9}$/', 'unique:users,phone'],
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
        ]);

        $identifier = trim($data['identifier']);
        $phoneIdentifier = preg_replace('/\\s+/', '', $identifier);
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

        return $this->authenticatedResponse($user);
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

            return true;
        });

        if (! $reset) {
            return response()->json(['message' => 'The code is invalid or expired.'], 422);
        }

        return response()->json(['message' => 'Password has been reset.']);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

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
            'phone' => preg_replace('/\\s+/', '', trim((string) $request->input('phone'))),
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
                'regex:/^\\+255[0-9]{9}$/',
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

    private function authenticatedResponse(User $user, int $status = 200): JsonResponse
    {
        $token = $user->createToken('airlipa-mobile', ['*'], now()->addDays(30))->plainTextToken;

        return response()->json($this->dashboardData($user) + ['token' => $token], $status);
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
                'status' => $transaction->status,
                'date' => $transaction->created_at->format('d M Y, H:i'),
                'at' => $transaction->created_at->toIso8601String(),
            ]);

        return [
            'user' => $user->only(['id', 'name', 'email', 'phone']),
            'wallet' => ['balance' => $wallet->balance, 'currency' => 'TZS'],
            'transactions' => $transactions,
        ];
    }
}
