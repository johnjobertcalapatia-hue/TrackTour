<?php

namespace App\Http\Controllers\Tourist;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\GroupCheckout;
use App\Models\Order;
use App\Services\TouristOrderPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * GET /tourist/history (tab = food | transport | bookings).
 *
 * Security review Phase 1.1 (2026-12-04): rows are the signed-in tourist's
 * own (user_id, or for records without an owner the trimmed, case-insensitive
 * customer e-mail; a blank e-mail never matches), and every row is built from
 * TouristOrderPresenter's allowlists. Matching by e-mail alone listed another
 * account's orders once that account's old address was reused, and the raw
 * models carried restaurant registration and owner data, refund provider ids
 * and failure reasons, rider pay and internal delivery-proof paths.
 */
class HistoryController extends Controller
{
    public function __construct(private TouristOrderPresenter $presenter)
    {
    }

    public function index(Request $request)
    {
        $user = Auth::user();
        $tab = $request->input('tab', 'food');

        if ($tab === 'transport') {
            $trips = TouristOrderPresenter::whereOwnedBy(Order::query(), $user)
                ->where('order_type', 'transport')
                ->with('business')
                ->orderBy('created_at', 'desc')
                ->paginate(10)
                ->through(fn (Order $trip) => $this->presenter->order($trip));

            return $this->successResponse(compact('trips'));
        }

        if ($tab === 'bookings') {
            $bookings = TouristOrderPresenter::whereOwnedBy(Booking::query(), $user)
                ->with('business.category')
                ->orderBy('created_at', 'desc')
                ->paginate(10)
                // Hotel stays share booking_type 'resort' (Hotels Phase 1): the presenter labels them 'hotel'.
                ->through(fn (Booking $booking) => $this->presenter->booking($booking));

            return $this->successResponse(compact('bookings'));
        }

        // Default: food orders — include standalone orders AND group checkouts
        $standaloneOrders = TouristOrderPresenter::whereOwnedBy(Order::query(), $user)
            ->where('order_type', '!=', 'transport')
            ->whereNull('group_order_id')
            ->with('business', 'items.business', 'items.offering')
            ->orderBy('created_at', 'desc')
            ->paginate(10)
            ->through(fn (Order $order) => $this->presenter->order($order, withItems: true));

        $groupOrders = TouristOrderPresenter::whereOwnedBy(GroupCheckout::query(), $user)
            ->whereHas('orders', fn ($q) => $q->where('order_type', '!=', 'transport'))
            ->with([
                'orders' => function ($q) {
                    $q->with('business', 'items.business', 'items.offering', 'delivery');
                },
                'delivery',
            ])
            ->orderBy('created_at', 'desc')
            ->paginate(10)
            ->through(fn (GroupCheckout $group) => $this->presenter->groupCheckout($group));

        return $this->successResponse([
            'orders' => $standaloneOrders,
            'group_orders' => $groupOrders,
        ]);
    }
}
