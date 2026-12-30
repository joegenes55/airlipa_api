<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'unread' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $notifications = $user->appNotifications()
            ->when($request->boolean('unread'), fn ($query) => $query->whereNull('read_at'))
            ->latest('id')
            ->limit((int) $request->query('limit', 50))
            ->get()
            ->map(fn (AppNotification $notification): array => $this->serialize($notification))
            ->all();

        return response()->json([
            'notifications' => $notifications,
            'unread' => $user->appNotifications()->whereNull('read_at')->count(),
        ]);
    }

    public function markRead(Request $request, AppNotification $notification): JsonResponse
    {
        if ($notification->user_id !== $request->user()->id) {
            abort(404);
        }

        if ($notification->read_at === null) {
            $notification->update(['read_at' => now()]);
        }

        return response()->json([
            'notification' => $this->serialize($notification->fresh()),
            'unread' => $request->user()->appNotifications()->whereNull('read_at')->count(),
        ]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $request->user()->appNotifications()->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json([
            'message' => 'All notifications marked as read.',
            'unread' => 0,
        ]);
    }

    private function serialize(AppNotification $notification): array
    {
        return [
            'id' => $notification->id,
            'type' => $notification->type,
            'title' => $notification->title,
            'body' => $notification->body,
            'icon' => $notification->icon,
            'data' => $notification->data,
            'read' => $notification->isRead(),
            'read_at' => $notification->read_at?->toIso8601String(),
            'at' => $notification->created_at?->toIso8601String(),
            'date' => $notification->created_at?->diffForHumans(),
        ];
    }
}
