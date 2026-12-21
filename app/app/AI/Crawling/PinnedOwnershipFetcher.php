<?php

namespace App\AI\Crawling;

/** Ownership checks reuse the pinned transport without enabling website crawling. */
final readonly class PinnedOwnershipFetcher implements OwnershipFetcher
{
    public function __construct(private PinnedHttpsFetcher $transport) {}

    public function fetch(string $origin, string $url, int $maximumBytes = 1048576): FetchedPage
    {
        return $this->transport->fetchProof($origin, $url, $maximumBytes);
    }
}
