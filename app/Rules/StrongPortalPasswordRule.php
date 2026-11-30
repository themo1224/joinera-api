<?php

namespace App\Rules;

use App\Support\StrongPortalPassword;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class StrongPortalPasswordRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! StrongPortalPassword::isValid($value)) {
            $fail(StrongPortalPassword::message());
        }
    }
}
