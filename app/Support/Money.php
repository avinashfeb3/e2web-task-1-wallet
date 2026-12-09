<?php

namespace App\Support;

use InvalidArgumentException;

final class Money
{
    /**
     * Convert a major-unit amount (e.g. "100.50" or 100) into integer minor units (e.g. 10050).
     * Avoids floating-point rounding drift by parsing the decimal string directly.
     */
    public static function toMinor(string|int|float $amount): int
    {
        $normalized = is_float($amount)
            ? number_format($amount, 2, '.', '')
            : trim((string) $amount);

        if (! preg_match('/^\d+(\.\d{1,2})?$/', $normalized)) {
            throw new InvalidArgumentException('Amount must be a positive number with at most 2 decimal places.');
        }

        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '0');
        $fraction = str_pad($fraction, 2, '0');

        return ((int) $whole * 100) + (int) $fraction;
    }

    /**
     * Convert integer minor units (e.g. 10050) into a formatted major-unit string ("100.50").
     */
    public static function toMajor(int $minor): string
    {
        $negative = $minor < 0;
        $abs = abs($minor);
        $whole = intdiv($abs, 100);
        $fraction = str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);

        return ($negative ? '-' : '').$whole.'.'.$fraction;
    }
}
