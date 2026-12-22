<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $revision_id
 * @property string $content_hash
 * @property string $text
 */
class KnowledgeChunk extends Model
{
    use HasUlids;

    protected $table = 'pro_ac_knowledge_chunks';

    public $timestamps = false;

    protected $guarded = [];
}
