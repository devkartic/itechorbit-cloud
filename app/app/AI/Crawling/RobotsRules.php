<?php

namespace App\AI\Crawling;

final class RobotsRules
{
    /** @var list<array{allow: bool, pattern: string}> */
    private array $rules = [];

    /** @var list<string> */
    public array $sitemaps = [];

    public function __construct(string $body)
    {
        if (strlen($body) > 524288 || ! mb_check_encoding($body, 'UTF-8')) {
            throw new CrawlFailure('Website robots policy is invalid or exceeds its budget.');
        }
        $groups = [];
        $agents = [];
        $rules = [];
        $hasRules = false;
        foreach (explode("\n", $body) as $line) {
            $line = trim(explode('#', $line, 2)[0]);
            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = array_map('trim', explode(':', $line, 2));
            $name = strtolower($name);
            if ($name === 'sitemap' && count($this->sitemaps) < 5) {
                $this->sitemaps[] = $value;
            } elseif ($name === 'user-agent') {
                if ($hasRules) {
                    $groups[] = [$agents, $rules];
                    $agents = $rules = [];
                    $hasRules = false;
                }
                $agents[] = strtolower($value);
            } elseif (in_array($name, ['allow', 'disallow'], true) && $agents !== []) {
                $hasRules = true;
                if ($value !== '') {
                    if (count($rules) >= 1000 || strlen($value) > 2048 || ! str_starts_with($value, '/')) {
                        throw new CrawlFailure('Website robots policy exceeds its rule budget.');
                    }
                    $rules[] = ['allow' => $name === 'allow', 'pattern' => $value];
                }
            } elseif ($name === 'crawl-delay' && $agents !== [] && is_numeric($value) && (float) $value > 1) {
                // Initial crawler refuses sites requesting a slower rate rather than ignoring it.
                throw new CrawlFailure('This website requests a slower crawl than the supported policy.');
            }
        }
        $groups[] = [$agents, $rules];
        $specific = array_filter($groups, fn (array $group): bool => in_array('itechorbitbot', $group[0], true));
        foreach ($specific !== [] ? $specific : array_filter($groups, fn (array $group): bool => in_array('*', $group[0], true)) as $group) {
            $this->rules = [...$this->rules, ...$group[1]];
        }
    }

    public function allows(string $url): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        // Decode unreserved bytes, preserve reserved octets and normalize hex case.
        $path = preg_replace_callback('/%([a-fA-F0-9]{2})/', function (array $match): string {
            $char = chr(hexdec($match[1]));

            return preg_match('/[a-zA-Z0-9._~-]/', $char) ? $char : '%'.strtoupper($match[1]);
        }, $path) ?? $path;
        $length = -1;
        $allowed = true;
        foreach ($this->rules as $rule) {
            $pattern = $rule['pattern'];
            // Fail closed on complex encodings in rules instead of guessing robot semantics.
            if (str_contains($pattern, '%') || preg_match('/[^\x20-\x7E]/', $pattern)) {
                return false;
            }
            $end = str_ends_with($pattern, '$');
            $regex = str_replace('\\*', '.*', preg_quote($end ? substr($pattern, 0, -1) : $pattern, '~'));
            $weight = strlen(str_replace('*', '', $pattern));
            if (preg_match('~^'.$regex.($end ? '$' : '').'~D', $path)
                && ($weight > $length || ($weight === $length && $rule['allow']))) {
                $length = $weight;
                $allowed = $rule['allow'];
            }
        }

        return $allowed;
    }
}
