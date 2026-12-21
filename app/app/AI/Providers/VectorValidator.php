<?php

namespace App\AI\Providers;

use App\AI\ProviderFailure;

final class VectorValidator
{
    /** @return list<float> */
    public static function validate(mixed $vector): array
    {
        $dimensions = (int) config('ai.embedding_dimensions');
        if ($dimensions < 1 || $dimensions > 8192 || ! is_array($vector) || ! array_is_list($vector) || count($vector) !== $dimensions) {
            throw new ProviderFailure('Embedding dimensions do not match the configured index.');
        }
        $result = [];
        $nonzero = false;
        foreach ($vector as $number) {
            if ((! is_float($number) && ! is_int($number)) || ! is_finite((float) $number)) {
                throw new ProviderFailure('Invalid embedding vector.');
            }
            $nonzero = $nonzero || $number != 0;
            $result[] = (float) $number;
        }
        if (! $nonzero) {
            throw new ProviderFailure('Invalid zero embedding vector.');
        }

        return $result;
    }
}
