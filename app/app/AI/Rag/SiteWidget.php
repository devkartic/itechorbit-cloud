<?php

namespace App\AI\Rag;

use App\Models\Chatbot;
use App\Models\Organization;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class SiteWidget
{
    public function __construct(private WidgetAccess $access, private ChatbotReadiness $readiness) {}

    public function publicId(Request $request): ?string
    {
        $id = config('cloud.site_assistant_public_id');
        if (! config('cloud.site_assistant_enabled') || ! is_string($id) || ! Str::isUlid($id)) {
            return null;
        }
        $bot = Chatbot::where('public_id', $id)->where('status', 'published')->first();
        if (! $bot) {
            return null;
        }
        $tenant = Organization::findOrFail($bot->organization_id);
        try {
            $this->access->assertPublished($tenant, $bot->id, $request->getSchemeAndHttpHost());

            return $this->readiness->inspect($tenant, $bot)['can_publish'] ? $bot->public_id : null;
        } catch (CompletionError|ValidationException|ModelNotFoundException) {
            return null;
        }
    }
}
