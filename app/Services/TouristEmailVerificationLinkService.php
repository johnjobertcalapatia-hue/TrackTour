<?php

namespace App\Services;

use App\Exceptions\TouristEmailVerificationDeliveryException;
use App\Mail\TouristEmailVerificationLinkMail;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Throwable;

class TouristEmailVerificationLinkService
{
    public const LINK_TTL_MINUTES = 60;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public function send(User $user): bool
    {
        if ($user->role !== User::ROLE_TOURIST || $user->hasVerifiedEmail()) {
            return false;
        }

        if (! str_ends_with(mb_strtolower($user->email), '@gmail.com')) {
            return false;
        }

        $cooldownKey = "tourist-email-verification-link:{$user->id}:resend";
        if (! Cache::add($cooldownKey, true, now()->addSeconds(self::RESEND_COOLDOWN_SECONDS))) {
            return false;
        }

        try {
            $verificationUrl = URL::temporarySignedRoute(
                'api.tourist-email-verification.verify',
                now()->addMinutes(self::LINK_TTL_MINUTES),
                [
                    'id' => $user->id,
                    'hash' => sha1($user->email),
                ],
            );

            Mail::to($user->email)->send(new TouristEmailVerificationLinkMail(
                $user->name ?? 'Tourist',
                $verificationUrl,
                self::LINK_TTL_MINUTES,
            ));
        } catch (Throwable $exception) {
            Cache::forget($cooldownKey);
            Log::error('Tourist verification link could not be sent', [
                'user_id' => $user->id,
                'exception' => $exception->getMessage(),
            ]);

            throw new TouristEmailVerificationDeliveryException(
                'The verification link could not be emailed.',
                previous: $exception,
            );
        }

        return true;
    }
}
