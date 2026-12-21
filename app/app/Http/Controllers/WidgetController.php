<?php

namespace App\Http\Controllers;

use App\AI\Rag\CompletionError;
use App\AI\Rag\CompletionService;
use App\AI\Rag\WebsiteKnowledge;
use App\AI\Rag\WidgetAccess;
use App\Models\Chatbot;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\WidgetSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class WidgetController extends Controller
{
    public function session(Request $request, WidgetAccess $access): JsonResponse
    {
        $data = $request->validate(['assistant_id' => ['required_without:chatbot_id', 'ulid'], 'chatbot_id' => ['required_without:assistant_id', 'prohibits:assistant_id', 'ulid']]);
        $bot = Chatbot::where('public_id', $data['assistant_id'] ?? $data['chatbot_id'])->where('status', 'published')->firstOrFail();
        $tenant = Organization::findOrFail($bot->organization_id);
        try {
            $access->assertPublished($tenant, $bot->id, (string) $request->header('Origin'));
            $bucket = 'widget-mint:'.$tenant->id;
            if (RateLimiter::tooManyAttempts($bucket, 30)) {
                return response()->json(['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Please try again later.']], 429)->header('Retry-After', '60');
            }
            RateLimiter::hit($bucket, 60);
            $token = 'itocw_'.bin2hex(random_bytes(32));
            WidgetSession::create(['organization_id' => $tenant->id, 'chatbot_id' => $bot->id,
                'token_hash' => hash('sha256', $token), 'origin' => $request->header('Origin'), 'expires_at' => now()->addMinutes(30)]);

            $assistant = [...$bot->only('welcome_message', 'brand_color', 'support_url'), 'name' => $bot->displayName(), 'website_name' => $bot->website->name];

            return response()->json(['token' => $token, 'expires_in' => 1800, 'assistant' => $assistant, 'chatbot' => $assistant], 201);
        } catch (CompletionError $error) {
            return response()->json(['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $error->httpStatus);
        }
    }

    public function chat(Request $request, CompletionService $service, WidgetAccess $access): JsonResponse
    {
        $data = $request->validate(['message' => ['required', 'string', 'max:2000']]);
        $token = $request->bearerToken();
        if (! is_string($token) || ! preg_match('/^itocw_[a-f0-9]{64}$/D', $token)) {
            return response()->json(['error' => ['code' => 'invalid_widget_session']], 401);
        }
        $session = WidgetSession::where('token_hash', hash('sha256', $token))->where('expires_at', '>', now())->first();
        if (! $session || ! hash_equals($session->origin, (string) $request->header('Origin'))) {
            return response()->json(['error' => ['code' => 'invalid_widget_session']], 401);
        }
        $tenant = Organization::findOrFail($session->organization_id);
        foreach (['widget-session:'.$session->id => 20, 'widget-tenant:'.$tenant->id => 60] as $bucket => $limit) {
            if (RateLimiter::tooManyAttempts($bucket, $limit)) {
                return response()->json(['error' => ['code' => 'rate_limit_exceeded']], 429)->header('Retry-After', '60');
            }
            RateLimiter::hit($bucket, 60);
        }
        try {
            $access->authorize($tenant, $session->chatbot_id, $session->id);
            $result = $service->complete($tenant, $session->chatbot_id, '', (string) $request->header('Idempotency-Key'), $data['message'], $session->id);
            // Never return private dashboard URLs or organization identifiers to embeds.
            $sources = [];
            foreach ($result['itechorbit']['sources'] as $source) {
                $entry = ['title' => $source['title']];
                $record = KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $session->chatbot_id)
                    ->whereKey($source['source_id'])->where('kind', 'website')->where('enabled', true)->first();
                if ($record && is_string($record->canonical_url)) {
                    $bot = $tenant->chatbots()->whereKey($session->chatbot_id)->firstOrFail();
                    $site = $tenant->websites()->whereKey($bot->website_id)->firstOrFail();
                    $url = app(WebsiteKnowledge::class)->reference($site, $record);
                    if ($url !== null) {
                        $entry['url'] = $url;
                    }
                }
                $sources[] = $entry;
            }

            return response()->json(['id' => $result['id'], 'message' => $result['choices'][0]['message']['content'], 'evidence' => $result['itechorbit']['evidence'], 'sources' => $sources]);
        } catch (CompletionError $error) {
            return response()->json(['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $error->httpStatus);
        }
    }
}
