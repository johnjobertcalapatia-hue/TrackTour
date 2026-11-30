<?php

namespace App\Services\Sms;

/**
 * Tests: keeps messages in memory. Set $failNext to simulate a provider
 * outage.
 */
class ArraySmsProvider implements SmsProvider
{
    /** @var list<array{mobile: string, message: string}> */
    public array $messages = [];

    public bool $failNext = false;

    public function name(): string
    {
        return 'array';
    }

    public function send(string $mobile, string $message): SmsSendResult
    {
        if ($this->failNext) {
            $this->failNext = false;

            return SmsSendResult::failed('Simulated provider failure.');
        }

        $this->messages[] = ['mobile' => $mobile, 'message' => $message];

        return SmsSendResult::sent('array-'.count($this->messages));
    }

    /** The 6-digit code in the latest message to this number. */
    public function lastCodeFor(string $mobile): ?string
    {
        foreach (array_reverse($this->messages) as $sent) {
            if ($sent['mobile'] === $mobile && preg_match('/\b(\d{6})\b/', $sent['message'], $m)) {
                return $m[1];
            }
        }

        return null;
    }
}
