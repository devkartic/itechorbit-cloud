<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class KnowledgeSource extends Model
{
    use HasUlids;

    protected $table = 'pro_ac_knowledge_sources';

    protected $fillable = ['organization_id', 'chatbot_id', 'title', 'kind', 'body', 'content_hash', 'enabled', 'active_revision_id', 'canonical_url', 'url_hash', 'indexed_units'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'indexed_units' => 'integer'];
    }
}
