<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One SMS attempt, for spending control and auditing. Never holds the text
 * or the code; the number is stored only as a SHA-256 hash.
 */
class SmsMessage extends Model
{
    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_BLOCKED = 'blocked_budget';

    /** Not sent: the overall hourly cap was reached (S9-1). */
    public const STATUS_BLOCKED_HOURLY = 'blocked_hourly';

    protected $fillable = [
        'purpose',
        'recipient_hash',
        'provider',
        'status',
        'provider_message_id',
        'cost_php',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'cost_php' => 'decimal:2',
        ];
    }
}
