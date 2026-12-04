<?php

namespace App\Http\Controllers\Api;

use App\Events\PaymentReceived;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Business;
use App\Models\Delivery;
use App\Models\GroupCheckout;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Services\GroupOrderService;
use App\Services\NearestRiderService;
use App\Services\PaymentRefundProcessor;
use App\Services\PaymongoService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymentController extends Controller
{
    public function __construct(
        protected PaymongoService $paymongo,
    ) {}

    /** Which payment choices the app may offer (public). */
    public function options(): JsonResponse
    {
        return $this->successResponse(['online_enabled' => \App\Support\OnlinePayments::enabled()]);
    }

    /**
     * Create a PayMongo Checkout Session for the given order or booking.
     *
     * Returns checkout_url for the frontend to redirect the user to PayMongo's hosted checkout.
     */
    public function createIntent(Request $request): JsonResponse
    {
        if (! \App\Support\OnlinePayments::enabled()) {
            return $this->errorResponse(\App\Support\OnlinePayments::UNAVAILABLE, 503);
        }

        $validated = $request->validate([
            // ride_penalty: an owed ₱50 ride cancellation fee, paid on its own (Stage C, 2026-11-18).
            'payable_type' => 'required|in:order,booking,group_order,ride_penalty',
            'payable_id' => 'required|integer',
            'method' => 'required|in:gcash,card',
        ]);

        $user = Auth::user();
        $payableType = $validated['payable_type'];
        $payableId = $validated['payable_id'];

        if ($payableType === 'order') {
            $order = Order::where('id', $payableId)
                ->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->orWhereNull('user_id');
                })
                ->firstOrFail();
            $amount = (int) round($order->total * 100);
            $description = 'Track-Tour Order #'.$order->order_number;
            $referenceNumber = $order->order_number;

            if ($order->order_type === 'transport') {
                // A ride: the fare, plus one line per itemised additional charge
                // (pickup waiting, 2026-11-18). The lines always sum to the total.
                $chargeLines = \App\Models\RideAdditionalCharge::where('order_id', $order->id)
                    ->where('status', 'approved')->where('amount', '>', 0)->orderBy('id')->get()
                    ->map(fn ($c) => ['name' => $c->present()['label'], 'amount' => (int) round((float) $c->amount * 100), 'currency' => 'PHP', 'quantity' => 1])
                    ->values()->all();
                $fareAmount = $amount - array_sum(array_column($chargeLines, 'amount'));
                $lineItems = array_merge([[
                    'name' => 'Ride Fare',
                    'amount' => $fareAmount,
                    'currency' => 'PHP',
                    'quantity' => 1,
                ]], $chargeLines);

                // A cancelled ride owes nothing: never open a new checkout.
                if ($order->status === 'cancelled') {
                    return $this->errorResponse('This ride was cancelled and can no longer be paid.', 422);
                }

                // Rides are paid online at the drop-off (owner decision
                // 2026-11-18): from arrival at the destination — where the
                // fare is final — so the rider can confirm the payment
                // before completing the ride. Before that, never.
                if (! app(\App\Services\RidePaymentService::class)->canPayOnline($order)) {
                    return $this->errorResponse('You can pay for this ride once you reach your destination.', 422);
                }
                if (strtolower((string) $order->payment_method) === 'cash') {
                    return $this->errorResponse('This ride is paid in cash to your driver.', 422);
                }
            } else {
                $lineItems = [
                    [
                        'name' => 'Food Subtotal',
                        'amount' => (int) round($order->subtotal * 100),
                        'currency' => 'PHP',
                        'quantity' => 1,
                    ],
                ];
                if ((float) $order->delivery_fee > 0) {
                    $lineItems[] = [
                        'name' => 'Delivery Fee',
                        'amount' => (int) round($order->delivery_fee * 100),
                        'currency' => 'PHP',
                        'quantity' => 1,
                    ];
                }
                if ((float) $order->rider_tip > 0) {
                    $lineItems[] = [
                        'name' => 'Rider Tip',
                        'amount' => (int) round($order->rider_tip * 100),
                        'currency' => 'PHP',
                        'quantity' => 1,
                    ];
                }
            }
            $existing = Payment::where('payable_type', Order::class)
                ->where('payable_id', $order->id)
                ->where('status', 'paid')
                ->first();
            if ($existing) {
                return $this->errorResponse('This order has already been paid.', 422);
            }
        } elseif ($payableType === 'group_order') {
            $group = GroupCheckout::where('id', $payableId)
                ->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->orWhereNull('user_id');
                })
                ->firstOrFail();
            $amount = (int) round($group->grand_total * 100);
            $description = 'Track-Tour Group Order #'.$group->reference_number;
            $referenceNumber = $group->reference_number;
            $lineItems = [
                [
                    'name' => 'Food Subtotal',
                    'amount' => (int) round($group->subtotal * 100),
                    'currency' => 'PHP',
                    'quantity' => 1,
                ],
            ];
            if ((float) $group->delivery_total > 0) {
                $lineItems[] = [
                    'name' => 'Delivery Fees',
                    'amount' => (int) round($group->delivery_total * 100),
                    'currency' => 'PHP',
                    'quantity' => 1,
                ];
            }
            if ((float) ($group->system_fee_total ?? 0) > 0) {
                $lineItems[] = [
                    'name' => 'System Fees',
                    'amount' => (int) round((float) $group->system_fee_total * 100),
                    'currency' => 'PHP',
                    'quantity' => 1,
                ];
            }
            if ((float) $group->rider_tip > 0) {
                $lineItems[] = [
                    'name' => 'Rider Tips',
                    'amount' => (int) round($group->rider_tip * 100),
                    'currency' => 'PHP',
                    'quantity' => 1,
                ];
            }
            $existing = Payment::where('payable_type', GroupCheckout::class)
                ->where('payable_id', $group->id)
                ->where('status', 'paid')
                ->first();
            if ($existing) {
                return $this->errorResponse('This group order has already been paid.', 422);
            }
        } elseif ($payableType === 'ride_penalty') {
            // Stage C (2026-11-18): the tourist pays an OWED cancellation fee
            // online, on its own — never added to a ride's order amounts.
            $penalty = \App\Models\RideCancellationPenalty::with('cancelledOrder:id,order_number')
                ->where('id', $payableId)
                ->where('tourist_id', $user->id)
                ->firstOrFail();
            if ($penalty->status !== \App\Models\RideCancellationPenalty::STATUS_OWED) {
                return $this->errorResponse($penalty->status === \App\Models\RideCancellationPenalty::STATUS_COLLECTED
                    ? 'This cancellation fee has already been paid.'
                    : 'This cancellation fee is not owed (it is under review or disputed), so there is nothing to pay.', 422);
            }
            $amount = (int) round((float) $penalty->penalty_amount * 100);
            $rideNumber = $penalty->cancelledOrder?->order_number ?? (string) $penalty->cancelled_order_id;
            $description = 'Track-Tour cancellation fee for ride #'.$rideNumber;
            $referenceNumber = 'CXL-'.$penalty->id;
            $lineItems = [[
                'name' => 'Cancellation fee (ride '.$rideNumber.')',
                'amount' => $amount,
                'currency' => 'PHP',
                'quantity' => 1,
            ]];
            $existing = Payment::where('payable_type', \App\Models\RideCancellationPenalty::class)
                ->where('payable_id', $penalty->id)
                ->where('status', 'paid')
                ->first();
            if ($existing) {
                return $this->errorResponse('This cancellation fee has already been paid.', 422);
            }
        } else {
            $booking = Booking::where('id', $payableId)
                ->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->orWhereNull('user_id');
                })
                ->firstOrFail();
            // Resort reservations (Stage 8): only a GCash reservation still inside its
            // 30-minute hold can be paid; after that the units are released.
            if ($booking->isResortReservation()) {
                if ((int) $booking->user_id !== (int) $user->id) {
                    return $this->notFoundResponse('Reservation not found.');
                }
                if (! app(\App\Services\ResortReservationService::class)->awaitingPayment($booking) || $booking->status !== Booking::STATUS_PENDING) {
                    return $this->errorResponse('This reservation is not waiting for a GCash payment.', 422);
                }
                if ($booking->payment_due_at?->isPast()) {
                    return $this->errorResponse('The time to pay for this reservation has run out. Please reserve again.', 422);
                }
            }
            $amount = (int) round($booking->total_amount * 100);
            $description = 'Track-Tour Booking #'.$booking->booking_number;
            $referenceNumber = $booking->booking_number;
            $existing = Payment::where('payable_type', Booking::class)
                ->where('payable_id', $booking->id)
                ->where('status', 'paid')
                ->first();
            if ($existing) {
                return $this->errorResponse('This booking has already been paid.', 422);
            }
        }

        // Owner decision 2026-11-23: owed cancellation fees are added to the
        // next ride or food order payment — one line each on the same
        // checkout. They stay separate records (payment_penalty_items) and
        // never become order money (paid amount / refund limit exclude them).
        $owedFees = collect();
        if ($payableType === 'order' || $payableType === 'group_order') {
            $owedFees = app(\App\Services\RideCancellationPenaltyService::class)
                ->owedForCheckout($user->id, $payableType === 'order' ? $order->id : null);
            foreach ($owedFees as $fee) {
                $cents = (int) round((float) $fee->penalty_amount * 100);
                $lineItems[] = [
                    'name' => 'Cancellation fee (ride '.($fee->cancelledOrder?->order_number ?? $fee->cancelled_order_id).')',
                    'amount' => $cents,
                    'currency' => 'PHP',
                    'quantity' => 1,
                ];
                $amount += $cents;
            }
            if ($owedFees->isNotEmpty()) {
                $description .= ' + cancellation fee';
            }
        }

        if (! $this->paymongo->isConfigured()) {
            return $this->errorResponse('Payment gateway is not configured. Please contact support.', 503);
        }

        $paymentNumber = 'PAY-'.Str::upper(Str::random(12));
        $frontendUrl = $this->resolveFrontendUrl($request);
        // A ride's payment page returns to the ride, not to a food order (2026-11-18).
        $returnKind = $payableType === 'order' && isset($order) && $order instanceof Order && $order->order_type === 'transport' ? '&kind=ride' : '';
        $backendUrl = rtrim(config('app.url', 'http://localhost'), '/');

        $session = $this->paymongo->createCheckoutSession([
            'amount' => $amount,
            'currency' => 'PHP',
            'description' => $description,
            'reference_number' => $referenceNumber,
            'line_items' => in_array($payableType, ['order', 'group_order', 'ride_penalty']) ? $lineItems : null,
            // "Pay online" opens PayMongo with GCash and QR Ph (2026-11-18); the
            // payment stays method 'gcash' (online via PayMongo) for settlement
            // and refunds, and Payment::paidVia() tells which one was used.
            'payment_method_types' => $validated['method'] === 'gcash' ? (config('services.paymongo.online_methods') ?: ['gcash']) : ['card'],
            'success_url' => $frontendUrl.'/payment/callback?payment_number='.$paymentNumber.'&status=success&payable_type='.$payableType.'&payable_id='.$payableId.$returnKind,
            'cancel_url' => $frontendUrl.'/payment/callback?payment_number='.$paymentNumber.'&status=cancelled&payable_type='.$payableType.'&payable_id='.$payableId.$returnKind,
            'metadata' => [
                'payable_type' => $payableType,
                'payable_id' => (string) $payableId,
                'user_id' => (string) $user->id,
                'payment_number' => $paymentNumber,
            ],
        ]);

        if (! $session || empty($session['id'])) {
            return $this->errorResponse('Failed to initialize payment. Please try again.', 502);
        }

        $attributes = $session['attributes'] ?? [];
        $checkoutUrl = $attributes['checkout_url'] ?? null;

        if (! $checkoutUrl) {
            return $this->errorResponse('Failed to initialize payment. Please try again.', 502);
        }

        try {
            $payment = Payment::create([
                'payment_number' => $paymentNumber,
                'payable_type' => match ($payableType) {
                    'order' => Order::class,
                    'group_order' => GroupCheckout::class,
                    'ride_penalty' => \App\Models\RideCancellationPenalty::class,
                    default => Booking::class,
                },
                'payable_id' => $payableId,
                'user_id' => $user->id,
                'amount' => $amount / 100,
                'method' => $validated['method'],
                'provider' => 'paymongo',
                'provider_payment_id' => $session['id'],
                'status' => 'pending',
                'description' => $description,
                'metadata' => $session,
            ]);
            foreach ($owedFees as $fee) {
                \App\Models\PaymentPenaltyItem::create([
                    'payment_id' => $payment->id,
                    'penalty_id' => $fee->id,
                    'amount' => (float) $fee->penalty_amount,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('PayMongo checkout created but local payment persistence failed', [
                'payment_number' => $paymentNumber,
                'provider_checkout_id' => $session['id'] ?? null,
                'payable_type' => $payableType,
                'payable_id' => $payableId,
                'exception' => $e->getMessage(),
            ]);

            return $this->errorResponse('Payment was started but could not be recorded. Please contact support.', 503);
        }

        return $this->successResponse([
            'payment_number' => $paymentNumber,
            'checkout_url' => $checkoutUrl,
            'cancellation_fees' => round((float) $owedFees->sum('penalty_amount'), 2),
        ]);
    }

    private function resolveFrontendUrl(Request $request): string
    {
        $origin = rtrim(trim((string) $request->header('Origin', '')), '/');
        $allowedOrigins = (array) config('cors.allowed_origins', []);
        if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
            $host = strtolower((string) (parse_url($origin, PHP_URL_HOST) ?? ''));
            if (! in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
                return $origin;
            }
        }

        $candidates = [
            (string) config('app.frontend_url', ''),
            (string) config('app.url', ''),
        ];

        foreach ($candidates as $candidate) {
            $candidate = rtrim(trim($candidate), '/');
            if (! preg_match('#^https?://#i', $candidate)) {
                continue;
            }

            $host = strtolower((string) (parse_url($candidate, PHP_URL_HOST) ?? ''));
            if (! in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
                return $candidate;
            }
        }

        return 'http://localhost:3000';
    }

    public function paymongoReturn(Request $request): RedirectResponse
    {
        $paymentNumber = $request->query('payment_number');
        $status = $request->query('status', 'unknown');

        if ($paymentNumber && $status === 'success') {
            $payment = Payment::where('payment_number', $paymentNumber)->first();
            if ($payment && $payment->status === 'pending' && $payment->provider_payment_id) {
                $this->verifyAndConfirmPayment($payment);
            }
        }

        $frontendUrl = rtrim(config('app.frontend_url', 'http://localhost:3000'), '/');
        $query = array_filter([
            'payment_number' => $paymentNumber,
            'status' => $status,
            'payable_type' => $request->query('payable_type', 'order'),
            'payable_id' => $request->query('payable_id'),
        ], static fn ($value) => $value !== null && $value !== '');

        return redirect()->away($frontendUrl.'/payment/callback?'.http_build_query($query));
    }

    /**
     * Handle the redirect back from PayMongo after the user completes or cancels payment.
     *
     * This is NOT the source of truth for payment status.
     * The webhook is the source of truth.
     */
    public function callback(Request $request): JsonResponse
    {
        $paymentNumber = $request->query('payment_number');
        $status = $request->query('status', 'unknown');

        if (! $paymentNumber) {
            return $this->errorResponse('Invalid payment callback.', 400);
        }

        $payment = Payment::where('payment_number', $paymentNumber)
            ->where('user_id', Auth::id())
            ->first();

        if (! $payment) {
            return $this->errorResponse('Payment not found.', 404);
        }

        if ($status === 'cancelled') {
            if ($payment->status !== 'paid') {
                $payment->update([
                    'status' => 'cancelled',
                ]);
            }

            return $this->successResponse([
                'status' => $payment->status,
                'redirect' => $this->getRedirectUrl($payment, 'cancelled'),
            ]);
        }

        // For success redirect — just return current status.
        // The webhook is the source of truth and will mark as paid.
        return $this->successResponse([
            'status' => $payment->status,
            'redirect' => $this->getRedirectUrl($payment, $payment->status === 'paid' ? 'success' : 'pending'),
        ]);
    }

    /**
     * PayMongo webhook endpoint.
     *
     * This is the source of truth for payment status. Must be idempotent —
     * processing the same event twice must not cause side effects.
     *
     * P11.4: every webhook carries a stable event id (data.id). The event id is
     * recorded in `payment_webhook_events` inside the SAME transaction that
     * applies the financial transition, with UNIQUE(provider_event_id) as the
     * DB-level "already processed" backstop: a retried or concurrently
     * delivered webhook fails its insert and becomes a no-op — the handler can
     * never run a second time.
     */
    public function webhook(Request $request): JsonResponse
    {
        // Online payment switched off: nothing is processed (PayMongo retries
        // a 5xx later, so no event is lost if it is switched on again).
        if (! \App\Support\OnlinePayments::enabled()) {
            Log::warning('PayMongo webhook ignored: online payment is switched off');

            return response()->json(['status' => 'online_payments_disabled'], 503);
        }

        // Verify webhook signature
        $signatureHeader = $request->header('PayMongo-Signature', '');
        if (! $this->paymongo->verifyWebhookSignature($request->getContent(), $signatureHeader)) {
            Log::warning('PayMongo webhook signature verification failed');

            return response()->json(['status' => 'invalid_signature'], 400);
        }

        $payload = $request->all();
        $eventType = $payload['data']['attributes']['type'] ?? '';
        $eventData = $payload['data']['attributes']['data'] ?? [];

        Log::info('PayMongo webhook received', ['type' => $eventType]);

        $this->processWebhookEvent($eventType, $eventData, $this->webhookEventKey($payload, $eventType));

        return response()->json(['status' => 'ok']);
    }

    /**
     * Derive a stable, deterministic idempotency key for a webhook delivery.
     *
     * Prefers the stable PayMongo event id (data.id, retried/concurrent
     * deliveries reuse it verbatim); falls back to a type+resource composite
     * for legacy payload shapes, and finally to a payload hash so an event is
     * never processed twice even when the id is missing.
     */
    protected function webhookEventKey(array $payload, string $eventType): string
    {
        $event = $payload['data'] ?? [];
        $eventId = $event['id'] ?? null;
        if (is_string($eventId) && $eventId !== '') {
            return $eventId;
        }

        $data = $payload['data']['attributes']['data'] ?? [];
        $resourceId = $data['id'] ?? $data['checkout_session_id'] ?? null;
        if (is_string($resourceId) && $resourceId !== '') {
            return 'res|'.$eventType.'|'.$resourceId;
        }

        return 'raw|'.$eventType.'|'.md5(json_encode($payload) ?: (string) $eventType);
    }

    /**
     * Run a single webhook event exactly-once.
     *
     * The event-id insert and the handler run inside one transaction (the
     * "mark processed + process" atomicity). A UNIQUE violation on
     * provider_event_id — from a concurrent delivery or a retry — rolls back
     * to a no-op before the handler can run.
     */
    protected function processWebhookEvent(string $eventType, array $eventData, string $eventKey): void
    {
        if ($eventKey === '' || $eventType === '') {
            Log::warning('PayMongo webhook missing event type/key', ['type' => $eventType]);

            return;
        }

        DB::transaction(function () use ($eventType, $eventData, $eventKey) {
            try {
                $event = PaymentWebhookEvent::query()->create([
                    'provider_event_id' => $eventKey,
                    'event_type' => $eventType,
                    'processed_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException $e) {
                Log::info('PayMongo webhook already processed — no-op', ['event_key' => $eventKey]);

                return;
            }

            $this->dispatchWebhookEvent($eventType, $eventData, $event);
        });
    }

    protected function dispatchWebhookEvent(string $eventType, array $eventData, PaymentWebhookEvent $event): void
    {
        $paymentId = $this->resolveWebhookPaymentId($eventType, $eventData);
        if ($paymentId) {
            $event->update(['payment_id' => $paymentId, 'payload' => $eventData]);
        }

        match ($eventType) {
            'checkout_session.completed' => $this->handleCheckoutSessionCompleted($eventData),
            'checkout_session.payment.paid' => $this->handleCheckoutSessionPaymentPaid($eventData),
            'payment.paid', 'payment.succeeded' => $this->handlePaymentPaid($eventData),
            'payment.failed' => $this->handlePaymentFailed($eventData),
            'refund.pending', 'refund.succeeded', 'refund.failed', 'refund.updated',
            'payment.refunded', 'payment.refund.updated' => $this->handleRefundWebhook($eventType, $eventData),
            default => null,
        };
    }

    /**
     * Refund lifecycle events. `payment.refund.updated` and `payment.refunded`
     * are the documented PayMongo names (docs.paymongo.com webhook resource,
     * read 2026-11-12); the `refund.*` names are kept for compatibility.
     */
    private const REFUND_EVENTS = [
        'refund.pending', 'refund.succeeded', 'refund.failed', 'refund.updated',
        'payment.refunded', 'payment.refund.updated',
    ];

    /**
     * The refunds carried by a refund webhook, flattened.
     *
     * `payment.refund.updated` carries a refund resource
     * ({id: "ref_…", type: "refund", attributes: {payment_id, status, amount,
     * metadata, …}}). The `payment.refunded` payload is undocumented: when it
     * is a payment resource (id "pay_…") its id is a PAYMENT id and is never
     * used as a refund id — only refund resources found in its `refunds` list
     * are applied. Legacy flat shapes ({id, payment_id, status}) still work.
     *
     * @return list<array{id: string, status: ?string, payment_id: ?string, local_key: ?string, attributes: array}>
     */
    protected function refundsFromWebhook(array $eventData): array
    {
        $isPayment = ($eventData['type'] ?? null) === 'payment'
            || str_starts_with((string) ($eventData['id'] ?? ''), 'pay_');

        if ($isPayment) {
            $paymentId = (string) $eventData['id'];
            $resources = array_filter(
                (array) ($eventData['attributes']['refunds'] ?? []),
                fn ($r) => is_array($r) && (($r['type'] ?? null) === 'refund' || str_starts_with((string) ($r['id'] ?? ''), 'ref_')),
            );

            return array_values(array_map(fn (array $r) => $this->flattenRefund($r, $paymentId), $resources));
        }

        // Older payloads nested the refund one level down.
        $resource = isset($eventData['data']) && is_array($eventData['data']) && ! isset($eventData['id'])
            ? $eventData['data']
            : $eventData;

        return empty($resource['id']) ? [] : [$this->flattenRefund($resource, null)];
    }

    private function flattenRefund(array $resource, ?string $paymentId): array
    {
        $attributes = is_array($resource['attributes'] ?? null) ? $resource['attributes'] : [];
        $flat = array_merge(\Illuminate\Support\Arr::except($resource, ['attributes']), $attributes);
        $metadata = is_array($flat['metadata'] ?? null) ? $flat['metadata'] : [];

        return [
            'id' => (string) $resource['id'],
            'status' => isset($flat['status']) ? (string) $flat['status'] : null,
            'payment_id' => isset($flat['payment_id']) && $flat['payment_id'] !== '' ? (string) $flat['payment_id'] : $paymentId,
            'local_key' => isset($metadata['local_refund_key']) ? (string) $metadata['local_refund_key'] : null,
            'attributes' => $flat,
        ];
    }

    /**
     * Resolve the local payment affected by a webhook event, for audit linkage.
     */
    protected function resolveWebhookPaymentId(string $eventType, array $eventData): ?int
    {
        if (in_array($eventType, self::REFUND_EVENTS, true)) {
            // A refund's own id (ref_…) is never a payment reference. Lock the
            // payment through the refund's payment_id (serialising with the
            // refund processor's phase 3, which takes the same lock), else
            // through a refund we already recorded.
            foreach ($this->refundsFromWebhook($eventData) as $refund) {
                if ($refund['payment_id'] && ($payment = $this->lockPaymentByProvider([$refund['payment_id']], []))) {
                    return $payment->id;
                }
                if ($ledger = \App\Models\Refund::query()->where('provider_refund_id', $refund['id'])->first()) {
                    return $ledger->payment_id;
                }
            }

            return null;
        }

        $sessionId = $eventData['checkout_session_id'] ?? $eventData['payment_intent_id'] ?? null;
        $resourceId = $eventData['id'] ?? null;

        $payment = $this->lockPaymentByProvider((array) ($sessionId ?: []), (array) ($resourceId ?: []));
        return $payment?->id;
    }

    protected function handleCheckoutSessionCompleted(array $eventData): void
    {
        $sessionId = $eventData['id'] ?? null;
        $paymentId = $eventData['payment_intent_id'] ?? null;

        $payment = $this->lockPaymentByProvider((array) $sessionId, (array) $paymentId);

        if (! $payment) {
            return;
        }

        $sessionStatus = $eventData['status'] ?? '';
        if ($sessionStatus === 'completed') {
            if (! $payment->canApplyProviderVerdict('paid')) {
                return;
            }

            $payment->update([
                'status' => 'paid',
                'paid_at' => now(),
                'metadata' => array_merge($payment->metadata ?? [], ['checkout_session' => $eventData]),
            ]);
            $this->markPayablePaid($payment);

            $this->broadcastPaymentReceived($payment);
        } elseif (in_array($sessionStatus, ['expired', 'failed'], true)) {
            if (! $payment->canApplyProviderVerdict('failed')) {
                return;
            }

            $payment->update([
                'status' => 'failed',
                'failed_at' => now(),
            ]);
        }
    }

    protected function handleCheckoutSessionPaymentPaid(array $eventData): void
    {
        $sessionId = $eventData['checkout_session_id'] ?? null;
        $paymentId = $eventData['id'] ?? null;

        $payment = $this->lockPaymentByProvider((array) $sessionId, (array) $paymentId);

        if (! $payment) {
            return;
        }

        if (! $payment->canApplyProviderVerdict('paid')) {
            return;
        }

        $payment->update([
            'status' => 'paid',
            'paid_at' => now(),
            'provider_source_id' => $paymentId ?? $payment->provider_source_id,
            'metadata' => array_merge($payment->metadata ?? [], ['checkout_session_payment_paid' => $eventData]),
        ]);
        $this->markPayablePaid($payment);

        $this->broadcastPaymentReceived($payment);
    }

    protected function handlePaymentPaid(array $eventData): void
    {
        $paymentId = $eventData['id'] ?? null;

        $payment = $this->lockPaymentByProvider((array) $paymentId, (array) $paymentId);

        if (! $payment) {
            return;
        }

        if (! $payment->canApplyProviderVerdict('paid')) {
            return;
        }

        $payment->update([
            'status' => 'paid',
            'paid_at' => now(),
            'provider_source_id' => $paymentId ?? $payment->provider_source_id,
            'metadata' => array_merge($payment->metadata ?? [], ['webhook_data' => $eventData]),
        ]);
        $this->markPayablePaid($payment);

        $this->broadcastPaymentReceived($payment);
    }

    protected function handlePaymentFailed(array $eventData): void
    {
        $paymentId = $eventData['id'] ?? null;

        $payment = $this->lockPaymentByProvider((array) $paymentId, (array) $paymentId);

        if (! $payment) {
            return;
        }

        // Never downgrade a successful/refunded payment (late or out-of-order
        // payment.failed), and never resurrect an in-flight refund.
        if (! $payment->canApplyProviderVerdict('failed')) {
            return;
        }

        $payment->update([
            'status' => 'failed',
            'failed_at' => now(),
        ]);
    }

    /**
     * Look up a payment by provider references and lock its row so concurrent
     * webhook deliveries for the same payment serialize on the row lock: the
     * loser re-reads the already-applied state and its transition is guarded
     * into a no-op.
     */
    protected function lockPaymentByProvider(array $primaryRefs, array $secondaryRefs): ?Payment
    {
        $refs = collect(array_merge($primaryRefs, $secondaryRefs))
            ->filter(fn ($ref) => is_string($ref) && $ref !== '')
            ->unique()
            ->values()
            ->all();

        if ($refs === []) {
            return null;
        }

        return Payment::query()
            ->where(function ($q) use ($refs) {
                foreach (array_values($refs) as $index => $ref) {
                    if ($index === 0) {
                        $q->where(fn ($inner) => $inner->where('provider_payment_id', $ref)->orWhere('provider_source_id', $ref));
                    } else {
                        $q->orWhere(fn ($inner) => $inner->where('provider_payment_id', $ref)->orWhere('provider_source_id', $ref));
                    }
                }
            })
            ->lockForUpdate()
            ->first();
    }

    protected function broadcastPaymentReceived(Payment $payment): void
    {
        $businessId = $payment->payable?->business_id;
        if ($businessId) {
            event(new PaymentReceived($payment, $businessId));
        }
    }

    /**
     * Handle a PayMongo refund lifecycle webhook.
     *
     * Idempotent: re-delivered events converge to the same state, never create
     * a second provider refund, never duplicate ledger effects, and never
     * downgrade a successful refund. refund.pending / refund.succeeded /
     * refund.failed are authoritative by event type; payment.refund.updated
     * and refund.updated read the refund's own status (pending / processing
     * stay pending; succeeded; failed keeps the payment retryable).
     */
    protected function handleRefundWebhook(string $eventType, array $eventData): void
    {
        $refunds = $this->refundsFromWebhook($eventData);

        if ($refunds === []) {
            // e.g. payment.refunded carrying only a payment resource: nothing
            // identifies the refund, so leave it to payments:reconcile-refunds.
            Log::warning('Refund webhook without an identifiable refund — left to reconciliation', ['type' => $eventType]);

            return;
        }

        $isPaymentResource = ($eventData['type'] ?? null) === 'payment' || str_starts_with((string) ($eventData['id'] ?? ''), 'pay_');

        foreach ($refunds as $refund) {
            $status = match (true) {
                $eventType === 'refund.pending' => 'pending',
                $eventType === 'refund.succeeded' => 'succeeded',
                $eventType === 'refund.failed' => 'failed',
                // Legacy refund-shaped payment.refunded: the refund completed.
                $eventType === 'payment.refunded' && ! $isPaymentResource => 'succeeded',
                default => $refund['status'] ?: 'pending',
            };

            app(PaymentRefundProcessor::class)->applyProviderStatus(
                providerRefundId: $refund['id'],
                providerStatus: $status,
                paymentId: $refund['payment_id'],
                attributes: $refund['attributes'],
                localRefundKey: $refund['local_key'],
            );
        }
    }

    /**
     * Get payment status.
     */
    public function status(Request $request, string $paymentNumber): JsonResponse
    {
        $payment = Payment::where('payment_number', $paymentNumber)
            ->where('user_id', Auth::id())
            ->first();

        if (! $payment) {
            return $this->errorResponse('Payment not found.', 404);
        }

        // Fallback: if still pending, check PayMongo directly
        if ($payment->status === 'pending' && $payment->provider_payment_id) {
            $this->verifyAndConfirmPayment($payment);
        }

        return $this->successResponse($this->paymentStatusData($payment));
    }

    /**
     * Verify a pending payment directly with PayMongo API and confirm if paid.
     * Fallback when webhooks are not configured.
     */
    public function checkAndConfirm(Request $request, string $paymentNumber): JsonResponse
    {
        $payment = Payment::where('payment_number', $paymentNumber)->first();

        if (! $payment) {
            return $this->errorResponse('Payment not found.', 404);
        }

        if ($payment->status === 'paid') {
            return $this->successResponse($this->paymentStatusData($payment));
        }

        if ($payment->provider_payment_id) {
            $this->verifyAndConfirmPayment($payment);
        }

        $payment->refresh();

        return $this->successResponse($this->paymentStatusData($payment));
    }

    protected function paymentStatusData(Payment $payment): array
    {
        return [
            'payment_number' => $payment->payment_number,
            'status' => $payment->status,
            'amount' => $payment->amount,
            'method' => $payment->method,
            'paid_at' => $payment->paid_at,
            'payable_type' => match ($payment->payable_type) {
                Order::class => 'order',
                GroupCheckout::class => 'group_order',
                \App\Models\RideCancellationPenalty::class => 'ride_penalty',
                default => 'booking',
            },
            'order_id' => $payment->payable_type === Order::class ? $payment->payable_id : null,
            'group_order_id' => $payment->payable_type === GroupCheckout::class ? $payment->payable_id : null,
            // 'transport' = a ride: the return page goes back to the ride.
            'order_type' => $payment->payable_type === Order::class ? Order::whereKey($payment->payable_id)->value('order_type') : null,
        ];
    }

    /**
     * Verify a pending payment directly with PayMongo API and confirm if paid.
     * Fallback when webhooks are not configured.
     */
    protected function verifyAndConfirmPayment(Payment $payment): void
    {
        try {
            $sessionId = $payment->provider_payment_id;
            $response = \Illuminate\Support\Facades\Http::withHeaders([
                'Authorization' => 'Basic '.base64_encode(config('services.paymongo.secret_key', '').':'),
                'Accept' => 'application/json',
            ])->timeout(10)->get("https://api.paymongo.com/v1/checkout_sessions/{$sessionId}");

            if (! $response->successful()) {
                return;
            }

            $session = $response->json('data.attributes', []);
            $sessionStatus = $session['status'] ?? '';
            $intentStatus = $session['payment_intent']['attributes']['status'] ?? '';

            $isPaid = $sessionStatus === 'completed' || $intentStatus === 'succeeded';

            if ($isPaid) {
                DB::transaction(function () use ($payment, $session) {
                    $locked = Payment::query()->lockForUpdate()->find($payment->id);

                    if (! $locked || ! $locked->canApplyProviderVerdict('paid')) {
                        return;
                    }

                    $locked->update([
                        'status' => 'paid',
                        'paid_at' => now(),
                        'provider_source_id' => $session['payment_intent']['id'] ?? ($session['payment_intent']['attributes']['id'] ?? $locked->provider_source_id),
                        'metadata' => array_merge($locked->metadata ?? [], [
                            'verified_via' => 'checkAndConfirm',
                            'checkout_session' => $session,
                        ]),
                    ]);
                    $this->markPayablePaid($locked);
                    Log::info('Payment confirmed via checkAndConfirm', ['payment_number' => $locked->payment_number]);
                });
            } elseif (in_array($sessionStatus, ['expired', 'failed']) || in_array($intentStatus, ['failed', 'canceled', 'awaiting_payment_method'])) {
                DB::transaction(function () use ($payment) {
                    $locked = Payment::query()->lockForUpdate()->find($payment->id);

                    if (! $locked || ! $locked->canApplyProviderVerdict('failed')) {
                        return;
                    }

                    $locked->update([
                        'status' => 'failed',
                        'failed_at' => now(),
                    ]);
                });
            }
        } catch (\Exception $e) {
            Log::error('checkAndConfirm failed', ['payment_number' => $payment->payment_number, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Refund a payment.
     *
     * Provider-authoritative (P11.3): the payment is only ever marked refunded
     * after PayMongo confirms the refund succeeded. A provider failure returns
     * 502 and keeps the payment 'paid' (retryable); a provider-pending refund
     * becomes 'pending_refund' and is settled by the refund webhook or the
     * reconciliation command — never by this local endpoint.
     */
    public function refund(Request $request, string $paymentNumber): JsonResponse
    {
        $validated = $request->validate([
            'amount' => 'nullable|integer|min:1',
            'reason' => 'nullable|string|max:255',
        ]);

        $payment = Payment::where('payment_number', $paymentNumber)
            ->where('user_id', Auth::id())
            ->first();

        if (! $payment) {
            return $this->errorResponse('Payment not found.', 404);
        }

        if ($payment->status === 'refunded') {
            return $this->errorResponse('This payment has already been refunded.', 422);
        }

        if ($payment->status === 'pending_refund') {
            return $this->errorResponse('A refund is already being processed for this payment.', 422);
        }

        if ($payment->status !== 'paid') {
            return $this->errorResponse('Only paid payments can be refunded.', 422);
        }

        if (! $payment->provider_source_id && ! $payment->provider_payment_id) {
            return $this->errorResponse('No PayMongo payment ID found for this payment.', 422);
        }

        // No amount = everything still refundable (the whole payment when no
        // partial refund was made before). The processor enforces the cap.
        $remaining = app(PaymentRefundProcessor::class)->refundTotals($payment)['remaining'];
        $amountPesos = ($validated['amount'] ?? (int) round($remaining * 100)) / 100;

        $result = app(PaymentRefundProcessor::class)->initiateRefund(
            payment: $payment,
            amount: (float) $amountPesos,
            reason: $validated['reason'] ?? '',
            userId: Auth::id(),
        );

        return match ($result['status']) {
            'provider_error' => $this->errorResponse('Refund failed. Please try again.', 502),
            'already_refunded' => $this->errorResponse('This payment has already been refunded.', 422),
            'in_flight' => $this->errorResponse('A refund is already being processed for this payment.', 422),
            'not_refundable', 'no_provider_ref' => $this->errorResponse('Only paid payments can be refunded.', 422),
            'blocked_after_acceptance' => $this->errorResponse('A rider has accepted this order, so it can no longer be refunded.', 422),
            'exceeds_remaining' => $this->errorResponse('The refund is more than the ₱'.number_format((float) ($result['remaining'] ?? 0), 2).' still refundable on this payment.', 422),
            default => null, // 'succeeded' | 'pending'
        } ?? (function () use ($payment, $result, $amountPesos) {
            $refundStatus = $result['status'];

            // The processor already finalized the payment, the refunds ledger,
            // and the payable. Only a FULLY refunded order is cancelled — a
            // partial refund leaves the order (and payment) going.
            $fresh = $payment->fresh();
            if ($refundStatus === 'succeeded' && $fresh->status === 'refunded') {
                $payable = $fresh->payable;
                if ($payable instanceof Order && $payable->status !== 'cancelled') {
                    $payable->update(['status' => 'cancelled']);
                }
            }

            return $this->successResponse([
                'refund_id' => $result['refund_id'],
                'status' => $refundStatus,
                'amount' => $amountPesos,
            ]);
        })();
    }

    /**
     * Order statuses of a food order already under way (rider accepted / food
     * being made / on the road). Paying such an order online records the
     * payment without restarting its flow.
     */
    private const IN_PROGRESS_ORDER_STATUSES = ['accepted', 'preparing', 'ready', 'picked_up', 'in_transit', 'arrived_destination'];

    /**
     * Closed before the money arrived (e.g. the tourist cancelled while the
     * GCash checkout was still finishing). A payment landing here must never
     * revive the order or dispatch a rider (bug found 2026-11-10): the money is
     * recorded and refunded through the provider-authoritative refund flow.
     */
    private const CLOSED_ORDER_STATUSES = ['cancelled', 'cancelled_by_tourist', 'rejected', 'refunded'];

    /** The order is now paid online; its status / progress is left as it is. */
    private function recordOnlinePaymentOnly(Order $order, float $amount, string $method): void
    {
        $order->update([
            'paid_amount' => $amount,
            'payment_method' => $method,
            'payment_status' => 'paid',
        ]);
    }

    protected function markPayablePaid(Payment $payment): void
    {
        $payable = $payment->payable;

        if (! $payable) {
            return;
        }

        // Stage C (2026-11-18): an owed ride cancellation fee paid online. It
        // has no order amounts; a payment landing after the fee was already
        // collected (e.g. in cash) is escalated for a manual refund.
        if ($payable instanceof \App\Models\RideCancellationPenalty) {
            app(\App\Services\RideCancellationPenaltyService::class)->collectOnline($payable, $payment);

            return;
        }

        // 2026-11-23: owed cancellation fees carried by this ride / food
        // payment are marked collected (once); the order's paid amount is the
        // payment minus that fee portion.
        $feePortion = app(\App\Services\RideCancellationPenaltyService::class)->applyOnlinePayment($payment);
        $orderPaid = round((float) $payment->amount - $feePortion, 2);

        // Authoritative-once guard (P11.4): a payable whose payment_status is
        // already 'paid' has been finalized by the first paid payment.
        // Concurrent/distinct webhook events converging on the same payable can
        // never re-run the paid side effects (amounts, acceptance timestamps,
        // dispatch, group fan-out).
        if ((string) $payable->getAttribute('payment_status') === 'paid') {
            return;
        }

        // Transport rides are finalized by the delivery lifecycle, never by
        // payment. Record only the paid state: never flip status to
        // waiting_restaurant, never start preparation/dispatch fan-out, and
        // never resurrect a cancelled ride into an active food flow.
        if ($payable instanceof Order && $payable->order_type === 'transport') {
            // The rider switched this ride to cash at the drop-off and
            // collected it: a GCash payment landing afterwards never turns
            // the ride back to GCash — it is recorded and escalated for a
            // manual refund (2026-11-18).
            if (app(\App\Services\RidePaymentService::class)->handleLatePaymentAfterCashSwitch($payable, $payment)) {
                return;
            }

            $payable->update([
                'paid_amount' => $orderPaid,
                'payment_method' => $payment->method,
                'payment_status' => 'paid',
            ]);
            // The rider is waiting at the drop-off to confirm it.
            DB::afterCommit(fn () => app(\App\Services\RidePaymentService::class)->notifyPaid($payable));

            // Stage 4: money that lands on a ride cancelled meanwhile (e.g. a
            // checkout opened before the cancellation) is refunded through the
            // provider-authoritative refund path, as for food orders.
            if (in_array($payable->status, self::CLOSED_ORDER_STATUSES, true)) {
                Log::warning('Payment received for a cancelled ride; refunding', ['order_id' => $payable->id, 'payment_id' => $payment->id]);
                $orderId = $payable->id;
                DB::afterCommit(function () use ($orderId) {
                    $order = Order::find($orderId);
                    if ($order) {
                        app(\App\Services\OrderRefundService::class)->refundPaidOrder($order, 'Payment received after the ride was cancelled');
                    }
                });
            }

            return;
        }

        if ($payable instanceof Order && in_array($payable->status, self::CLOSED_ORDER_STATUSES, true)) {
            $payable->update([
                'paid_amount' => $orderPaid,
                'payment_method' => $payment->method,
                'payment_status' => 'paid',
            ]);
            Log::warning('Payment received for a closed order; refunding', ['order_id' => $payable->id, 'status' => $payable->status, 'payment_id' => $payment->id]);
            $orderId = $payable->id;
            DB::afterCommit(function () use ($orderId) {
                $order = Order::find($orderId);
                if ($order) {
                    app(\App\Services\OrderRefundService::class)->refundPaidOrder($order, 'Payment received after the order was cancelled');
                }
            });

            return;
        }

        // A cash-on-delivery order paid online while it is already under way
        // ("Complete payment" in the tourist's To Pay tab): record the online
        // payment only. The order keeps its progress (no new acceptance
        // window, no re-dispatch). No longer 'cash', every COD step drops
        // away: the restaurant does not confirm a rider payment before Ready
        // (CodPickupPaymentGuard), the rider buys nothing and collects no cash
        // (NearestRiderService::isCodDelivery). Decision 2026-11-10.
        if ($payable instanceof Order && in_array($payable->status, self::IN_PROGRESS_ORDER_STATUSES, true)) {
            $this->recordOnlinePaymentOnly($payable, $orderPaid, (string) $payment->method);

            return;
        }

        if ($payable instanceof Order && ! in_array($payable->status, ['accepted', 'preparing', 'ready', 'delivered', 'completed'])) {
            $payable->update([
                'paid_amount' => $orderPaid,
                'payment_method' => $payment->method,
                'payment_status' => 'paid',
                'status' => 'waiting_restaurant',
                'acceptance_started_at' => now(),
                'acceptance_deadline' => now()->addMinutes(10),
            ]);

            // Dispatch immediately: riders are offered the trip before the
            // restaurant starts preparing. Preparation is gated on the rider's
            // acceptance (see PreparationStartService).
            if ($payable->order_type === 'delivery') {
                try {
                    app(\App\Services\SmartDispatchService::class)->scheduleDispatch($payable->fresh());
                } catch (\Exception $e) {
                    Log::warning('Dispatch after payment failed', [
                        'order_id' => $payable->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            } else {
                // Pickup food orders need no rider: paid → preparation starts.
                try {
                    app(\App\Services\PreparationStartService::class)->startForOrder($payable->fresh());
                } catch (\Exception $e) {
                    Log::warning('Preparation start after payment failed', [
                        'order_id' => $payable->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        } elseif ($payable instanceof GroupCheckout && $payable->payment_status !== 'paid') {
            $payable->update([
                'paid_amount' => $orderPaid,
                'payment_method' => $payment->method,
                'payment_status' => 'paid',
            ]);

            // Fan out: mark each child order paid/ready for restaurant acceptance.
            // Children closed before the money arrived stay closed and are
            // refunded (never revived / dispatched).
            $orders = $payable->orders()->get();
            $closedChildIds = [];
            foreach ($orders as $childOrder) {
                if (in_array($childOrder->status, self::CLOSED_ORDER_STATUSES, true)) {
                    $closedChildIds[] = $childOrder->id;
                } elseif (in_array($childOrder->status, self::IN_PROGRESS_ORDER_STATUSES, true)) {
                    // Already under way (COD paid online mid-way): record the payment only.
                    $this->recordOnlinePaymentOnly($childOrder, (float) $childOrder->total, (string) $payment->method);
                } elseif (! in_array($childOrder->status, ['accepted', 'preparing', 'ready', 'delivered', 'completed'])) {
                    $childOrder->update([
                        'paid_amount' => $childOrder->total,
                        'payment_method' => $payment->method,
                        'payment_status' => 'paid',
                        'status' => 'waiting_restaurant',
                        'acceptance_started_at' => now(),
                        'acceptance_deadline' => now()->addMinutes(10),
                    ]);
                }
            }

            if ($closedChildIds !== []) {
                Log::warning('Group payment received for closed orders; refunding them', ['group_order_id' => $payable->id, 'order_ids' => $closedChildIds]);
                DB::afterCommit(function () use ($closedChildIds) {
                    foreach (Order::whereIn('id', $closedChildIds)->get() as $closed) {
                        app(\App\Services\OrderRefundService::class)->refundPaidGroupChild($closed, 'Payment received after the order was cancelled');
                    }
                });
            }
            $orders = $orders->reject(fn (Order $o) => in_array($o->id, $closedChildIds, true))->values();

            // One group checkout => ONE physical delivery with ONE rider trip
            // (step 4/5). The single group trip is dispatched, never a
            // per-restaurant delivery. Nothing to dispatch when every
            // restaurant order was closed before the money arrived.
            if ($orders->isEmpty()) {
                // nothing left to fulfil
            } elseif ($payable->order_type === 'delivery') {
                try {
                    app(\App\Services\SmartDispatchService::class)->scheduleGroupDispatch($payable->fresh());
                } catch (\Exception $e) {
                    Log::warning('Dispatch after group payment failed', [
                        'group_order_id' => $payable->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            } else {
                // Pickup groups need no rider: paid → preparation starts.
                foreach ($orders as $childOrder) {
                    try {
                        app(\App\Services\PreparationStartService::class)->startForOrder($childOrder->fresh());
                    } catch (\Exception $e) {
                        Log::warning('Preparation start after group payment failed', [
                            'order_id' => $childOrder->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            $payable->refreshAggregateStatus();
        } elseif ($payable instanceof Booking && $payable->isResortReservation()) {
            // Resort reservations (Stage 8): in time → paid and sent to the owner;
            // too late (expired / cancelled) → recorded and refunded in full.
            app(\App\Services\ResortReservationService::class)->recordPayment($payable, $payment);
        } elseif ($payable instanceof Booking && $payable->status !== 'completed') {
            $payable->update([
                'paid_amount' => $orderPaid,
                'payment_status' => 'paid',
            ]);
        }
    }

    protected function getRedirectUrl(Payment $payment, string $result): string
    {
        $base = config('app.frontend_url', 'http://localhost:3000');
        $route = '/tourist/payment-success';

        if ($payment->payable_type === Order::class) {
            $params = http_build_query([
                'order_id' => $payment->payable_id,
                'payment_number' => $payment->payment_number,
                'status' => $result,
            ]);
        } elseif ($payment->payable_type === GroupCheckout::class) {
            $params = http_build_query([
                'group_order_id' => $payment->payable_id,
                'payment_number' => $payment->payment_number,
                'status' => $result,
            ]);
        } else {
            $params = http_build_query([
                'booking_id' => $payment->payable_id,
                'payment_number' => $payment->payment_number,
                'status' => $result,
            ]);
        }

        return $route.'?'.$params;
    }
}
