<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string $id
 * @property string $organization_id
 * @property string $chatbot_id
 * @property string $status
 * @property int $pages
 */
class WebsiteSync extends Model
{
    use HasUlids;

    protected $table = 'pro_ac_website_syncs';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['frontier' => 'array', 'visited' => 'array', 'pages' => 'integer'];
    }
}
