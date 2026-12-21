<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationDelivery extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    /** @return BelongsTo<OutboxEvent,$this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(OutboxEvent::class, 'outbox_event_id');
    }

    /** @return BelongsTo<User,$this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return ['read_at' => 'immutable_datetime', 'failed_at' => 'immutable_datetime', 'sent_at' => 'immutable_datetime', 'attempts' => 'integer'];
    }
}
