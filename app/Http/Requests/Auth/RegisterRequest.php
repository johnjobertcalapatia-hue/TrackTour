<?php

namespace App\Http\Requests\Auth;

use App\Models\Barangay;
use App\Models\User;
use App\Models\UserProfile;
use App\Rules\GmailAddress;
use App\Support\PhilippineMobile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;

class RegisterRequest extends FormRequest
{
    /** Tourist and business owner names: letters (with ñ and accents), spaces, hyphens, apostrophes, periods. */
    public const NAME_PATTERN = "/^\p{L}[\p{L}\s.'-]*$/u";

    /** Youngest allowed age per self-registered role. */
    public const MINIMUM_AGE = [
        User::ROLE_TOURIST => 13,
        User::ROLE_BUSINESS_OWNER => 18,
        User::ROLE_RIDER => 18,
    ];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $this->merge([
                'email' => mb_strtolower(trim((string) $this->input('email'))),
            ]);
        }

        // Names start each word with a capital ("juan carlos" → "Juan Carlos"),
        // the same as the sign-up forms do while typing.
        foreach (['first_name', 'middle_name', 'last_name'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => self::capitalizeName($this->input($field))]);
            }
        }

        // One stored form (09XXXXXXXXX) so uniqueness holds however it was typed.
        if ($this->has('mobile_number') && is_string($this->input('mobile_number'))) {
            $this->merge([
                'mobile_number' => PhilippineMobile::normalize($this->input('mobile_number')),
            ]);
        }
    }

    public static function capitalizeName(string $name): string
    {
        return (string) preg_replace_callback(
            '/(^|[\s-])(\p{Ll})/u',
            fn (array $m) => $m[1].mb_strtoupper($m[2]),
            trim($name),
        );
    }

    /**
     * Birthdate rules: a real date, not in the future, and old enough for the
     * role.
     */
    private function dateOfBirthRules(string $role): array
    {
        $cutoff = now()->subYears(self::MINIMUM_AGE[$role])->format('Y-m-d');

        return ['bail', 'required', 'date', 'before:tomorrow', 'before_or_equal:'.$cutoff];
    }

    /**
     * Mobile rules: Philippine format, and not already used. Riders must be
     * unique across all accounts; tourists and business owners only within
     * their own role, so one person may hold both of those accounts.
     */
    private function mobileRules(string $role): array
    {
        $scope = $role === User::ROLE_RIDER ? null : $role;

        return [
            'bail',
            'required',
            'string',
            'regex:'.PhilippineMobile::PATTERN,
            function ($attribute, $value, $fail) use ($scope) {
                if (PhilippineMobile::isTaken((string) $value, $scope)) {
                    $fail(match ($scope) {
                        User::ROLE_TOURIST => 'This mobile number is already registered to a tourist account.',
                        User::ROLE_BUSINESS_OWNER => 'This mobile number is already registered to a business owner account.',
                        default => 'This mobile number is already registered.',
                    });
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'otp_code.required' => 'Enter the 6-digit code we emailed you.',
            'otp_code.regex' => 'Enter the 6-digit code we emailed you.',
            'mobile_otp_code.required' => 'Enter the 6-digit code we sent by SMS.',
            'mobile_otp_code.regex' => 'Enter the 6-digit code we sent by SMS.',
            'house_no_street.required' => 'Street, sitio or purok is required.',
            'zip_code.regex' => 'Enter a 4-digit ZIP code.',
            'date_of_birth.before' => 'Birthdate cannot be in the future.',
            'date_of_birth.before_or_equal' => 'You must be at least '.(self::MINIMUM_AGE[$this->input('role')] ?? 18).' years old to register.',
            'mobile_number.regex' => 'Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX).',
            ...collect(['first_name', 'middle_name', 'last_name'])->mapWithKeys(fn ($f) => [
                "{$f}.regex" => $this->input('role') === User::ROLE_RIDER
                    ? 'The :attribute must contain letters only.'
                    : 'The :attribute may only contain letters, spaces, hyphens, apostrophes and periods.',
            ])->all(),
        ];
    }

    public function rules(): array
    {
        $emailRules = ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class];
        if ($this->input('role') === User::ROLE_TOURIST) {
            $emailRules[] = new GmailAddress;
        }

        $rules = [
            'email' => $emailRules,
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'role' => ['required', 'string', Rule::in(User::REGISTRABLE_ROLES)],
            // The code emailed by /auth/registration-code. No account is
            // created without it, so every new account has a verified email.
            'otp_code' => ['required', 'string', 'regex:/^\d{6}$/'],
            // Stage 9: the code texted by /auth/registration-mobile-code.
            'mobile_otp_code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ];

        if ($this->role === User::ROLE_BUSINESS_OWNER) {
            $rules = array_merge($rules, [
                'first_name' => ['required', 'string', 'max:255', 'regex:'.self::NAME_PATTERN],
                'middle_name' => ['nullable', 'string', 'max:255', 'regex:'.self::NAME_PATTERN],
                'last_name' => ['required', 'string', 'max:255', 'regex:'.self::NAME_PATTERN],
                'suffix' => ['nullable', 'string', 'max:50'],
                'date_of_birth' => $this->dateOfBirthRules(User::ROLE_BUSINESS_OWNER),
                'sex' => ['required', 'string', Rule::in(User::SEX_OPTIONS)],
                'nationality' => ['required', 'string', Rule::in(User::NATIONALITIES)],
                'mobile_number' => $this->mobileRules(User::ROLE_BUSINESS_OWNER),
                'municipality_id' => ['required', 'integer', 'exists:municipalities,id'],
                'barangay' => [
                    'required',
                    'string',
                    'max:255',
                    function ($attribute, $value, $fail) {
                        $exists = Barangay::where('municipality_id', $this->municipality_id)
                            ->where('name', $value)
                            ->exists();
                        if (! $exists) {
                            $fail('The selected barangay is invalid.');
                        }
                    },
                ],
                // "House No., Street/Sitio/Purok" only: barangay, municipality and
                // province are their own fields and are not repeated here.
                'house_no_street' => ['required', 'string', 'max:255'],
                // Typed by the applicant (no verified ZIP list yet): 4 digits.
                'zip_code' => ['nullable', 'string', 'regex:/^\d{4}$/'],
                'government_id_type' => ['required', 'string', Rule::in(User::GOVERNMENT_ID_TYPES)],
                'government_id_number' => ['required', 'string', 'max:255'],
                'valid_id_front' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
                'valid_id_back' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
                'selfie_holding_id' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
                'tin' => ['nullable', 'string', 'max:50'],
            ]);
        } elseif (in_array($this->role, [User::ROLE_RIDER, User::ROLE_TOURIST], true)) {
            if ($this->role === User::ROLE_TOURIST) {
                $rules = array_merge($rules, [
                    'first_name' => ['required', 'string', 'max:255', 'regex:'.self::NAME_PATTERN],
                    'middle_name' => ['nullable', 'string', 'max:255', 'regex:'.self::NAME_PATTERN],
                    'last_name' => ['required', 'string', 'max:255', 'regex:'.self::NAME_PATTERN],
                    'date_of_birth' => $this->dateOfBirthRules(User::ROLE_TOURIST),
                    'mobile_number' => $this->mobileRules(User::ROLE_TOURIST),
                ]);
            } elseif ($this->role === User::ROLE_RIDER) {
                $rules = array_merge($rules, [
                    'first_name' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z\s]+$/'],
                    'middle_name' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z\s]+$/'],
                    'last_name' => [
                        'required',
                        'string',
                        'max:50',
                        'regex:/^[A-Za-z\s]+$/',
                        // Identity dedup: a rider may not register twice under the
                        // same first name + last name + date of birth.
                        function ($attribute, $value, $fail) {
                            $first = trim((string) $this->input('first_name'));
                            $last = trim((string) $value);
                            $dob = $this->input('date_of_birth');

                            if ($first === '' || $last === '' || empty($dob)) {
                                return;
                            }

                            $exists = UserProfile::whereHas(
                                'user',
                                fn ($query) => $query->where('role', User::ROLE_RIDER)
                            )
                                ->whereRaw('LOWER(first_name) = ?', [mb_strtolower($first)])
                                ->whereRaw('LOWER(last_name) = ?', [mb_strtolower($last)])
                                ->whereDate('date_of_birth', $dob)
                                ->exists();

                            if ($exists) {
                                $fail('A rider with the same first name, last name, and date of birth is already registered.');
                            }
                        },
                    ],
                    'suffix' => ['nullable', 'string', 'in:Jr.,Sr.,II,III,IV,V'],
                    'date_of_birth' => $this->dateOfBirthRules(User::ROLE_RIDER),
                    'mobile_number' => $this->mobileRules(User::ROLE_RIDER),
                    // The rider's municipality decides which Tourism Office
                    // trains and interviews them, issues their COD cash
                    // advance and receives remittance. Set once, here: the
                    // rider cannot change it (or the barangay) afterwards.
                    'municipality_id' => ['required', 'integer', 'exists:municipalities,id'],
                    'barangay_id' => [
                        'required',
                        'integer',
                        Rule::exists('barangays', 'id')->where('municipality_id', (int) $this->municipality_id),
                    ],
                    // Shared address form: "House No., Street/Sitio/Purok".
                    'house_no_street' => ['required', 'string', 'max:255'],
                    'zip_code' => ['nullable', 'string', 'regex:/^\d{4}$/'],
                    'referral_code' => ['nullable', 'string', 'max:50'],
                    'confirm_age' => ['required', 'boolean', 'accepted'],
                    'agree_terms' => ['required', 'boolean', 'accepted'],
                    'agree_privacy' => ['required', 'boolean', 'accepted'],
                ]);
            }
        }

        return $rules;
    }
}
