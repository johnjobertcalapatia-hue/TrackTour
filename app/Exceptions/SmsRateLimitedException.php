<?php

namespace App\Exceptions;

/**
 * No SMS was sent because the overall hourly SMS cap was reached (Stage 9
 * follow-up, S9-1). Like any {@see SmsUnavailableException} verification
 * stops, but callers can tell the person when to try again.
 */
class SmsRateLimitedException extends SmsUnavailableException
{
    public function __construct(string $message, public readonly int $retryAfter)
    {
        parent::__construct($message);
    }
}
