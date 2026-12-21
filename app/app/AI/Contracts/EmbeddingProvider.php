<?php

namespace App\AI\Contracts;

interface EmbeddingProvider
{
    /** @param list<string> $texts
     * @return list<list<float>>
     */
    public function embed(array $texts): array;
}
