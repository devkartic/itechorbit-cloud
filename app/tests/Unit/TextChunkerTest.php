<?php

namespace Tests\Unit;

use App\AI\Ingestion\TextChunker;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TextChunkerTest extends TestCase
{
    public function test_unicode_windows_preserve_content_overlap_and_hashes(): void
    {
        $text = str_repeat('বাংলা☀', 90);
        $chunks = (new TextChunker)->split($text, 200, 40);
        $reconstructed = $chunks[0]['text'];
        foreach (array_slice($chunks, 1) as $chunk) {
            $previous = $chunks[$chunk['position'] - 1]['text'];
            $this->assertSame(mb_substr($previous, -40), mb_substr($chunk['text'], 0, 40));
            $this->assertSame(hash('sha256', $chunk['text']), $chunk['hash']);
            $this->assertTrue(mb_check_encoding($chunk['text'], 'UTF-8'));
            $reconstructed .= mb_substr($chunk['text'], 40);
        }
        $this->assertSame($text, $reconstructed);
        $this->assertSame($chunks, (new TextChunker)->split($text, 200, 40));
    }

    public function test_normalization_is_deterministic_and_retains_paragraphs(): void
    {
        $chunks = (new TextChunker)->split(" \x00First\t paragraph\r\nSecond\x07 paragraph  ");
        $this->assertCount(1, $chunks);
        $this->assertSame("First paragraph\nSecond paragraph", $chunks[0]['text']);
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function invalidTexts(): iterable
    {
        yield 'empty' => ['   ', 1200, 150];
        yield 'invalid encoding' => ["\xff", 1200, 150];
        yield 'oversized bytes' => [str_repeat('x', 262145), 1200, 150];
        yield 'too many chunks' => [str_repeat('x', 100000), 200, 40];
        yield 'overlap budget' => ['text', 200, 51];
        yield 'negative overlap' => ['text', 200, -1];
        yield 'small chunks' => ['text', 100, 0];
    }

    #[DataProvider('invalidTexts')]
    public function test_invalid_text_or_budgets_are_rejected(string $text, int $size, int $overlap): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TextChunker)->split($text, $size, $overlap);
    }
}
