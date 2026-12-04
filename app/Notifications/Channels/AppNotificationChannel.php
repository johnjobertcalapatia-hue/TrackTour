<?php

namespace App\Notifications\Channels;

use App\Models\Notification as AppNotification;
use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * Writes a Laravel notification into the app's own `notifications` table
 * (user_id, type, title, message, data), the table the in-app inbox reads.
 *
 * Laravel's built-in `database` channel cannot be used here: it inserts
 * uuid/notifiable_type/notifiable_id columns this table does not have, so
 * every such notification failed to save and the user never saw it.
 *
 * A notification using this channel implements toApp($notifiable) and returns
 * ['type' => string, 'title' => string, 'message' => string, 'data' => ?array].
 */
class AppNotificationChannel
{
    public function send(object $notifiable, Notification $notification): ?AppNotification
    {
        if (! $notifiable instanceof User || ! method_exists($notification, 'toApp')) {
            return null;
        }

        $payload = $notification->toApp($notifiable);

        return AppNotification::create([
            'user_id' => $notifiable->getKey(),
            'type' => (string) $payload['type'],
            'title' => (string) $payload['title'],
            'message' => (string) $payload['message'],
            'data' => $payload['data'] ?? null,
        ]);
    }
}
