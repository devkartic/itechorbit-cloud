<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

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
