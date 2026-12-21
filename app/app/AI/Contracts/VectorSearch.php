<?php

namespace App\AI\Contracts;

use App\AI\VectorScope;

interface VectorSearch
{
    /** @param list<float> $vector
     * @return list<array{id: string, chunk_id: string, score: float}>
     */
    public function search(VectorScope $scope, array $vector, int $limit = 5): array;

    /** @param list<VectorScope> $scopes
     * @param  list<float>  $vector
     * @return list<array{id: string, chunk_id: string, revision_id: string, score: float}>
     */
    public function searchCurrent(array $scopes, array $vector, int $limit = 5): array;

    /** @param list<array{chunk_id: string, vector: list<float>}> $points */
    public function upsert(VectorScope $scope, array $points): void;
}
