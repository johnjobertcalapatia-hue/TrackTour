<?php

namespace App\Services\Sms;

use App\Exceptions\SmsRateLimitedException;
use App\Exceptions\SmsUnavailableException;
use App\Models\SmsMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Sends an SMS through the configured provider, with spending control:
 * every attempt is recorded in sms_messages (no text, number hashed), sends
 * stop once this month's estimated spend would pass the budget, and warnings
 * are logged when spend crosses 70% and 90%.
 */
class SmsSender
{
    public const HOURLY_KEY = 'sms:hourly-cap';

    public function __construct(private SmsProvider $provider) {}

    /**
     * @throws SmsRateLimitedException when the overall hourly cap is reached
     * @throws SmsUnavailableException when the budget is used up or the provider fails
     */
    public function send(string $purpose, string $mobile, string $message): void
    {
        $budget = (float) config('sms.monthly_budget_php', 300);
        $cost = (float) config('sms.cost_per_sms_php', 0.35);
        $spent = $this->spentThisMonth();
        $hash = hash('sha256', $mobile);

        if ($spent + $cost > $budget) {
            SmsMessage::create([
                'purpose' => $purpose,
                'recipient_hash' => $hash,
                'provider' => $this->provider->name(),
                'status' => SmsMessage::STATUS_BLOCKED,
                'cost_php' => 0,
                'error' => 'Monthly SMS budget reached.',
            ]);
            Log::warning('SMS not sent: monthly SMS budget reached.', ['spent_php' => $spent, 'budget_php' => $budget]);

            throw new SmsUnavailableException('The monthly SMS budget has been reached.');
        }

        // Overall hourly cap (S9-1). The counter is incremented first and
        // then compared, which is atomic on the cache stores used here, so
        // parallel requests cannot all slip under the cap. A blocked attempt
        // also counts; the window still ends an hour after it opened.
        $cap = (int) config('sms.hourly_cap', 30);
        if (RateLimiter::hit(self::HOURLY_KEY, 3600) > $cap) {
            SmsMessage::create([
                'purpose' => $purpose,
                'recipient_hash' => $hash,
                'provider' => $this->provider->name(),
                'status' => SmsMessage::STATUS_BLOCKED_HOURLY,
                'cost_php' => 0,
                'error' => 'Hourly SMS cap reached.',
            ]);
            Log::warning('SMS not sent: hourly SMS cap reached.', ['cap' => $cap]);

            throw new SmsRateLimitedException('The hourly SMS cap has been reached.', max(1, RateLimiter::availableIn(self::HOURLY_KEY)));
        }

        $result = $this->provider->send($mobile, $message);

        SmsMessage::create([
            'purpose' => $purpose,
            'recipient_hash' => $hash,
            'provider' => $this->provider->name(),
            'status' => $result->sent ? SmsMessage::STATUS_SENT : SmsMessage::STATUS_FAILED,
            'provider_message_id' => $result->providerMessageId,
            'cost_php' => $result->sent ? $cost : 0,
            'error' => $result->error,
        ]);

        if (! $result->sent) {
            Log::error('SMS not sent.', ['provider' => $this->provider->name(), 'reason' => $result->error]);

            throw new SmsUnavailableException('The SMS could not be sent.');
        }

        foreach ([0.9, 0.7] as $level) {
            $threshold = $budget * $level;
            if ($spent < $threshold && $spent + $cost >= $threshold) {
                Log::warning('SMS spending passed '.(int) ($level * 100).'% of the monthly budget.', [
                    'spent_php' => round($spent + $cost, 2),
                    'budget_php' => $budget,
                ]);
                break;
            }
        }
    }

    public function spentThisMonth(): float
    {
        return (float) SmsMessage::where('status', SmsMessage::STATUS_SENT)
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('cost_php');
    }
}
