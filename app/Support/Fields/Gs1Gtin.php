<?php

namespace App\Support\Fields;

final class Gs1Gtin
{
    /** @var list<int> */
    private const ALLOWED_LENGTHS = [8, 12, 13, 14];

    public static function isValid(?string $value): bool
    {
        if (! self::hasAllowedFormat($value)) {
            return $value === null || $value === '';
        }

        $body = substr($value, 0, -1);
        $check = (int) substr($value, -1);

        return self::checkDigit($body) === $check;
    }

    public static function hasAllowedFormat(?string $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }

        if (! is_string($value) || ! preg_match('/^\d+$/', $value)) {
            return false;
        }

        return in_array(strlen($value), self::ALLOWED_LENGTHS, true);
    }

    public static function checkDigit(string $digitsWithoutCheck): int
    {
        $sum = 0;
        $reversed = str_split($digitsWithoutCheck);

        foreach (array_reverse($reversed) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 3 : 1);
        }

        return (10 - ($sum % 10)) % 10;
    }

    /** Build a valid GTIN of given length (for tests). */
    public static function sample(int $length = 13): string
    {
        if (! in_array($length, self::ALLOWED_LENGTHS, true)) {
            throw new \InvalidArgumentException('Unsupported GTIN length.');
        }

        $bodyLength = $length - 1;
        $body = str_pad('5901234', $bodyLength, '0', STR_PAD_RIGHT);
        $body = substr($body, 0, $bodyLength);

        return $body.self::checkDigit($body);
    }
}
