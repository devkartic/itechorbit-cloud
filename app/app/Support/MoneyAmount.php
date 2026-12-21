<?php

namespace App\Support;

/** Boundary conversion for the application's two-decimal monetary amounts. */
final class MoneyAmount
{
    /** @return list<string> */
    public static function rules(): array
    {
        return ['nullable', 'numeric', 'min:0', 'max:1000000', 'regex:/^[0-9]+(?:\.[0-9]{1,2})?$/D'];
    }

    public static function toMinor(string $amount): int
    {
        if (! preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', $amount)) {
            throw new \InvalidArgumentException('Validate the monetary amount before conversion.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $whole = ltrim($whole, '0') ?: '0';
        if (strlen($whole) > 7 || (int) $whole > 1000000 || ((int) $whole === 1000000 && (int) $fraction > 0)) {
            throw new \InvalidArgumentException('Monetary amount exceeds the supported limit.');
        }

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    public static function decimal(?int $minor): string
    {
        if ($minor === null) {
            return '';
        }
        $absolute = abs($minor);

        return ($minor < 0 ? '-' : '').intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}
