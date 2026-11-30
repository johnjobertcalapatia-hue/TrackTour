<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Models\Order;
use App\Models\RideConversation;
use App\Services\RideChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RideChatController extends Controller
{
    public function __construct(private RideChatService $chat) {}

    public function touristIndex(Request $request, int $id): JsonResponse
    {
        $order = Order::with('delivery')->findOrFail($id);

        return $this->successResponse($this->chat->conversationsForTourist($order, $request->user()));
    }

    public function touristMessages(Request $request, int $id, RideConversation $conversation): JsonResponse
    {
        $order = Order::findOrFail($id);
        $filters = $this->messageFilters($request);
        if (isset($filters['after_id'], $filters['before_id'])) {
            return $this->errorResponse('Choose either after_id or before_id, not both.', 422);
        }

        return $this->successResponse($this->chat->messagesForTourist(
            $order,
            $conversation,
            $request->user(),
            $filters['after_id'] ?? null,
            $filters['before_id'] ?? null,
            $filters['limit'] ?? RideChatService::DEFAULT_PAGE_SIZE,
        ));
    }

    public function touristSend(Request $request, int $id, RideConversation $conversation): JsonResponse
    {
        $order = Order::findOrFail($id);
        $data = $request->validate([
            'message' => ['required', 'string', 'max:'.RideChatService::MAX_MESSAGE, 'not_regex:/^\s*$/'],
        ]);
        $message = $this->chat->sendForTourist($order, $conversation, $request->user(), $data['message']);

        return $this->createdResponse($this->chat->messagePayload($message, $request->user()), 'Message sent.');
    }

    public function touristRead(Request $request, int $id, RideConversation $conversation): JsonResponse
    {
        $order = Order::findOrFail($id);
        $readCount = $this->chat->markReadForTourist($order, $conversation, $request->user());

        return $this->successResponse(['read_count' => $readCount], 'Messages marked as read.');
    }

    public function riderIndex(Request $request, Delivery $delivery): JsonResponse
    {
        return $this->successResponse([
            'conversation' => $this->chat->summaryForRider($delivery, $request->user()),
        ]);
    }

    public function riderMessages(Request $request, Delivery $delivery): JsonResponse
    {
        $filters = $this->messageFilters($request);
        if (isset($filters['after_id'], $filters['before_id'])) {
            return $this->errorResponse('Choose either after_id or before_id, not both.', 422);
        }

        return $this->successResponse($this->chat->messagesForRider(
            $delivery,
            $request->user(),
            $filters['after_id'] ?? null,
            $filters['before_id'] ?? null,
            $filters['limit'] ?? RideChatService::DEFAULT_PAGE_SIZE,
        ));
    }

    public function riderSend(Request $request, Delivery $delivery): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:'.RideChatService::MAX_MESSAGE, 'not_regex:/^\s*$/'],
        ]);
        $message = $this->chat->sendForRider($delivery, $request->user(), $data['message']);

        return $this->createdResponse($this->chat->messagePayload($message, $request->user()), 'Message sent.');
    }

    public function riderRead(Request $request, Delivery $delivery): JsonResponse
    {
        $readCount = $this->chat->markReadForRider($delivery, $request->user());

        return $this->successResponse(['read_count' => $readCount], 'Messages marked as read.');
    }

    private function messageFilters(Request $request): array
    {
        return $request->validate([
            'after_id' => ['sometimes', 'integer', 'min:1'],
            'before_id' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.RideChatService::MAX_PAGE_SIZE],
        ]);
    }
}
