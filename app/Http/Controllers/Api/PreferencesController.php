<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PreferencesController extends Controller
{
    private const DEFAULTS = ['payments' => true, 'security' => true, 'offers' => false];

    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'preferences' => $this->serialize($request->user()),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'locale' => ['sometimes', 'in:'.implode(',', User::LOCALES)],
            'notification_preferences' => ['sometimes', 'array:payments,security,offers'],
            'notification_preferences.payments' => ['sometimes', 'boolean'],
            'notification_preferences.security' => ['sometimes', 'boolean'],
            'notification_preferences.offers' => ['sometimes', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $preferences = array_merge(self::DEFAULTS, $user->notification_preferences ?? []);

        if (isset($data['notification_preferences'])) {
            $preferences = array_merge($preferences, $data['notification_preferences']);
        }

        $user->forceFill([
            'locale' => $data['locale'] ?? $user->locale ?? 'en',
            'notification_preferences' => $preferences,
        ])->save();

        return response()->json([
            'preferences' => $this->serialize($user->fresh()),
        ]);
    }

    private function serialize(User $user): array
    {
        return [
            'locale' => $user->locale ?? 'en',
            'available_locales' => User::LOCALES,
            'notification_preferences' => array_merge(self::DEFAULTS, $user->notification_preferences ?? []),
        ];
    }
}
