<?php

namespace App\Http\Controllers\Tourist;

use App\Http\Controllers\Controller;
use App\Exceptions\TouristEmailVerificationDeliveryException;
use App\Http\Requests\Tourist\UpdateTouristProfileRequest;
use App\Http\Resources\UserResource;
use App\Services\TouristEmailVerificationLinkService;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class TouristProfileController extends Controller
{
    public function __construct(
        private UserService $userService,
        private TouristEmailVerificationLinkService $verificationLinkService,
    ) {}

    public function show(Request $request)
    {
        $user = Auth::user()->load('profile');

        if ($request->expectsJson()) {
            return $this->successResponse(UserResource::make($user));
        }

        return response()->json($user);
    }

    public function edit()
    {
        $user = Auth::user()->load('profile');

        return response()->json($user);
    }

    public function update(UpdateTouristProfileRequest $request): JsonResponse
    {
        $user = Auth::user();
        $emailChanged = $user->email !== $request->email;
        $updates = ['email' => $request->email];

        if ($emailChanged) {
            $updates['email_verified_at'] = null;
        }

        $this->userService->updateUser($user, $updates);

        if ($user->profile) {
            $user->profile->update([
                'first_name' => $request->name,
                'mobile_number' => $request->mobile_number,
            ]);
        }

        $verificationLinkSent = false;
        if ($emailChanged) {
            try {
                $verificationLinkSent = $this->verificationLinkService->send($user->fresh());
            } catch (TouristEmailVerificationDeliveryException) {
                return $this->errorResponse(
                    'Your email was updated, but the verification link could not be sent. Please request a new link.',
                    503,
                );
            }
        }

        return $this->successResponse(
            UserResource::make($user->fresh()->load('profile')),
            $emailChanged
                ? ($verificationLinkSent
                    ? 'Profile updated. Check your Gmail for the verification link.'
                    : 'Profile updated. Request a new verification link after the resend cooldown.')
                : 'Profile updated successfully.',
        );
    }

    /**
     * POST /api/tourist/profile/photo — the tourist's profile picture
     * (sidebar avatar, profile page, map "you are here" pin). Stored on
     * user_profiles.avatar, the column UserResource exposes as profile_photo;
     * the previous file is deleted so replacements don't pile up.
     */
    public function uploadPhoto(Request $request): JsonResponse
    {
        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $user = $request->user();
        $old = $user->profile?->avatar;

        $path = $request->file('photo')->store('profiles', 'public');
        $user->profile()->updateOrCreate([], ['avatar' => $path]);

        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return $this->successResponse(
            UserResource::make($user->fresh()->load('profile')),
            'Profile photo updated.'
        );
    }

    /** DELETE /api/tourist/profile/photo — back to the initials avatar. */
    public function deletePhoto(Request $request): JsonResponse
    {
        $user = $request->user();
        $old = $user->profile?->avatar;

        if ($old) {
            $user->profile->update(['avatar' => null]);
            Storage::disk('public')->delete($old);
        }

        return $this->successResponse(
            UserResource::make($user->fresh()->load('profile')),
            'Profile photo removed.'
        );
    }
}
