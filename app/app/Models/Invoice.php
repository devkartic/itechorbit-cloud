<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(function (self $invoice): void {
            if ($invoice->isDirty(['organization_id', 'purchase_request_id', 'currency', 'subtotal_minor', 'credit_minor', 'discount_minor', 'tax_minor', 'total_minor', 'snapshot'])
                || ($invoice->getOriginal('status') !== 'open' && $invoice->isDirty())) {
                throw new \LogicException('Issued financial records are immutable. Use audited adjustment records.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Invoice history must be retained.'));
    }

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'paid_at' => 'immutable_datetime', 'subtotal_minor' => 'integer', 'credit_minor' => 'integer', 'discount_minor' => 'integer', 'tax_minor' => 'integer', 'total_minor' => 'integer'];
    }
}
