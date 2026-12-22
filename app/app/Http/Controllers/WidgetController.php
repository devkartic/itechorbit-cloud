<?php

namespace App\Http\Controllers;

use App\AI\ProviderFailure;
use App\AI\Rag\CompletionError;
use App\AI\Rag\CompletionService;
use App\AI\Rag\KnowledgeRetriever;
use App\AI\Rag\WebsiteKnowledge;
use App\AI\Rag\WidgetAccess;
use App\Jobs\AnswerVisitor;
use App\Models\Chatbot;
use App\Models\ChatCompletion;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\VisitorChatRequest;
use App\Models\WidgetSession;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
        } catch (ProviderFailure) {
            return response()->json(['error' => ['code' => 'knowledge_changed', 'message' => 'Website information changed. Please ask again.']], 409);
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
            if (config('ai.visitor_queue_enabled')) {
                $key = (string) $request->header('Idempotency-Key');
                if (! preg_match('/^[a-zA-Z0-9_.:-]{8,128}$/D', $key)) {
                    throw new CompletionError('invalid_request', 'A valid request key is required.', 422);
                }
                $lock = Cache::lock('visitor-chat-admission', 5);
                try {
                    $lock->block(3);
                } catch (LockTimeoutException) {
                    throw new CompletionError('queue_busy', 'Please try again in a moment.', 429);
                }
                try {
                    $entry = VisitorChatRequest::where('widget_session_id', $session->id)->where('request_key', $key)->first();
                    if ($entry && $entry->question !== $data['message']) {
                        throw new CompletionError('idempotency_conflict', 'Request key already used.', 409);
                    }
                    if (! $entry) {
                        $pending = VisitorChatRequest::whereIn('status', ['queued', 'processing'])->where('expires_at', '>', now());
                        if ((clone $pending)->where('widget_session_id', $session->id)->exists()
                            || (clone $pending)->count() >= (int) config('ai.visitor_queue_limit', 10)
                            || (clone $pending)->where('organization_id', $tenant->id)->count() >= 5) {
                            throw new CompletionError('queue_full', 'The assistant is busy. Please try again shortly.', 429);
                        }
                        $entry = VisitorChatRequest::create(['organization_id' => $tenant->id, 'chatbot_id' => $session->chatbot_id,
                            'widget_session_id' => $session->id, 'request_key' => $key, 'question' => $data['message'],
                            'expires_at' => now()->addSeconds(240)]);
                        try {
                            AnswerVisitor::dispatch($entry->id)->onConnection('redis');
                        } catch (\Throwable) {
                            $entry->update(['status' => 'failed']);
                            throw new CompletionError('queue_unavailable', 'Please retry later.', 503);
                        }
                    }
                } finally {
                    $lock->release();
                }

                return response()->json(['request_id' => $entry->id, 'status' => $entry->status], 202);
            }
            $result = $service->complete($tenant, $session->chatbot_id, '', (string) $request->header('Idempotency-Key'), $data['message'], $session->id);

            return $this->answerResponse($tenant, $session, $result);
        } catch (ProviderFailure) {
            return response()->json(['error' => ['code' => 'knowledge_changed', 'message' => 'Website information changed. Please ask again.']], 409);
        } catch (CompletionError $error) {
            return response()->json(['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $error->httpStatus);
        }
    }

    public function status(Request $request, WidgetAccess $access): JsonResponse
    {
        $token = $request->bearerToken();
        $session = is_string($token) ? WidgetSession::where('token_hash', hash('sha256', $token))->where('expires_at', '>', now())->first() : null;
        if (! $session || ! hash_equals($session->origin, (string) $request->header('Origin'))) {
            return response()->json(['error' => ['code' => 'invalid_widget_session']], 401);
        }
        $tenant = Organization::findOrFail($session->organization_id);
        try {
            $access->authorize($tenant, $session->chatbot_id, $session->id);
            $entry = VisitorChatRequest::where('organization_id', $tenant->id)->where('chatbot_id', $session->chatbot_id)
                ->where('widget_session_id', $session->id)->findOrFail($request->validate(['request_id' => ['required', 'ulid']])['request_id']);
            if (($entry->status !== 'completed' && $entry->expires_at->isPast()) || $entry->status === 'failed') {
                throw new CompletionError('request_failed', 'Your answer could not be completed. Please send your question again.', 409);
            }
            if ($entry->status === 'completed') {
                $completion = ChatCompletion::where('organization_id', $tenant->id)->where('chatbot_id', $session->chatbot_id)
                    ->where('widget_session_id', $session->id)->findOrFail(str_replace('chatcmpl-', '', $entry->result['id']));
                app(KnowledgeRetriever::class)->revalidate($tenant, $session->chatbot_id, $completion->evidence ?? []);

                return $this->answerResponse($tenant, $session, $entry->result);
            }

            return response()->json(['request_id' => $entry->id, 'status' => $entry->status], 202);
        } catch (ProviderFailure) {
            return response()->json(['error' => ['code' => 'knowledge_changed', 'message' => 'Website information changed. Please ask again.']], 409);
        } catch (CompletionError $error) {
            return response()->json(['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $error->httpStatus);
        }
    }

    /** @param array<string, mixed> $result */
    private function answerResponse(Organization $tenant, WidgetSession $session, array $result): JsonResponse
    {
        // Never return private dashboard URLs or organization identifiers to embeds.
        $sources = [];
        $records = KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $session->chatbot_id)
            ->whereIn('id', array_column($result['itechorbit']['sources'], 'source_id'))
            ->where('kind', 'website')->where('enabled', true)->get()->keyBy('id');
        $site = null;
        if ($records->isNotEmpty()) {
            $bot = $tenant->chatbots()->whereKey($session->chatbot_id)->firstOrFail();
            $site = $tenant->websites()->whereKey($bot->website_id)->firstOrFail();
        }
        foreach ($result['itechorbit']['sources'] as $source) {
            $entry = ['title' => $source['title']];
            $record = $records->get($source['source_id']);
            if ($record && $site && is_string($record->canonical_url)) {
                $url = app(WebsiteKnowledge::class)->reference($site, $record);
                if ($url !== null) {
                    $entry['url'] = $url;
                }
            }
            $sources[] = $entry;
        }

        return response()->json(['id' => $result['id'], 'message' => $result['choices'][0]['message']['content'], 'evidence' => $result['itechorbit']['evidence'], 'sources' => $sources]);
    }
}
