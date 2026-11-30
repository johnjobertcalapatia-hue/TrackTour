<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class GmailAddress implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && str_ends_with(mb_strtolower(trim($value)), '@gmail.com')) {
            return;
        }

        $fail('Tourist accounts must use a Gmail address ending in @gmail.com.');
    }
}
