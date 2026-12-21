<?php

namespace App\Domain\Billing\Payments;

/** Adapters must verify signatures and amount/currency server-side; never trust redirects. */
interface PaymentGateway
{
    /** @return array{event_id:string,invoice_id:string,transaction_id:string,amount_minor:int,currency:string,status:string} */
    public function verifiedEvent(string $payload, string $signature): array;

    /** Explicit mandate and stable per-invoice idempotency are mandatory. No DB locks across this call.
     * @return array{transaction_id:string,status:string}
     */
    public function collect(string $invoiceId, string $mandate, int $amountMinor, string $currency, string $idempotencyKey): array;
}
