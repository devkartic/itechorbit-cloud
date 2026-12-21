<?php

namespace App\AI\Contracts;

interface WebsiteVectorPurger
{
    /** @param list<string> $assistantIds */
    public function purge(string $organizationId, string $collection, array $assistantIds): void;
}
