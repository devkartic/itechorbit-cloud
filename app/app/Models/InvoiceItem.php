<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class InvoiceItem extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Invoice line items are immutable.'));
        static::deleting(fn () => throw new \LogicException('Invoice history must be retained.'));
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }
}
