<?php

namespace App\Models;

use App\Support\PhilippineMobile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserProfile extends Model
{
    protected $fillable = [
        'user_id',
        'first_name',
        'middle_name',
        'last_name',
        'suffix',
        'date_of_birth',
        'sex',
        'nationality',
        'mobile_number',
        'mobile_verified_at',
        'municipality_id',
        'barangay_id',
        'house_no_street',
        'zip_code',
        'avatar',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'mobile_verified_at' => 'datetime',
        ];
    }

    /**
     * A verified number stays verified only while it is the number that was
     * proven by SMS (Stage 9 follow-up, S9-2): any save that changes the
     * digits clears mobile_verified_at, whichever screen or service saved it.
     * Re-verifying the new number by SMS is M3 (deferred). A change of format
     * only (+639… to 09…, spaces) is the same number and keeps the status.
     *
     * Model events only: a query-builder update (profile()->update([...]))
     * bypasses this, so profile numbers are always saved through the model.
     */
    protected static function booted(): void
    {
        static::updating(function (UserProfile $profile) {
            if (! $profile->isDirty('mobile_number')) {
                return;
            }

            $before = PhilippineMobile::normalize($profile->getOriginal('mobile_number'));
            $after = PhilippineMobile::normalize($profile->mobile_number);

            if ($before !== $after) {
                $profile->mobile_verified_at = null;
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function municipality(): BelongsTo
    {
        return $this->belongsTo(Municipality::class);
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    public function getFullNameAttribute(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }
}
