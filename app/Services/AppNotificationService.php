<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\User;

class AppNotificationService
{
    /**
     * Write an in-app notification unless the account has turned that category off.
     *
     * Offer messages are opt-in; payment and security messages are opt-out.
     */
    public function send(
        User $user,
        string $type,
        string $title,
        string $body,
        ?array $data = null,
        ?string $icon = null,
    ): ?AppNotification {
        $category = match ($type) {
            AppNotification::TYPE_PAYMENT => 'payments',
            AppNotification::TYPE_SECURITY, AppNotification::TYPE_ACCOUNT => 'security',
            AppNotification::TYPE_OFFER => 'offers',
            default => 'payments',
        };

        if (! $user->wantsNotification($category)) {
            return null;
        }

        return $user->appNotifications()->create([
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'icon' => $icon,
            'data' => $data,
        ]);
    }
}
