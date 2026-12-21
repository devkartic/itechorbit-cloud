<?php

namespace App\AI\Crawling;

final readonly class FetchedPage
{
    /** @param array<string, string> $headers */
    public function __construct(public int $status, public string $url, public array $headers, public string $body) {}
}
