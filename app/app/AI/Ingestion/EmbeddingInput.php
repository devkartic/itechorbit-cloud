<?php

namespace App\AI\Ingestion;

final class EmbeddingInput
{
    public static function usesTaskPrefixes(string $model): bool
    {
        return preg_match('/^(?:[a-z0-9._-]+\/)?nomic-embed-text(?::|$)/i', $model) === 1;
    }

    public static function document(string $text): string
    {
        return self::usesTaskPrefixes((string) config('ai.embedding_model')) ? 'search_document: '.$text : $text;
    }

    public static function query(string $text): string
    {
        return self::usesTaskPrefixes((string) config('ai.embedding_model')) ? 'search_query: '.$text : $text;
    }
}
