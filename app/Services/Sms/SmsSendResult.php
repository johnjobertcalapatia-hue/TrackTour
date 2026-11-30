<?php

namespace App\Services\Sms;

final class SmsSendResult
{
    public function __construct(
        public readonly bool $sent,
        public readonly ?string $providerMessageId = null,
        /** Short reason when not sent; never contains the message text. */
        public readonly ?string $error = null,
    ) {}

    public static function sent(?string $providerMessageId = null): self
    {
        return new self(true, $providerMessageId);
    }

    public static function failed(string $error): self
    {
        return new self(false, null, mb_substr($error, 0, 190));
    }
}
