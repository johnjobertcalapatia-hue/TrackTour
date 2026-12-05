<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;

/**
 * iProgSMS (https://www.iprogsms.com/api/v1/documentation), chosen by the
 * user on 2026-12-02 for mobile verification codes.
 *
 * POST {base}/sms_messages with api_token, phone_number ("639XXXXXXXXX") and
 * message; optional sms_provider (0, 1 or 2). Sent as a form body so the token
 * never appears in a URL or an access log.
 * Success is {"status": 200, "message": "...", "message_id": "iSms-..."}.
 * Error shapes are not documented for this endpoint ({"status": 500,
 * "message": "Invalid Token"} and {"status": "error", "message": ...} appear
 * elsewhere), so anything that is not a clear success counts as a failure.
 *
 * Only the text is delivered: the code is generated, hashed, limited and
 * checked by MobileVerificationCodeService. iProgSMS's own OTP endpoint is
 * not used because it returns and keeps the code on their side.
 *
 * Note from their documentation: the shared sender "iprogSMS" reaches Globe,
 * TM, DITO and GOMO; Smart and TNT need an approved custom sender name.
 */
class IProgSmsProvider implements SmsProvider
{
    public function name(): string
    {
        return 'iprogsms';
    }

    /**
     * Credits left on the iProgSMS account (GET {base}/account/sms_credits,
     * answer {"status":"success","data":{"load_balance":"204.0"}}), or null
     * when there is no token or the account cannot be read. For the admin's
     * SMS page (2026-12-05).
     */
    public function credits(): ?float
    {
        $token = (string) config('sms.iprogsms.token');
        if ($token === '') {
            return null;
        }

        try {
            $response = Http::acceptJson()
                ->timeout((int) config('sms.iprogsms.timeout', 10))
                ->get(rtrim((string) config('sms.iprogsms.base_url'), '/').'/account/sms_credits', ['api_token' => $token]);
        } catch (\Throwable) {
            return null;
        }

        $balance = $response->json('data.load_balance');

        return $response->successful() && $response->json('status') === 'success' && is_numeric($balance)
            ? (float) $balance
            : null;
    }

    public function send(string $mobile, string $message): SmsSendResult
    {
        $token = (string) config('sms.iprogsms.token');

        if ($token === '') {
            return SmsSendResult::failed('iProgSMS is not configured (API token missing).');
        }

        $body = [
            'api_token' => $token,
            // 09XXXXXXXXX → 639XXXXXXXXX
            'phone_number' => '63'.substr($mobile, 1),
            'message' => $message,
        ];
        $provider = config('sms.iprogsms.sms_provider');
        if ($provider !== null && $provider !== '' && in_array((int) $provider, [0, 1, 2], true)) {
            $body['sms_provider'] = (int) $provider;
        }

        try {
            $response = Http::acceptJson()
                ->asForm()
                ->timeout((int) config('sms.iprogsms.timeout', 10))
                ->post(rtrim((string) config('sms.iprogsms.base_url'), '/').'/sms_messages', $body);
        } catch (\Throwable $e) {
            return SmsSendResult::failed('iProgSMS request failed: '.class_basename($e));
        }

        $json = $response->json();
        $status = is_array($json) ? ($json['status'] ?? null) : null;
        $accepted = (is_int($status) && $status === 200) || $status === '200' || $status === 'success';

        if ($response->successful() && $accepted) {
            $id = $json['message_id'] ?? null;

            return SmsSendResult::sent(is_scalar($id) ? (string) $id : null);
        }

        $reason = is_array($json) && is_string($json['message'] ?? null) ? $json['message'] : 'HTTP '.$response->status();

        return SmsSendResult::failed('iProgSMS: '.$reason);
    }
}
