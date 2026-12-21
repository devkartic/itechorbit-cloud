<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Chatbot extends Model
{
    use HasUlids;

    protected $table = 'pro_ac_chatbots';

    protected $attributes = ['name' => 'AI Assistant'];

    protected $fillable = ['organization_id', 'website_id', 'public_id', 'name', 'welcome_message', 'brand_color', 'status'];

    /** @return BelongsTo<Website,$this> */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function displayName(): string
    {
        return $this->website->name.' AI Assistant';
    }
}
