<?php

namespace App\AI\Crawling;

use App\Domain\Websites\WebsiteClaims;
use App\Models\Website;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Throwable;

final readonly class WebsiteOwnership
{
    public const META_NAME = 'itechorbit-site-verification';

    public function __construct(private OwnershipFetcher $fetcher) {}

    /** @return array{meta_tag:string,file_name:string,file_url:string,file_content:string}|null */
    public function instructions(Website $website): ?array
    {
        $token = $website->verification_token;
        if (! is_string($token) || ! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }
        $filename = 'itechorbit-verification-'.$token.'.txt';

        return ['meta_tag' => '<meta name="'.self::META_NAME.'" content="'.$token.'">',
            'file_name' => $filename, 'file_url' => $website->origin.'/'.$filename,
            'file_content' => self::META_NAME.'='.$token];
    }

    public function verify(Website $website): bool
    {
        $website = app(WebsiteClaims::class)->begin(clone $website);
        if (! $website) {
            return false;
        }
        $proof = $this->instructions($website);
        $matches = false;
        if ($proof) {
            try {
                $page = $this->fetcher->fetch($website->origin, $proof['file_url'], 1024);
                $matches = $page->status === 200 && $page->url === $proof['file_url']
                    && $this->contentType($page) === 'text/plain'
                    && hash_equals($proof['file_content'], trim($page->body));
            } catch (Throwable) {
                // A missing file does not prevent using the independent meta-tag option.
            }
            if (! $matches) {
                try {
                    $url = $website->origin.'/';
                    $page = $this->fetcher->fetch($website->origin, $url, 524288);
                    $matches = $page->status === 200 && $page->url === $url
                        && $this->contentType($page) === 'text/html'
                        && $this->matchesMeta($page->body, $website->verification_token);
                } catch (Throwable) {
                    // Network/transport/parser failures cannot confer ownership.
                }
            }
        }

        return app(WebsiteClaims::class)->record($website, $matches);
    }

    private function contentType(FetchedPage $page): string
    {
        return strtolower(trim(explode(';', $page->headers['content-type'] ?? '')[0]));
    }

    private function matchesMeta(string $html, string $token): bool
    {
        if ($html === '' || strlen($html) > 524288 || ! mb_check_encoding($html, 'UTF-8')) {
            return false;
        }
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                return false;
            }
            foreach ((new DOMXPath($document))->query('/html/head/meta') ?: [] as $meta) {
                if ($meta instanceof DOMElement && strtolower($meta->getAttribute('name')) === self::META_NAME
                    && hash_equals($token, $meta->getAttribute('content'))) {
                    return true;
                }
            }

            return false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
