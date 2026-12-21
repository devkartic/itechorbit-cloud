<?php

use App\Support\Secret;

return [
    // Enabling this never pulls a model or creates a collection.
    'visitor_queue_enabled' => (bool) env('AI_VISITOR_QUEUE_ENABLED', false),
    'visitor_queue_limit' => (int) env('AI_VISITOR_QUEUE_LIMIT', 10),
    'public_faq_questions' => array_values(array_filter(array_map('trim', explode('|', (string) env('AI_PUBLIC_FAQ_QUESTIONS', ''))))),
    'enabled' => (bool) env('AI_ENABLED', false),
    'crawling_enabled' => (bool) env('CRAWLING_ENABLED', false),
    'public_model' => 'itech-chatbot',
    'ollama_url' => env('OLLAMA_URL', 'http://itoc-ollama:11434'),
    'chat_model' => env('OLLAMA_CHAT_MODEL', ''),
    'embedding_model' => env('OLLAMA_EMBEDDING_MODEL', ''),
    'embedding_dimensions' => (int) env('AI_EMBEDDING_DIMENSIONS', 0),
    'qdrant_url' => env('QDRANT_URL', 'http://itoc-qdrant:6333'),
    'qdrant_key' => Secret::value(env('QDRANT_API_KEY_FILE'), env('QDRANT_API_KEY'), 'QDRANT_API_KEY'),
    // Each collection represents exactly one embedding model/version/dimension.
    'collection' => env('QDRANT_COLLECTION', ''),
    'timeout' => 45,
    'max_response_bytes' => 2 * 1024 * 1024,
    'max_input_characters' => 24000,
    'max_output_tokens' => 256,
    'verification_output_tokens' => 64,
    'chat_keep_alive_seconds' => (int) env('AI_CHAT_KEEP_ALIVE_SECONDS', 120),
    'embedding_cache_seconds' => 900,
    'score_threshold' => env('AI_SCORE_THRESHOLD', 0.7),
    'chat_timeout' => (int) env('AI_CHAT_TIMEOUT', 45),
];
