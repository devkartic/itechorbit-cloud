<?php

namespace App\AI\Ingestion;

use InvalidArgumentException;

final class TextChunker
{
    /**
     * Deterministic Unicode windows prefer paragraph boundaries. Not an HTML/PDF parser or token counter.
     *
     * @return list<array{position: int, text: string, hash: string}>
     */
    public function split(string $text, int $size = 1200, int $overlap = 150): array
    {
        if ($size < 200 || $size > 4000 || $overlap < 0 || $overlap > intdiv($size, 4)) {
            throw new InvalidArgumentException('Invalid knowledge chunk boundaries.');
        }
        // Bound bytes before regex/Unicode operations; bound chunk count afterwards.
        if (strlen($text) > 256 * 1024 || ! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('Knowledge text is too large or is not UTF-8.');
        }
        // Preserve line breaks while removing unsafe control characters.
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
        $text = trim(preg_replace('/[\p{Z}\t]+/u', ' ', $text) ?? '');
        if ($text === '') {
            throw new InvalidArgumentException('Knowledge text must contain content.');
        }
        $length = mb_strlen($text);
        $chunks = [];
        for ($start = 0; $start < $length;) {
            $end = min($length, $start + $size);
            if ($end < $length) {
                $window = mb_substr($text, $start, $size);
                $boundary = mb_strrpos($window, "\n");
                if ($boundary !== false && $boundary >= (int) ($size * 0.6)) {
                    $end = $start + $boundary;
                }
            }
            $content = trim(mb_substr($text, $start, $end - $start));
            if ($content !== '') {
                if (count($chunks) >= 256) {
                    throw new InvalidArgumentException('Knowledge text exceeds its chunk budget.');
                }
                $chunks[] = ['position' => count($chunks), 'text' => $content, 'hash' => hash('sha256', $content)];
            }
            if ($end >= $length) {
                break;
            }
            $start = max($start + 1, $end - $overlap);
        }

        return $chunks;
    }
}
