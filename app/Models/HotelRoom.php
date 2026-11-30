<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Hotels Phase 2: one physical room of a hotel, under one of its room types.
 * Only `active` rooms count toward the room type's nightly inventory, minus
 * rooms under maintenance that night (HotelRoomInventory).
 */
class HotelRoom extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_INACTIVE];

    protected $fillable = ['business_id', 'resort_offering_id', 'identifier', 'identifier_key', 'floor', 'status', 'details', 'sort_order'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    /** "101 " and "101" are the same room; so are "a-2" and "A-2". */
    public static function keyFor(string $identifier): string
    {
        return mb_strtolower(trim($identifier));
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(ResortOffering::class, 'resort_offering_id')->withTrashed();
    }

    public function maintenance(): HasMany
    {
        return $this->hasMany(HotelRoomMaintenance::class)->orderBy('start_date');
    }

    /** Hotels Phase 3: the nights this room is given to reservations. */
    public function nights(): HasMany
    {
        return $this->hasMany(BookingRoomNight::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}
