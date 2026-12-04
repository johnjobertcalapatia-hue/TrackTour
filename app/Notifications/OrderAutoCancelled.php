<?php

namespace App\Notifications;

use App\Models\Order;
use App\Notifications\Channels\AppNotificationChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class OrderAutoCancelled extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Order $order,
        public string $reason,
    ) {}

    public function via(object $notifiable): array
    {
        return [AppNotificationChannel::class];
    }

    /** @return array{type: string, title: string, message: string, data: array<string, mixed>} */
    public function toApp(object $notifiable): array
    {
        $restaurant = $this->order->business?->business_name ?? 'The restaurant';

        return [
            'type' => 'order_auto_cancelled',
            'title' => 'Order Auto-Cancelled',
            'message' => "{$restaurant} did not respond to your order #{$this->order->order_number} within the required time. The order has been automatically cancelled and your refund of ₱".number_format((float) $this->order->total, 2).' is being processed.',
            'data' => [
                'order_id' => $this->order->id,
                'order_number' => $this->order->order_number,
                'reason' => $this->reason,
                'refund_amount' => $this->order->total,
            ],
        ];
    }
}
