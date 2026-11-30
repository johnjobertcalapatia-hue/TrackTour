<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RideConversation extends Model
{
    protected $fillable = [
        'delivery_id',
        'rider_id',
        'assignment_generation',
        'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'assignment_generation' => 'integer',
            'superseded_at' => 'datetime',
        ];
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rider_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(RideMessage::class);
    }
}
