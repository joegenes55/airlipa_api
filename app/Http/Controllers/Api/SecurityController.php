<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DomainRejection;
use App\Http\Controllers\Controller;
use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class SecurityController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'security' => [
                'pin_set' => $user->pin_hash !== null,
                'biometrics_enabled' => (bool) $user->biometrics_enabled,
                'devices' => $this->deviceList($request),
            ],
        ]);
    }

    /**
     * Set the first PIN, or change an existing one. Changing requires the current PIN.
     */
    public function updatePin(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $data = $request->validate([
            'current_pin' => ['nullable', 'digits:4'],
            'pin' => ['required', 'digits:4', 'confirmed'],
        ]);

        if ($user->pin_hash !== null) {
            if (! isset($data['current_pin']) || ! Hash::check($data['current_pin'], $user->pin_hash)) {
                throw new DomainRejection('INVALID_PIN', 'Your current PIN is not correct.', 422, 'current_pin');
            }

            if ($data['current_pin'] === $data['pin']) {
                throw new DomainRejection('INVALID_PIN', 'Choose a PIN different from your current one.', 422, 'pin');
            }
        }

        $user->forceFill(['pin_hash' => Hash::make($data['pin'])])->save();

        return response()->json([
            'message' => 'PIN updated.',
            'security' => ['pin_set' => true],
        ]);
    }

    public function verifyPin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pin' => ['required', 'digits:4'],
        ]);

        $user = $request->user();

        if ($user->pin_hash === null || ! Hash::check($data['pin'], $user->pin_hash)) {
            throw new DomainRejection('INVALID_PIN', 'That PIN is not correct.', 422, 'pin');
        }

        return response()->json(['valid' => true]);
    }

    public function updateBiometrics(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $request->user()->forceFill(['biometrics_enabled' => $data['enabled']])->save();

        return response()->json([
            'security' => ['biometrics_enabled' => (bool) $data['enabled']],
        ]);
    }

    public function devices(Request $request): JsonResponse
    {
        return response()->json(['devices' => $this->deviceList($request)]);
    }

    private function deviceList(Request $request): array
    {
        $currentTokenId = $request->user()->currentAccessToken()?->id;

        return $request->user()->trustedDevices()
            ->whereNull('revoked_at')
            ->latest('last_active_at')
            ->limit(20)
            ->get()
            ->map(fn (TrustedDevice $device): array => [
                'id' => $device->id,
                'name' => $device->name,
                'platform' => $device->platform,
                'current' => $currentTokenId !== null && $device->personal_access_token_id === $currentTokenId,
                'last_active_at' => $device->last_active_at?->toIso8601String(),
                'last_active' => $device->last_active_at?->diffForHumans(),
            ])
            ->all();
    }

    /**
     * Revoke a device: its token stops working immediately.
     */
    public function revokeDevice(Request $request, TrustedDevice $device): JsonResponse
    {
        if ($device->user_id !== $request->user()->id) {
            abort(404);
        }

        $device->update(['revoked_at' => now()]);
        $device->token?->delete();

        return response()->json(['message' => 'Device signed out.']);
    }
}
