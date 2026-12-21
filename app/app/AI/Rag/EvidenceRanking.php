<?php

namespace App\AI\Rag;

/** Small bounded lexical signal complements embeddings; it never authorizes evidence. */
final class EvidenceRanking
{
    /** @return list<string> */
    public function terms(string $question): array
    {
        $text = mb_strtolower($question);
        if (preg_match('/\b(get in touch|reach you|reach us|contact|email|phone)\b/u', $text)) {
            $text .= ' contact email phone';
        }
        if (preg_match('/\b(office|located|location|address)\b/u', $text)) {
            $text .= ' address location';
        }
        if (preg_match('/\b(price|pricing|cost|costs|quote)\b/u', $text)) {
            $text .= ' pricing price quote';
        }
        $words = preg_split('/[^\pL\pM\pN]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stop = ['what', 'which', 'how', 'does', 'this', 'website', 'you', 'your', 'can', 'help', 'me', 'please', 'tell', 'about', 'are', 'is', 'the', 'of', 'and', 'a', 'an', 'do', 'to', 'get', 'in', 'our', 'we', 'us', 'i', 'use', 'using', 'team', 'with', 'for', 'from', 'that', 'it', 'its', 'have', 'has', 'where', 'when', 'would', 'could', 'should', 'will', 'there', 'their', 'here', 'also', 'any', 'some', 'much', 'many', 'more', 'information', 'details', 'give', 'need', 'want', 'new', 'my'];

        return array_slice(array_values(array_unique(array_filter($words, fn ($word) => mb_strlen($word) > 2 && ! in_array($word, $stop, true)))), 0, 12);
    }

    public function score(string $question, string $title, string $text): int
    {
        $score = 0;
        foreach ($this->terms($question) as $term) {
            $score += $this->matches($title, $term) ? ($this->exact($title, $term) ? 8 : 4) : 0;
            $score += $this->matches($text, $term) ? 3 : 0;
        }

        return $score;
    }

    private function exact(string $text, string $term): bool
    {
        return preg_match('/(?<![\pL\pM\pN])'.preg_quote($term, '/').'(?![\pL\pM\pN])/iu', $text) === 1;
    }

    private function matches(string $text, string $term): bool
    {
        $stem = mb_strlen($term) > 4 && str_ends_with($term, 's') && ! str_ends_with($term, 'ss') ? mb_substr($term, 0, -1) : $term;

        return preg_match('/(?<![\pL\pM\pN])'.preg_quote($stem, '/').'(?:s|es)?(?![\pL\pM\pN])/iu', $text) === 1;
    }
}
