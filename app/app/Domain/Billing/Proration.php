<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Money is integer minor units. Round each line half-up, including credits. */
final class Proration
{
    public function portion(int $price, int $remaining, int $duration): int
    {
        if ($price < 0 || $price > 100000000 || $duration < 1 || $remaining < 0 || $remaining > $duration || $duration > 366 * 86400) {
            throw ValidationException::withMessages(['billing' => 'Invalid price or billing timestamps.']);
        }

        return intdiv($price * $remaining + intdiv($duration, 2), $duration);
    }

    public function end(CarbonImmutable $start, string $interval): CarbonImmutable
    {
        return match ($interval) {
            'monthly' => $start->addMonthNoOverflow(),
            'yearly' => $start->addYearNoOverflow(),
            default => throw ValidationException::withMessages(['billing_interval' => 'Choose monthly or yearly billing.']),
        };
    }
}
