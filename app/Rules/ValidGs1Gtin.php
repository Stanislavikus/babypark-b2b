<?php

namespace App\Rules;

use App\Support\Fields\Gs1Gtin;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class ValidGs1Gtin implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail('EAN має містити лише цифри (8, 12, 13 або 14).');

            return;
        }

        if (! preg_match('/^\d+$/', $value)) {
            $fail('EAN має містити лише цифри.');

            return;
        }

        $length = strlen($value);

        if (! in_array($length, [8, 12, 13, 14], true)) {
            $fail('Довжина EAN має бути 8, 12, 13 або 14 цифр.');

            return;
        }

        if (! Gs1Gtin::isValid($value)) {
            $fail('Невірна контрольна цифра EAN. Перевірте код і спробуйте ще раз.');
        }
    }
}
