<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Business;
use App\Models\Delivery;
use App\Models\GroupCheckout;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

/**
 * What a tourist may see of their own orders, group checkouts and bookings,
 * and whether a record is theirs (security review Phase 1.1, 2026-12-04).
 *
 * Raw models leaked the rider's mobile and GCash numbers, e-mail and home
 * address, the restaurant's TIN, DTI/SEC number, capital and owner, refund
 * provider ids and failure reasons, the rider's pay and cash, and the internal
 * delivery-proof path. Everything here is an allowlist: add a field only when
 * the tourist app needs it.
 *
 * The order, item, offering, business and delivery lists are the ones the
 * order-status page uses (FoodController::orderStatus, Patch B v3); keep them
 * in step.
 */
class TouristOrderPresenter
{
    public const ORDER_FIELDS = [
        'id', 'order_number', 'business_id', 'group_order_id', 'order_type', 'delivery_speed',
        'status', 'payment_method', 'payment_status',
        'subtotal', 'delivery_fee', 'rider_tip', 'discount', 'system_fee', 'total',
        'paid_amount', 'refunded_amount', 'refund_status', 'refund_amount', 'refund_requested_at', 'refunded_at',
        'delivery_address', 'delivery_latitude', 'delivery_longitude', 'notes',
        'rating', 'review', 'delivery_rating', 'rating_tags',
        'cancellation_reason', 'cancelled_at', 'accepted_at', 'completed_at', 'created_at', 'updated_at',
    ];

    public const ORDER_ITEM_FIELDS = [
        'id', 'order_id', 'business_id', 'offering_id', 'product_name', 'quantity',
        'unit_price', 'original_unit_price', 'sale_label', 'subtotal', 'notes', 'status', 'ready_at',
        'cancelled_quantity', 'cancellation_reason', 'cancelled_at', 'rejection_reason',
    ];

    public const OFFERING_FIELDS = ['id', 'name', 'image', 'images'];

    /** The restaurant (or resort) as the tourist sees it: name and location. */
    public const BUSINESS_FIELDS = ['id', 'business_name', 'name', 'address', 'latitude', 'longitude'];

    public const BUSINESS_CATEGORY_FIELDS = ['id', 'name'];

    public const DELIVERY_FIELDS = [
        'id', 'status', 'dispatch_status',
        'pickup_address', 'pickup_latitude', 'pickup_longitude',
        'delivery_address', 'delivery_latitude', 'delivery_longitude',
        'assigned_at', 'picked_up_at', 'delivered_at',
    ];

    /** The group receipt. No customer contact, user id or payment-provider rows. */
    public const GROUP_FIELDS = [
        'id', 'reference_number', 'order_type', 'delivery_speed', 'status',
        'payment_method', 'payment_status',
        'subtotal', 'delivery_total', 'system_fee_total', 'rider_tip', 'discount', 'grand_total',
        'paid_amount', 'refunded_amount',
        'delivery_address', 'delivery_latitude', 'delivery_longitude', 'notes',
        'created_at', 'updated_at',
    ];

    /** A booking in the tourist's history list. */
    public const BOOKING_FIELDS = [
        'id', 'booking_number', 'business_id', 'booking_type', 'status',
        'customer_name', 'check_in_date', 'check_out_date', 'check_in_time', 'guests',
        'subtotal', 'total_amount', 'paid_amount', 'payment_status', 'payment_option', 'refund_due',
        'notes', 'cancellation_reason', 'cancelled_at', 'confirmed_at', 'completed_at', 'payment_due_at',
        'created_at', 'updated_at',
    ];

    /**
     * The signed-in user owns the record: user_id when it has one; a record
     * without an owner (placed before user_id existed, or whose account was
     * deleted) only by its trimmed, case-insensitive customer e-mail. A blank
     * e-mail never matches (Patch B v3 rule, approved 2026-12-04).
     */
    public static function isOwner(mixed $ownerId, ?string $customerEmail, ?Authenticatable $user): bool
    {
        if ($user === null) {
            return false;
        }

        if ($ownerId !== null) {
            return (int) $ownerId === (int) $user->getAuthIdentifier();
        }

        $recordEmail = self::normalizeEmail($customerEmail);

        return $recordEmail !== '' && $recordEmail === self::normalizeEmail($user->email ?? null);
    }

    /**
     * The same rule as a query constraint, for tables with user_id and
     * customer_email columns (orders, group_checkouts, bookings).
     */
    public static function whereOwnedBy(Builder $query, User $user): Builder
    {
        $email = self::normalizeEmail($user->email);
        $table = $query->getModel()->getTable();

        return $query->where(function (Builder $owned) use ($user, $email, $table) {
            $owned->where("{$table}.user_id", $user->getKey());

            if ($email !== '') {
                $owned->orWhere(function (Builder $legacy) use ($email, $table) {
                    $legacy->whereNull("{$table}.user_id")
                        ->whereRaw("LOWER(TRIM({$table}.customer_email)) = ?", [$email]);
                });
            }
        });
    }

    private static function normalizeEmail(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    /**
     * One group checkout: the receipt, each restaurant's order with its items,
     * and the shared trip. Relations not already loaded are loaded here.
     *
     * @return array<string, mixed>
     */
    public function groupCheckout(GroupCheckout $group): array
    {
        $group->loadMissing(['orders.items.offering', 'orders.items.business', 'orders.business', 'orders.delivery', 'delivery']);

        $data = Arr::only($group->attributesToArray(), self::GROUP_FIELDS);
        $data['orders'] = $group->orders
            ->map(fn (Order $order) => $this->order($order, withItems: true, withDelivery: true))
            ->values()
            ->all();
        $data['delivery'] = $this->delivery($group->delivery);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function order(Order $order, bool $withItems = false, bool $withDelivery = false): array
    {
        $data = Arr::only($order->attributesToArray(), self::ORDER_FIELDS);
        $data['business'] = $this->business($order->business);

        if ($withItems) {
            $data['items'] = $order->items->map(function (OrderItem $item) {
                $itemData = Arr::only($item->attributesToArray(), self::ORDER_ITEM_FIELDS);
                $itemData['business'] = $this->business($item->business);
                $itemData['offering'] = $item->offering
                    ? Arr::only($item->offering->attributesToArray(), self::OFFERING_FIELDS)
                    : null;

                return $itemData;
            })->values()->all();
        }

        if ($withDelivery) {
            $data['delivery'] = $this->delivery($order->delivery);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function booking(Booking $booking): array
    {
        $data = Arr::only($booking->attributesToArray(), self::BOOKING_FIELDS);
        // Hotel stays share booking_type 'resort' (Hotels Phase 1): label them 'hotel'.
        $data['type_label'] = $booking->reportType();
        $data['business'] = $this->business($booking->business, withCategory: true);

        return $data;
    }

    /** @return array<string, mixed>|null */
    public function business(?Business $business, bool $withCategory = false): ?array
    {
        if ($business === null) {
            return null;
        }

        $data = Arr::only($business->attributesToArray(), self::BUSINESS_FIELDS);

        if ($withCategory) {
            $category = $business->category;
            $data['category'] = $category ? Arr::only($category->attributesToArray(), self::BUSINESS_CATEGORY_FIELDS) : null;
        }

        return $data;
    }

    /**
     * The trip as its customer sees it, with the rider reduced to id and
     * name: never a serialized User or UserProfile.
     *
     * @return array<string, mixed>|null
     */
    public function delivery(?Delivery $delivery): ?array
    {
        if ($delivery === null) {
            return null;
        }

        $data = Arr::only($delivery->attributesToArray(), self::DELIVERY_FIELDS);
        $data['rider'] = $this->rider($delivery->rider_id ? (int) $delivery->rider_id : null);

        return $data;
    }

    /** @return array{id: int, name: string|null}|null */
    private function rider(?int $riderId): ?array
    {
        if ($riderId === null) {
            return null;
        }

        $rider = User::query()->select(['id', 'name'])->find($riderId);

        return $rider ? ['id' => (int) $rider->id, 'name' => $rider->name] : null;
    }
}
