<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\Order;
use App\Models\RideConversation;
use App\Models\RideMessage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RideChatService
{
    public const MAX_MESSAGE = OrderChatService::MAX_MESSAGE;

    public const DEFAULT_PAGE_SIZE = 100;

    public const MAX_PAGE_SIZE = 100;

    private const TERMINAL_ORDER_STATUSES = [
        'completed',
        'cancelled',
        'cancelled_by_tourist',
        'rejected',
        'refunded',
        'failed',
    ];

    private const TERMINAL_DELIVERY_STATUSES = [
        'completed',
        'cancelled',
        'failed',
    ];

    /**
     * Called inside the delivery acceptance transaction so the conversation
     * and rider assignment either both commit or both roll back.
     */
    public function createForAssignment(Delivery $delivery, int $riderId): ?RideConversation
    {
        if (DB::transactionLevel() === 0) {
            return DB::transaction(fn () => $this->createForAssignment($delivery, $riderId));
        }

        $delivery->loadMissing('order');
        $order = $delivery->primaryOrder();

        if (! $this->isTransportRide($order) || (int) $delivery->rider_id !== $riderId) {
            return null;
        }

        RideConversation::query()
            ->where('delivery_id', $delivery->id)
            ->whereNull('superseded_at')
            ->update(['superseded_at' => now()]);

        $generation = (int) (RideConversation::query()
            ->where('delivery_id', $delivery->id)
            ->max('assignment_generation') ?? 0) + 1;

        return RideConversation::create([
            'delivery_id' => $delivery->id,
            'rider_id' => $riderId,
            'assignment_generation' => $generation,
        ]);
    }

    public function conversationsForTourist(Order $order, User $tourist): array
    {
        $this->assertTouristOwnsRide($order, $tourist);
        $order->loadMissing('delivery');
        $delivery = $order->delivery;

        if (! $delivery) {
            return [
                'ride_id' => $order->id,
                'current_conversation_id' => null,
                'conversations' => [],
            ];
        }

        $this->ensureCurrentConversation($delivery);
        $conversations = RideConversation::query()
            ->with(['delivery.order', 'rider'])
            ->where('delivery_id', $delivery->id)
            ->orderByDesc('assignment_generation')
            ->get();

        $current = $conversations->first(fn (RideConversation $conversation) => $this->isCurrentConversation($conversation));

        return [
            'ride_id' => $order->id,
            'current_conversation_id' => $current?->id,
            'conversations' => $conversations
                ->map(fn (RideConversation $conversation) => $this->summary($conversation, $tourist))
                ->all(),
        ];
    }

    public function conversationForRider(Delivery $delivery, User $rider): RideConversation
    {
        $delivery->loadMissing('order');

        abort_unless(
            $this->isTransportRide($delivery->primaryOrder())
                && (int) $delivery->rider_id === (int) $rider->id,
            404
        );

        $conversation = $this->currentConversation($delivery, (int) $rider->id)
            ?? $this->ensureCurrentConversation($delivery);

        abort_unless($conversation && $this->isCurrentConversation($conversation), 404);

        return $conversation->load(['delivery.order', 'rider']);
    }

    public function summaryForRider(Delivery $delivery, User $rider): array
    {
        return $this->summary($this->conversationForRider($delivery, $rider), $rider);
    }

    public function messagesForTourist(
        Order $order,
        RideConversation $conversation,
        User $tourist,
        ?int $afterId = null,
        ?int $beforeId = null,
        int $limit = self::DEFAULT_PAGE_SIZE,
    ): array {
        $this->assertTouristConversation($order, $conversation, $tourist);

        return $this->messagePage($conversation, $tourist, $afterId, $beforeId, $limit);
    }

    public function messagesForRider(
        Delivery $delivery,
        User $rider,
        ?int $afterId = null,
        ?int $beforeId = null,
        int $limit = self::DEFAULT_PAGE_SIZE,
    ): array {
        $conversation = $this->conversationForRider($delivery, $rider);

        return $this->messagePage($conversation, $rider, $afterId, $beforeId, $limit);
    }

    public function sendForTourist(Order $order, RideConversation $conversation, User $tourist, string $text): RideMessage
    {
        $this->assertTouristConversation($order, $conversation, $tourist);

        return $this->send($conversation, $tourist, $text);
    }

    public function sendForRider(Delivery $delivery, User $rider, string $text): RideMessage
    {
        $conversation = $this->conversationForRider($delivery, $rider);

        return $this->send($conversation, $rider, $text);
    }

    public function markReadForTourist(Order $order, RideConversation $conversation, User $tourist): int
    {
        $this->assertTouristConversation($order, $conversation, $tourist);

        return $this->markRead($conversation, $tourist);
    }

    public function markReadForRider(Delivery $delivery, User $rider): int
    {
        $conversation = $this->conversationForRider($delivery, $rider);

        return $this->markRead($conversation, $rider);
    }

    public function messagePayload(RideMessage $message, User $viewer): array
    {
        $message->loadMissing('conversation');
        $conversation = $message->conversation;

        return [
            'id' => $message->id,
            'message' => $message->message,
            'sender_name' => (int) $message->sender_id === (int) $viewer->id
                ? 'You'
                : ((int) $message->sender_id === (int) $conversation->rider_id ? 'Rider' : 'Tourist'),
            'is_mine' => (int) $message->sender_id === (int) $viewer->id,
            'read_at' => $message->read_at?->toISOString(),
            'created_at' => $message->created_at?->toISOString(),
        ];
    }

    private function ensureCurrentConversation(Delivery $delivery): ?RideConversation
    {
        return DB::transaction(function () use ($delivery) {
            $locked = Delivery::query()->lockForUpdate()->find($delivery->id);
            if (! $locked) {
                return null;
            }

            $locked->load('order');
            if (! $this->isTransportRide($locked->primaryOrder()) || ! $locked->rider_id) {
                return null;
            }

            $conversation = $this->currentConversation($locked, (int) $locked->rider_id);
            if ($conversation || $this->isTerminal($locked)) {
                return $conversation;
            }

            return $this->createForAssignment($locked, (int) $locked->rider_id);
        });
    }

    private function currentConversation(Delivery $delivery, int $riderId): ?RideConversation
    {
        return RideConversation::query()
            ->where('delivery_id', $delivery->id)
            ->where('rider_id', $riderId)
            ->whereNull('superseded_at')
            ->orderByDesc('assignment_generation')
            ->first();
    }

    private function assertTouristOwnsRide(Order $order, User $tourist): void
    {
        abort_unless(
            $this->isTransportRide($order) && (int) $order->user_id === (int) $tourist->id,
            404
        );
    }

    private function assertTouristConversation(Order $order, RideConversation $conversation, User $tourist): void
    {
        $this->assertTouristOwnsRide($order, $tourist);
        $order->loadMissing('delivery');

        abort_unless(
            $order->delivery && (int) $conversation->delivery_id === (int) $order->delivery->id,
            404
        );

        $conversation->loadMissing(['delivery.order', 'rider']);
    }

    private function send(RideConversation $conversation, User $sender, string $text): RideMessage
    {
        $text = trim($text);

        return DB::transaction(function () use ($conversation, $sender, $text) {
            $delivery = Delivery::query()->lockForUpdate()->findOrFail($conversation->delivery_id);
            $order = Order::query()->lockForUpdate()->findOrFail($delivery->order_id);
            $lockedConversation = RideConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $lockedConversation->setRelation('delivery', $delivery);
            $delivery->setRelation('order', $order);

            abort_unless($this->isTransportRide($order), 404);

            $isTourist = (int) $order->user_id === (int) $sender->id;
            $isCurrentRider = (int) $lockedConversation->rider_id === (int) $sender->id
                && $this->isCurrentConversation($lockedConversation);
            abort_unless($isTourist || $isCurrentRider, 404);

            abort_if(
                $this->isReadOnly($lockedConversation),
                409,
                'This ride conversation is read-only.'
            );

            return $lockedConversation->messages()->create([
                'sender_id' => $sender->id,
                'message' => $text,
            ]);
        });
    }

    private function markRead(RideConversation $conversation, User $viewer): int
    {
        return DB::transaction(function () use ($conversation, $viewer) {
            $delivery = Delivery::query()->lockForUpdate()->findOrFail($conversation->delivery_id);
            $order = Order::query()->lockForUpdate()->findOrFail($delivery->order_id);
            $lockedConversation = RideConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $lockedConversation->setRelation('delivery', $delivery);
            $delivery->setRelation('order', $order);

            $isTourist = (int) $order->user_id === (int) $viewer->id;
            $isCurrentRider = (int) $lockedConversation->rider_id === (int) $viewer->id
                && $this->isCurrentConversation($lockedConversation);
            abort_unless($this->isTransportRide($order) && ($isTourist || $isCurrentRider), 404);

            return $lockedConversation->messages()
                ->where('sender_id', '!=', $viewer->id)
                ->whereNull('read_at')
                ->update(['read_at' => now()]);
        });
    }

    private function messagePage(
        RideConversation $conversation,
        User $viewer,
        ?int $afterId,
        ?int $beforeId,
        int $limit,
    ): array {
        $conversation->loadMissing(['delivery.order', 'rider']);
        $query = $conversation->messages();
        $descending = $afterId === null;

        if ($afterId !== null) {
            $query->where('id', '>', $afterId)->orderBy('id');
        } elseif ($beforeId !== null) {
            $query->where('id', '<', $beforeId)->orderByDesc('id');
        } else {
            $query->orderByDesc('id');
        }

        $rows = $query->limit(min(max($limit, 1), self::MAX_PAGE_SIZE) + 1)->get();
        $hasMore = $rows->count() > min(max($limit, 1), self::MAX_PAGE_SIZE);
        $rows = $rows->take(min(max($limit, 1), self::MAX_PAGE_SIZE));
        if ($descending) {
            $rows = $rows->reverse()->values();
        }

        return [
            'conversation' => $this->summary($conversation, $viewer),
            'read_only' => $this->isReadOnly($conversation),
            'messages' => $rows
                ->map(fn (RideMessage $message) => $this->messagePayload($message, $viewer))
                ->all(),
            'pagination' => [
                'has_more' => $hasMore,
                'next_after_id' => $rows->last()?->id ?? $afterId,
                'next_before_id' => $rows->first()?->id ?? $beforeId,
            ],
        ];
    }

    private function summary(RideConversation $conversation, User $viewer): array
    {
        $lastMessage = $conversation->messages()->latest('id')->first();

        return [
            'id' => $conversation->id,
            'assignment_generation' => $conversation->assignment_generation,
            'rider' => [
                'id' => $conversation->rider?->id,
                'name' => $conversation->rider?->name,
            ],
            'is_current' => $this->isCurrentConversation($conversation),
            'read_only' => $this->isReadOnly($conversation),
            'unread_count' => $conversation->messages()
                ->where('sender_id', '!=', $viewer->id)
                ->whereNull('read_at')
                ->count(),
            'last_message' => $lastMessage?->message,
            'last_message_at' => $lastMessage?->created_at?->toISOString(),
            'last_message_mine' => $lastMessage
                ? (int) $lastMessage->sender_id === (int) $viewer->id
                : false,
        ];
    }

    private function isCurrentConversation(RideConversation $conversation): bool
    {
        $conversation->loadMissing('delivery');
        $delivery = $conversation->delivery;

        if (! $delivery
            || $conversation->superseded_at !== null
            || (int) $delivery->rider_id !== (int) $conversation->rider_id) {
            return false;
        }

        return (int) RideConversation::query()
            ->where('delivery_id', $delivery->id)
            ->max('assignment_generation') === (int) $conversation->assignment_generation;
    }

    private function isReadOnly(RideConversation $conversation): bool
    {
        $conversation->loadMissing('delivery.order');

        return ! $this->isCurrentConversation($conversation)
            || ! $conversation->delivery
            || $this->isTerminal($conversation->delivery);
    }

    private function isTerminal(Delivery $delivery): bool
    {
        $delivery->loadMissing('order');
        $order = $delivery->primaryOrder();
        $deliveryStatus = $delivery->status instanceof \BackedEnum
            ? $delivery->status->value
            : (string) $delivery->status;

        return in_array($deliveryStatus, self::TERMINAL_DELIVERY_STATUSES, true)
            || ! $order
            || in_array((string) $order->status, self::TERMINAL_ORDER_STATUSES, true);
    }

    private function isTransportRide(?Order $order): bool
    {
        return $order !== null && $order->order_type === 'transport';
    }
}
