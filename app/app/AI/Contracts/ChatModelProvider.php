<?php

namespace App\AI\Contracts;

interface ChatModelProvider
{
    /** @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed>|null $responseSchema */
    public function complete(array $messages, ?array $responseSchema = null, ?int $timeoutSeconds = null, ?int $maxOutputTokens = null): string;
}
