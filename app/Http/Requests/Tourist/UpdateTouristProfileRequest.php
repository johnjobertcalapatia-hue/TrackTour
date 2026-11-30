<?php

namespace App\Http\Requests\Tourist;

use App\Models\User;
use App\Rules\GmailAddress;
use App\Rules\PhilippineMobileNumber;
use App\Support\PhilippineMobile;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTouristProfileRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $this->merge(['email' => mb_strtolower(trim((string) $this->input('email')))]);
        }

        // Stored as 09XXXXXXXXX, like registration (S9-2).
        if (is_string($this->input('mobile_number')) && trim($this->input('mobile_number')) !== '') {
            $this->merge(['mobile_number' => PhilippineMobile::normalize($this->input('mobile_number'))]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $userId = $this->user()?->id;

        $emailRules = ['required', 'email', 'max:255', 'unique:users,email,'.$userId];
        if ($this->user()?->role === User::ROLE_TOURIST) {
            $emailRules[] = new GmailAddress;
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => $emailRules,
            // Format and D3 rule; a change clears mobile_verified_at (UserProfile).
            'mobile_number' => ['nullable', 'string', 'max:20', PhilippineMobileNumber::forUser($this->user())],
            'address' => ['nullable', 'string', 'max:500'],
        ];
    }
}
