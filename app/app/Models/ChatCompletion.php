<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property array<string, mixed>|null $response
 * @property list<array{chunk_id: string, source_id: string, revision_id: string}>|null $evidence
 */
class ChatCompletion extends Model
{
    use HasUlids;

    protected $table = 'pro_ac_chat_completions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['diagnostics' => 'array', 'question' => 'encrypted', 'response' => 'encrypted:array', 'evidence' => 'array', 'history_enabled' => 'boolean'];
    }
}
