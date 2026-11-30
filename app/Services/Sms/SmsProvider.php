<?php

namespace App\Services\Sms;

/**
 * Delivers one text message. Providers never generate or check codes; they
 * only send what they are given. Swap the driver in config/sms.php.
 */
interface SmsProvider
{
    /** Short name stored with each sent message, e.g. "philsms". */
    public function name(): string;

    /**
     * @param  string  $mobile  Philippine mobile in stored form, 09XXXXXXXXX
     */
    public function send(string $mobile, string $message): SmsSendResult;
}
