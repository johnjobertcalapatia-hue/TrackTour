<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hotels Phase 3: one physical room used by a confirmed hotel reservation on one
 * occupied night. UNIQUE(hotel_room_id, night) makes double-assignment
 * impossible at the database. Written only by HotelRoomAssignment.
 */
class BookingRoomNight extends Model
{
    protected $fillable = ['booking_id', 'booking_item_id', 'hotel_room_id', 'night', 'assigned_by'];

    protected function casts(): array
    {
        return ['night' => 'date:Y-m-d'];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(BookingItem::class, 'booking_item_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(HotelRoom::class, 'hotel_room_id');
    }
}
