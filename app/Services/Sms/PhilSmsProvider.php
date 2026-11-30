<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;

/**
 * PhilSMS (https://app.philsms.com/developers/documentation):
 * POST {base}/sms/send with a Bearer token and
 * {recipient: "639XXXXXXXXX", sender_id, type: "plain", message}.
 * Success is {"status":"success", ...}; errors are {"status":"error","message":...}.
 * HTTP error codes are not documented, so anything else counts as a failure.
 */
class PhilSmsProvider implements SmsProvider
{
    public function name(): string
    {
        return 'philsms';
    }

    public function send(string $mobile, string $message): SmsSendResult
    {
        $token = (string) config('sms.philsms.token');
        $sender = (string) config('sms.philsms.sender_id');

        if ($token === '' || $sender === '') {
            return SmsSendResult::failed('PhilSMS is not configured (token or sender ID missing).');
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->timeout((int) config('sms.philsms.timeout', 10))
                ->post(rtrim((string) config('sms.philsms.base_url'), '/').'/sms/send', [
                    // 09XXXXXXXXX → 639XXXXXXXXX
                    'recipient' => '63'.substr($mobile, 1),
                    'sender_id' => $sender,
                    'type' => 'plain',
                    'message' => $message,
                ]);
        } catch (\Throwable $e) {
            return SmsSendResult::failed('PhilSMS request failed: '.class_basename($e));
        }

        $body = $response->json();

        if ($response->successful() && is_array($body) && ($body['status'] ?? null) === 'success') {
            $data = $body['data'] ?? null;
            $id = is_array($data) ? ($data['uid'] ?? $data['id'] ?? null) : null;

            return SmsSendResult::sent(is_scalar($id) ? (string) $id : null);
        }

        $reason = is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : 'HTTP '.$response->status();

        return SmsSendResult::failed('PhilSMS: '.$reason);
    }
}
