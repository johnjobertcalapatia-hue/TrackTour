<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\SmsRateLimitedException;
use App\Exceptions\SmsUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\SmsMessage;
use App\Services\Sms\IProgSmsProvider;
use App\Services\Sms\SmsProvider;
use App\Services\Sms\SmsSender;
use App\Support\PhilippineMobile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * System Settings → SMS (2026-12-05): the Bansud Tourism Office sees the SMS
 * account at a glance (credits left on iProgSMS, whether texts go out, how
 * many were sent and what they cost against the monthly budget, the latest
 * attempts) and can send itself a test text.
 *
 * The API token stays in the server's environment file: it is never shown
 * here and cannot be changed here. Phone numbers are not stored (only a hash),
 * so the list shows when, why and with what result, not to whom.
 */
class AdminSmsController extends Controller
{
    private const CREDITS_CACHE_KEY = 'admin:sms:credits';

    public function __construct(private SmsProvider $provider, private SmsSender $sender) {}

    public function show(Request $request): JsonResponse
    {
        $driver = (string) config('sms.driver');
        $budget = (float) config('sms.monthly_budget_php', 300);
        $cost = (float) config('sms.cost_per_sms_php', 1.00);
        $hourlyCap = (int) config('sms.hourly_cap', 30);
        $spent = $this->sender->spentThisMonth();

        $month = SmsMessage::where('created_at', '>=', now()->startOfMonth());
        $today = SmsMessage::where('created_at', '>=', now()->startOfDay());
        $countBy = fn ($query) => $query->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $monthCounts = $countBy(clone $month);
        $todayCounts = $countBy(clone $today);
        $blocked = fn ($counts) => ($counts[SmsMessage::STATUS_BLOCKED] ?? 0) + ($counts[SmsMessage::STATUS_BLOCKED_HOURLY] ?? 0);

        return $this->successResponse([
            'provider' => $driver,
            'provider_label' => match ($driver) {
                'iprogsms' => 'iProgSMS',
                'philsms' => 'PhilSMS',
                'log' => 'Log file (development)',
                'array' => 'Test driver',
                default => $driver,
            },
            'configured' => $this->configured($driver),
            'sending' => $this->configured($driver) && $hourlyCap > 0 && in_array($driver, ['iprogsms', 'philsms'], true),
            'credits' => $this->credits($request->boolean('refresh')),
            'credits_checked_at' => Cache::get(self::CREDITS_CACHE_KEY.':at'),
            'networks_note' => $driver === 'iprogsms'
                ? 'The shared sender name reaches Globe, TM, DITO and GOMO. Smart, TNT and Sun need a custom sender name from iProgSMS.'
                : null,
            'today' => [
                'sent' => $todayCounts[SmsMessage::STATUS_SENT] ?? 0,
                'failed' => $todayCounts[SmsMessage::STATUS_FAILED] ?? 0,
                'blocked' => $blocked($todayCounts),
            ],
            'month' => [
                'sent' => $monthCounts[SmsMessage::STATUS_SENT] ?? 0,
                'failed' => $monthCounts[SmsMessage::STATUS_FAILED] ?? 0,
                'blocked' => $blocked($monthCounts),
                'spent_php' => round($spent, 2),
            ],
            'limits' => [
                'monthly_budget_php' => $budget,
                'cost_per_sms_php' => $cost,
                'budget_left_php' => round(max(0, $budget - $spent), 2),
                'sms_left_in_budget' => $cost > 0 ? (int) floor(max(0, $budget - $spent) / $cost) : null,
                'hourly_cap' => $hourlyCap,
                'used_this_hour' => min($hourlyCap, (int) RateLimiter::attempts(SmsSender::HOURLY_KEY)),
            ],
            'recent' => SmsMessage::latest('id')->limit(20)->get()->map(fn (SmsMessage $m) => [
                'id' => $m->id,
                'purpose' => $m->purpose,
                'status' => $m->status,
                'provider' => $m->provider,
                'provider_message_id' => $m->provider_message_id,
                'cost_php' => (float) $m->cost_php,
                'error' => $m->error,
                'created_at' => $m->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    /** Sends one test text (it uses a credit and counts toward the budget and the hourly cap). */
    public function test(Request $request): JsonResponse
    {
        $request->merge(['mobile_number' => PhilippineMobile::normalize((string) $request->input('mobile_number'))]);
        $request->validate([
            'mobile_number' => ['required', 'string', 'regex:'.PhilippineMobile::PATTERN],
        ], [
            'mobile_number.regex' => PhilippineMobile::FORMAT_MESSAGE,
        ]);
        $mobile = $request->string('mobile_number')->toString();

        try {
            $this->sender->send('admin_test', $mobile, 'TrackTour test message from the Bansud Tourism Office. SMS is working. No reply needed.');
        } catch (SmsRateLimitedException) {
            return $this->errorResponse('The hourly SMS limit has been reached. Try again later.', 429);
        } catch (SmsUnavailableException $e) {
            $reason = SmsMessage::latest('id')->value('error');

            return $this->errorResponse('The test SMS was not sent'.($reason ? ': '.$reason : '.'), 503);
        }

        Cache::forget(self::CREDITS_CACHE_KEY);
        ActivityLog::record('sms.test_sent', sprintf('Sent a test SMS to %s.', $this->masked($mobile)));

        return $this->successResponse(['mobile_number' => $this->masked($mobile)], 'Test SMS sent to '.$this->masked($mobile).'.');
    }

    private function configured(string $driver): bool
    {
        return match ($driver) {
            'iprogsms' => filled(config('sms.iprogsms.token')),
            'philsms' => filled(config('sms.philsms.token')) && filled(config('sms.philsms.sender_id')),
            default => false,
        };
    }

    /** Credits from the provider, kept for a minute so the page does not call iProgSMS on every visit. */
    private function credits(bool $refresh): ?float
    {
        if (! $this->provider instanceof IProgSmsProvider) {
            return null;
        }
        if ($refresh) {
            Cache::forget(self::CREDITS_CACHE_KEY);
        }

        $credits = Cache::get(self::CREDITS_CACHE_KEY);
        if ($credits === null) {
            $credits = $this->provider->credits();
            if ($credits !== null) {
                Cache::put(self::CREDITS_CACHE_KEY, $credits, 60);
                Cache::put(self::CREDITS_CACHE_KEY.':at', now()->toIso8601String(), 60);
            }
        }

        return $credits === null ? null : (float) $credits;
    }

    private function masked(string $mobile): string
    {
        return substr($mobile, 0, 4).'•••'.substr($mobile, -4);
    }
}
