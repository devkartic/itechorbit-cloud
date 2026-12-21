<?php

namespace App\AI\Crawling;

interface PublicFetcher
{
    public function fetch(string $origin, string $url, int $maximumBytes = 1048576): FetchedPage;
}
