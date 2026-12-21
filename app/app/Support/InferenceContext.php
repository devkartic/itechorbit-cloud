<?php

namespace App\Support;

use App\Models\AiInferenceRun;
use App\Models\ChatCompletion;
use App\Models\KnowledgeRevision;

final class InferenceContext
{
    /** @var array<string,int|string> */
    private array $diagnostics = [];

    public function timing(string $stage, float $started): void
    {
        $this->diagnostics[$stage] = max(0, (int) round((microtime(true) - $started) * 1000));
    }

    public function outcome(string $reason): void
    {
        $this->diagnostics['outcome'] = $reason;
    }

    /** @return array<string,int|string> */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    private ?ChatCompletion $completion = null;

    private ?KnowledgeRevision $revision = null;

    public function setRevision(KnowledgeRevision $revision): void
    {
        $this->completion = null;
        $this->revision = $revision;
    }

    public function set(ChatCompletion $completion): void
    {
        $this->completion = $completion;
        $this->revision = null;
    }

    public function clear(): void
    {
        $this->completion = null;
        $this->revision = null;
        $this->diagnostics = [];
    }

    /** @param array<string,mixed> $result */
    public function record(string $model, string $operation, array $result): void
    {
        $subject = $this->completion ?? $this->revision;
        if (! $subject) {
            return;
        }
        $bounded = fn ($value): ?int => is_int($value) && $value >= 0 ? $value : null;
        AiInferenceRun::create(['organization_id' => $subject->organization_id, 'chat_completion_id' => $this->completion?->id, 'knowledge_revision_id' => $this->revision?->id, 'provider' => 'ollama', 'model' => $model, 'operation' => $operation, 'input_tokens' => $bounded($result['prompt_eval_count'] ?? null), 'output_tokens' => $bounded($result['eval_count'] ?? null), 'duration_ns' => $bounded($result['total_duration'] ?? null), 'load_duration_ns' => $bounded($result['load_duration'] ?? null), 'prompt_duration_ns' => $bounded($result['prompt_eval_duration'] ?? null), 'generation_duration_ns' => $bounded($result['eval_duration'] ?? null), 'cost_minor' => null, 'currency' => null]);
    }
}
