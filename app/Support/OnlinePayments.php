<?php

namespace App\Support;

/**
 * Master switch for online payment (PayMongo: GCash, QR Ph, card), 2026-12-04.
 *
 * PAYMENTS_ONLINE_ENABLED=false (the Hostinger launch while the PayMongo
 * account is deactivated) means:
 *   - every checkout accepts cash only (food, group food, rides) or "pay at
 *     the resort" (reservations); an online choice fails validation (422);
 *   - no payment session can be opened (503) and PaymongoService sends no
 *     request at all (isConfigured() is false), so refunds, status checks and
 *     the scheduled refund reconciliation never call PayMongo;
 *   - the PayMongo webhook processes nothing (503);
 *   - GET /api/payments/options tells the app to offer cash only.
 * Payments and refunds already on record are left exactly as they are.
 */
final class OnlinePayments
{
    public const UNAVAILABLE = 'Online payment is not available right now. Please pay in cash.';

    public const UNAVAILABLE_RESERVATION = 'Online payment is not available right now. Please choose to pay when you arrive.';

    /** Payment choices that never involve the online gateway. */
    private const OFFLINE = ['cash', 'pay_at_resort'];

    public static function enabled(): bool
    {
        return (bool) config('services.paymongo.enabled', true);
    }

    /** Validation rule: while online payment is off, only offline choices pass. */
    public static function rule(string $message = self::UNAVAILABLE): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail) use ($message): void {
            if ($value !== null && ! self::enabled() && ! in_array($value, self::OFFLINE, true)) {
                $fail($message);
            }
        };
    }
}
