<?php

namespace App\Rules;

use App\Support\NameSuffix;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A name suffix must be generational (Jr., Sr., II ... up to C) or blank.
 */
class GenerationalSuffix implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! NameSuffix::isValid(is_string($value) ? $value : null)) {
            $fail(NameSuffix::message());
        }
    }
}
