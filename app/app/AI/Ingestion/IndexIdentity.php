<?php

namespace App\AI\Ingestion;

use Illuminate\Validation\ValidationException;

final readonly class IndexIdentity
{
    public function __construct(public string $model, public int $dimensions, public string $collection) {}

    public static function configured(): self
    {
        $model = (string) config('ai.embedding_model');
        $dimensions = (int) config('ai.embedding_dimensions');
        $collection = (string) config('ai.collection');
        if (! config('ai.enabled') || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:\/-]{0,127}$/D', $model)
            || $dimensions < 1 || $dimensions > 8192 || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $collection)
            || (int) config('ai.timeout') < 1 || (int) config('ai.timeout') > 45
            || trim((string) config('ai.qdrant_key')) === '') {
            throw ValidationException::withMessages(['knowledge' => 'AI indexing is disabled or has not been configured.']);
        }

        return new self($model, $dimensions, $collection);
    }

    public function fingerprint(string $contentHash): string
    {
        // Change the pipeline version whenever normalization/chunking behavior changes.
        return hash('sha256', implode("\n", ['website-v3-structured-1200-150-32k', $contentHash, $this->model, $this->dimensions, $this->collection]));
    }
}
