<?php

namespace App\AI\Crawling;

use DOMDocument;
use DOMElement;
use DOMXPath;

final class HtmlKnowledge
{
    /** @return array{title: string, text: string, links: list<string>, noindex: bool} */
    public function extract(string $html, ?string $pageUrl = null): array
    {
        if (strlen($html) > 1048576 || ! mb_check_encoding($html, 'UTF-8')) {
            throw new CrawlFailure('HTML exceeds its budget or is not UTF-8.');
        }
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $title = trim($xpath->evaluate('string(//title)'));
        $noindex = false;
        foreach ($xpath->query('//meta') ?: [] as $meta) {
            if (! $meta instanceof DOMElement) {
                continue;
            }
            if (in_array(strtolower($meta->getAttribute('name')), ['robots', 'itechorbitbot'], true)
                && preg_match('/\b(noindex|none)\b/i', $meta->getAttribute('content'))) {
                $noindex = true;
            }
        }
        $links = [];
        foreach ($xpath->query('//a[@href]') ?: [] as $link) {
            if (! $link instanceof DOMElement) {
                continue;
            }
            if (count($links) >= 300) {
                break;
            }
            if (! preg_match('/\bnofollow\b/i', $link->getAttribute('rel'))) {
                $links[] = $link->getAttribute('href');
            }
        }
        // Remove non-public/active content before collecting visible contact information.
        foreach ($xpath->query('//script|//style|//noscript|//template|//iframe|//svg|//form|//*[@hidden]|//*[@aria-hidden="true"]') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }
        foreach ($xpath->query('//*[@style]') ?: [] as $node) {
            if ($node instanceof DOMElement && preg_match('/(?:display\s*:\s*none|visibility\s*:\s*hidden)/i', $node->getAttribute('style'))) {
                $node->parentNode?->removeChild($node);
            }
        }
        $contacts = [];
        foreach ($xpath->query('//a[@href]') ?: [] as $link) {
            if (! $link instanceof DOMElement) {
                continue;
            }
            $href = trim($link->getAttribute('href'));
            $label = trim($link->textContent);
            $target = null;
            if (preg_match('~^(?:mailto:|tel:)([^?\s]+)~i', $href, $match)) {
                $target = $match[1];
            } elseif ($pageUrl && preg_match('~^(?:https?://|/)[^?<>\s]*$~i', $href)) {
                try {
                    $target = SameOriginUrl::normalize('https://'.parse_url($pageUrl, PHP_URL_HOST), $href, $pageUrl);
                } catch (CrawlFailure) {
                    // No external or unsafe URL is promoted to an actionable website link.
                }
            }
            if ($target !== null && mb_strlen($target) <= 240) {
                $line = ($label === '' ? '' : $label.' — ').$target;
                if (preg_match('/contact|support|reach|email|phone|mailto:|tel:/i', $label.' '.$href)) {
                    $contacts[] = $line;
                }
                $link->appendChild($document->createTextNode(' — '.$target));
            }
        }
        foreach ($xpath->query('//header//address|//footer//address') ?: [] as $address) {
            $contacts[] = trim($address->textContent);
        }
        $contactText = implode("\n", array_slice(array_values(array_unique($contacts)), 0, 12));
        $contactText = mb_substr($contactText, 0, 1600);
        foreach ($xpath->query('//nav|//footer|//header') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }
        // Keep block boundaries; DOM textContent alone joins adjacent headings, list items and paragraphs.
        foreach ($xpath->query('//p|//div|//section|//article|//li|//h1|//h2|//h3|//h4|//h5|//h6|//dt|//dd|//address|//br|//tr') ?: [] as $block) {
            $block->parentNode?->insertBefore($document->createTextNode("\n"), $block);
            $block->appendChild($document->createTextNode("\n"));
        }
        $root = $xpath->query('//main')->item(0) ?? $xpath->query('//body')->item(0);
        $text = preg_replace('/[\p{Z}\t]+/u', ' ', $root->textContent ?? '') ?? '';
        $text = trim(preg_replace('/\s*\n\s*/u', "\n", $text) ?? '');
        $suffix = $contactText === '' ? '' : "\nPublished website contact information\n".$contactText;
        $budget = 32000 - mb_strlen($suffix);
        if (mb_strlen($text) > $budget) {
            $text = mb_substr($text, 0, $budget - 55)."\n[Page excerpt; remaining content not indexed.]";
        }
        $text = trim($text.$suffix);

        return ['title' => mb_substr($title === '' ? 'Website page' : $title, 0, 120), 'text' => $text, 'links' => $links, 'noindex' => $noindex];
    }

    /** @return list<string> */
    public function sitemap(string $xml): array
    {
        if (strlen($xml) > 1048576 || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new CrawlFailure('Unsafe sitemap XML.');
        }
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new CrawlFailure('Invalid sitemap XML.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $urls = [];
        foreach ($xpath->query('//*[local-name()="loc"]') ?: [] as $node) {
            if (count($urls) >= 200) {
                break;
            }
            $urls[] = trim($node->textContent);
        }

        return $urls;
    }
}
