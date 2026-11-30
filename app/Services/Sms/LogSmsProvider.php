<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/**
 * Local development only: writes the text to storage/logs/sms.log so a
 * developer can read the code without buying credits. It refuses to work in
 * production, so a missing PhilSMS setup there fails closed instead of
 * writing codes to a log.
 */
class LogSmsProvider implements SmsProvider
{
    public function name(): string
    {
        return 'log';
    }

    public function send(string $mobile, string $message): SmsSendResult
    {
        if (app()->environment('production')) {
            return SmsSendResult::failed('The log SMS driver is disabled in production.');
        }

        Log::build(['driver' => 'single', 'path' => storage_path('logs/sms.log')])
            ->info('SMS to '.substr($mobile, 0, 4).'***'.substr($mobile, -4).': '.$message);

        return SmsSendResult::sent();
    }
}
