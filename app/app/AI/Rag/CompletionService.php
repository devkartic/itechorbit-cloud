<?php

namespace App\AI\Rag;

use App\AI\Ingestion\IndexIdentity;
use App\Models\ApiKey;
use App\Models\ChatCompletion;
use App\Models\Organization;
use App\Services\Access;
use App\Services\ProductWebsite;
use App\Services\Subscriptions;
use App\Services\UsageLedger;
use App\Support\InferenceContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class CompletionService
{
    public function __construct(private KnowledgeRetriever $retriever, private GroundedAnswer $answers,
        private UsageLedger $ledger, private Subscriptions $subscriptions, private WebsiteReferences $references) {}

    /** @return array<string, mixed> */
    public function complete(Organization $tenant, string $chatbotId, string $keyId, string $idempotencyKey, string $question, ?string $widgetSessionId = null, ?string $previewUserId = null): array
    {
        if (trim($question) === '' || ! mb_check_encoding($question, 'UTF-8') || mb_strlen($question) > 2000
            || ! preg_match('/^[a-zA-Z0-9_.:-]{8,128}$/D', $idempotencyKey)) {
            throw new CompletionError('invalid_request', 'A bounded question and 8–128 character idempotency key are required.', 422);
        }
        if (! config('ai.enabled') || trim((string) config('ai.chat_model')) === '') {
            throw new CompletionError('ai_unavailable', 'AI chat is not configured.');
        }
        try {
            IndexIdentity::configured();
        } catch (ValidationException) {
            throw new CompletionError('ai_unavailable', 'The knowledge index is not configured.');
        }
        $identity = $previewUserId === null ? [] : ['preview_user' => $previewUserId];
        $fingerprint = json_encode([...$identity, 'version' => 'company-voice-v1', 'bot' => $chatbotId, 'model' => config('ai.public_model'), 'question' => $question, 'widget_session' => $widgetSessionId], JSON_THROW_ON_ERROR);
        [$completion, $created] = DB::transaction(function () use ($tenant, $chatbotId, $keyId, $idempotencyKey, $question, $fingerprint, $widgetSessionId, $previewUserId): array {
            Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $this->authorizeCaller($tenant, $chatbotId, $keyId, $widgetSessionId, $previewUserId);
            $tenant->chatbots()->whereKey($chatbotId)->firstOrFail();
            $subscription = $this->subscriptions->forBot($tenant, $chatbotId);
            try {
                $reservation = $this->ledger->reserve($tenant, $idempotencyKey, $fingerprint, app(ProductWebsite::class)->botWebsite($tenant, $chatbotId));
            } catch (ValidationException $error) {
                if (array_key_exists('quota', $error->errors())) {
                    throw new CompletionError('quota_exceeded', 'Monthly AI response allowance is exhausted.', 429);
                }
                throw new CompletionError('idempotency_conflict', 'This idempotency key was used for a different request.', 409);
            }
            $existing = ChatCompletion::where('organization_id', $tenant->id)->where('chatbot_id', $chatbotId)->where('reservation_id', $reservation->id)->first();
            if ($existing) {
                if ($existing->status === 'failed') {
                    throw new CompletionError('request_failed', 'The previous request failed. Send again to start a new attempt.', 409);
                }
                if ($existing->status !== 'completed' || $reservation->status !== (($existing->response['itechorbit']['evidence'] ?? false) ? 'used' : 'released')) {
                    throw new CompletionError('request_in_progress_or_failed', 'This request is pending or failed. Retry later, or use a new key after failure.', 409);
                }

                return [$existing, false];
            }
            if ($reservation->status !== 'reserved') {
                throw new CompletionError('reservation_expired', 'Use a new idempotency key for this request.', 409);
            }
            if (ChatCompletion::where('organization_id', $tenant->id)->where('status', 'pending')->where('created_at', '>', now()->subMinutes(5))->exists()) {
                throw new CompletionError('generation_busy', 'Another answer is being generated for this organization.', 429);
            }
            $completion = ChatCompletion::create(['organization_id' => $tenant->id, 'chatbot_id' => $chatbotId,
                'reservation_id' => $reservation->id, 'widget_session_id' => $widgetSessionId, 'question' => $question, 'history_enabled' => (bool) $subscription->limits['conversation_history']]);

            return [$completion, true];
        }, 3);
        if (! $created) {
            return $this->replay($tenant, $completion);
        }
        $started = microtime(true);
        $capacity = Cache::lock('itoc-ai-cpu-generation', 180);
        app(InferenceContext::class)->set($completion);
        try {
            if (! $capacity->get()) {
                throw new CompletionError('generation_busy', 'AI capacity is busy. Please retry shortly.', 429);
            }
            $deadline = microtime(true) + 140;
            $retrievalStarted = microtime(true);
            $history = [];
            if ($widgetSessionId !== null && $completion->history_enabled) {
                $previous = ChatCompletion::where('organization_id', $tenant->id)->where('chatbot_id', $chatbotId)
                    ->where('widget_session_id', $widgetSessionId)->where('status', 'completed')->where('history_enabled', true)
                    ->where('created_at', '>=', now()->subMinutes(30))->orderByDesc('id')->limit(3)->get()->reverse();
                foreach ($previous as $turn) {
                    // Old assistant text is conversation context, never factual evidence.
                    $history[] = ['question' => mb_substr($turn->question, 0, 350),
                        'answer' => mb_substr($turn->response['choices'][0]['message']['content'] ?? '', 0, 450)];
                }
            }
            $retrievalQuestion = $history === [] ? $question : implode("\n", array_column($history, 'question'))."\n".$question;
            $knowledge = $this->retriever->retrieve($tenant, $chatbotId, $retrievalQuestion);
            app(InferenceContext::class)->timing('retrieval_ms', $retrievalStarted);
            $answer = $this->answers->answer($question, $knowledge, $deadline, $history);
            if (microtime(true) > $deadline) {
                throw new CompletionError('generation_timeout', 'The answer did not complete in time.');
            }
            $response = ['id' => 'chatcmpl-'.$completion->id, 'object' => 'chat.completion', 'created' => $completion->created_at->timestamp,
                'model' => config('ai.public_model'), 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $answer['content']], 'finish_reason' => 'stop']],
                'itechorbit' => ['evidence' => $answer['evidence'], 'sources' => $answer['sources'], 'response_units' => $answer['evidence'] ? 1 : 0, 'answer_mode' => 'grounded-conversational']];

            return DB::transaction(function () use ($tenant, $chatbotId, $keyId, $completion, $response, $answer, $widgetSessionId, $previewUserId, $started): array {
                Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
                $this->authorizeCaller($tenant, $completion->chatbot_id, $keyId, $widgetSessionId, $previewUserId);
                $this->subscriptions->forBot($tenant, $completion->chatbot_id);
                $this->retriever->revalidate($tenant, $completion->chatbot_id, $answer['identities']);
                $settled = $this->ledger->settle($tenant, $completion->reservation_id, $answer['evidence']);
                if ($settled->status !== ($answer['evidence'] ? 'used' : 'released')) {
                    throw new CompletionError('reservation_expired', 'The response reservation expired.');
                }
                $response['itechorbit']['sources'] = $this->references->resolve($tenant, $chatbotId, $answer['sources'], $answer['identities']);
                app(InferenceContext::class)->timing('total_ms', $started);
                $completion->update(['diagnostics' => app(InferenceContext::class)->diagnostics(), 'status' => 'completed', 'response' => $response, 'evidence' => $answer['identities']]);

                return $response;
            }, 3);
        } catch (Throwable $error) {
            // Safe terminal failure, never a provider error/prompt in failed-job logs.
            app(InferenceContext::class)->outcome($error instanceof CompletionError ? $error->errorCode : 'provider_failure');
            app(InferenceContext::class)->timing('total_ms', $started);
            DB::transaction(function () use ($tenant, $completion): void {
                Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
                $this->ledger->settle($tenant, $completion->reservation_id, false);
                $completion->update(['status' => 'failed', 'diagnostics' => app(InferenceContext::class)->diagnostics()]);
            }, 3);
            if ($error instanceof CompletionError) {
                throw $error;
            }
            throw new CompletionError('ai_unavailable', 'The answer could not be generated safely. Please retry later.');
        } finally {
            app(InferenceContext::class)->clear();
            $capacity->release();
        }
    }

    private function authorizeCaller(Organization $tenant, string $chatbotId, string $keyId, ?string $widgetSessionId, ?string $previewUserId): void
    {
        app(Access::class)->requireRuntime($tenant, 'chatbots.use', app(ProductWebsite::class)->botWebsite($tenant, $chatbotId));
        if ($previewUserId !== null && $keyId === '' && $widgetSessionId === null) {
            app(PreviewAccess::class)->authorize($tenant, $previewUserId, app(ProductWebsite::class)->botWebsite($tenant, $chatbotId));

            return;
        }
        if ($widgetSessionId !== null && $keyId === '') {
            app(WidgetAccess::class)->authorize($tenant, $chatbotId, $widgetSessionId);

            return;
        }
        $key = ApiKey::where('organization_id', $tenant->id)->whereKey($keyId)->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        if (! $key || ! in_array('chat:write', $key->scopes, true) || ($key->website_id && $key->website_id !== app(ProductWebsite::class)->botWebsite($tenant, $chatbotId)) || (! $key->website_id && $tenant->websites()->count() > 1)) {
            throw new CompletionError('invalid_api_key', 'A current chat-enabled API key is required.', 401);
        }
        if (! $this->subscriptions->forBot($tenant, $chatbotId)->limits['api_access']) {
            throw new CompletionError('api_access_disabled', 'API access is disabled.', 403);
        }
    }

    /** @return array<string, mixed> */
    private function replay(Organization $tenant, ChatCompletion $completion): array
    {
        try {
            $this->retriever->revalidate($tenant, $completion->chatbot_id, $completion->evidence ?? []);
        } catch (Throwable) {
            throw new CompletionError('knowledge_changed', 'The evidence for this cached answer is no longer available.', 409);
        }
        if (! is_array($completion->response)) {
            throw new CompletionError('response_unavailable', 'The cached answer is unavailable.');
        }

        $response = $completion->response;
        try {
            $response['itechorbit']['sources'] = $this->references->resolve($tenant, $completion->chatbot_id, $response['itechorbit']['sources'] ?? [], $completion->evidence ?? []);
        } catch (Throwable) {
            throw new CompletionError('knowledge_changed', 'The references for this answer are no longer available.', 409);
        }

        return $response;
    }
}
