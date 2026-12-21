<?php

namespace App\Domain\Billing\Payments;

final class UnavailableGateway implements PaymentGateway
{
    public function verifiedEvent(string $payload, string $signature): array
    {
        throw new \LogicException('No verified payment gateway is configured.');
    }

    public function collect(string $invoiceId, string $mandate, int $amountMinor, string $currency, string $idempotencyKey): array
    {
        throw new \LogicException('Automatic collection requires a configured provider and customer payment mandate.');
    }
}
