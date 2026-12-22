<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $expires_at
 * @property array<string, mixed>|null $result
 */
class VisitorChatRequest extends Model
{
    use HasUlids;

    protected $table = 'pro_ac_visitor_chat_requests';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['question' => 'encrypted', 'result' => 'encrypted:array', 'expires_at' => 'datetime'];
    }
}
