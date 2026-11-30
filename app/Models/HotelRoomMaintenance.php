<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hotels Phase 2: a room out of service (maintenance / out of order) for the
 * nights start_date … end_date, both inclusive; it is back the night after.
 */
class HotelRoomMaintenance extends Model
{
    protected $table = 'hotel_room_maintenance';

    protected $fillable = ['hotel_room_id', 'start_date', 'end_date', 'reason', 'created_by'];

    protected function casts(): array
    {
        return ['start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d'];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(HotelRoom::class, 'hotel_room_id');
    }

    /** Periods that touch any night in [from, to] (Y-m-d). */
    public function scopeOverlapping(Builder $q, string $from, string $to): Builder
    {
        return $q->where('start_date', '<=', $to)->where('end_date', '>=', $from);
    }
}
