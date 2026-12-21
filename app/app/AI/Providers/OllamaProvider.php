<?php

namespace App\AI\Providers;

use App\AI\Contracts\ChatModelProvider;
use App\AI\Contracts\EmbeddingProvider;
use App\AI\ProviderFailure;
use App\Support\InferenceContext;

final readonly class OllamaProvider implements ChatModelProvider, EmbeddingProvider
{
    public function __construct(private PrivateJsonClient $http) {}

    public function complete(array $messages, ?array $responseSchema = null, ?int $timeoutSeconds = null, ?int $maxOutputTokens = null): string
    {
        if (count($messages) < 1 || count($messages) > 16) {
            throw new ProviderFailure('Invalid chat messages.');
        }
        $length = 0;
        foreach ($messages as $message) {
            if (! in_array($message['role'], ['system', 'user', 'assistant'], true) || ! mb_check_encoding($message['content'], 'UTF-8')) {
                throw new ProviderFailure('Invalid chat messages.');
            }
            $length += mb_strlen($message['content']);
        }
        $this->validateLength($length);
        $tokens = $maxOutputTokens ?? (int) config('ai.max_output_tokens');
        if ($tokens < 1 || $tokens > 2048) {
            throw new ProviderFailure('Invalid AI output limit.');
        }
        $model = $this->model('chat_model');
        $payload = [
            'model' => $model, 'messages' => $messages, 'stream' => false, 'format' => $responseSchema ?? 'json',
            'options' => ['temperature' => 0, 'num_predict' => $tokens, 'num_ctx' => 4096], 'keep_alive' => $this->keepAlive(),
        ];
        // Qwen3 reasoning is disabled for bounded, structured customer replies and checks.
        if (preg_match('/^qwen3(?::|$)/i', $model)) {
            $payload['think'] = false;
        }
        $result = $this->http->request('POST', (string) config('ai.ollama_url'), '/api/chat', $payload, timeoutSeconds: $timeoutSeconds ?? (int) config('ai.chat_timeout', 45));
        $content = $result['message']['content'] ?? null;
        if (($result['model'] ?? null) !== $model || ($result['done'] ?? null) !== true || ($result['done_reason'] ?? '') !== 'stop'
            || ($result['message']['role'] ?? '') !== 'assistant' || ! is_string($content)
            || trim($content) === '' || ! mb_check_encoding($content, 'UTF-8') || mb_strlen($content) > 16000
            || ! empty($result['message']['tool_calls'])) {
            throw new ProviderFailure('Invalid or incomplete AI chat response.');
        }

        app(InferenceContext::class)->record($model, 'chat', $result);

        return $content;
    }

    public function embed(array $texts): array
    {
        if (count($texts) < 1 || count($texts) > 32) {
            throw new ProviderFailure('Invalid embedding batch.');
        }
        $length = 0;
        foreach ($texts as $text) {
            if (trim($text) === '' || ! mb_check_encoding($text, 'UTF-8')) {
                throw new ProviderFailure('Invalid embedding text.');
            }
            $length += mb_strlen($text);
        }
        $this->validateLength($length);
        $model = $this->model('embedding_model');
        $result = $this->http->request('POST', (string) config('ai.ollama_url'), '/api/embed', [
            'model' => $model, 'input' => $texts, 'truncate' => false, 'keep_alive' => '0',
        ]);
        $vectors = $result['embeddings'] ?? null;
        if (($result['model'] ?? null) !== $model || ! is_array($vectors) || ! array_is_list($vectors) || count($vectors) !== count($texts)) {
            throw new ProviderFailure('Invalid embedding response.');
        }

        $validated = array_map(VectorValidator::validate(...), $vectors);
        app(InferenceContext::class)->record($model, 'embedding', $result);

        return $validated;
    }

    private function keepAlive(): string
    {
        $seconds = (int) config('ai.chat_keep_alive_seconds', 120);
        if ($seconds < 0 || $seconds > 300) {
            throw new ProviderFailure('Invalid model retention limit.');
        }

        return $seconds.'s';
    }

    private function model(string $key): string
    {
        $model = (string) config('ai.'.$key);
        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:\/-]{0,127}$/D', $model)) {
            throw new ProviderFailure('An AI model must be configured explicitly.');
        }

        return $model;
    }

    private function validateLength(int $length): void
    {
        $maximum = (int) config('ai.max_input_characters');
        if ($maximum < 1 || $maximum > 64000 || $length < 1 || $length > $maximum) {
            throw new ProviderFailure('AI input exceeds its configured limit.');
        }
    }
}
