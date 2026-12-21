<?php

namespace App\Domain\Websites;

use Illuminate\Validation\ValidationException;

final class WebsiteHost
{
    public static function hostname(string $origin): string
    {
        if (strlen($origin) > 1024 || ! mb_check_encoding($origin, 'UTF-8')) {
            throw ValidationException::withMessages(['origin' => 'Enter a valid HTTPS website origin.']);
        }
        // Normalize case before PHP parses multibyte host bytes; origins cannot contain application paths.
        $parts = parse_url(mb_strtolower($origin, 'UTF-8'));
        $host = rtrim(mb_strtolower($parts['host'] ?? '', 'UTF-8'), '.');
        $info = [];
        $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46, $info);
        if (! $parts || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443) || ! in_array($parts['path'] ?? '', ['', '/'], true)
            || $ascii === false || ($info['errors'] ?? 0) !== 0 || strlen($ascii) > 253
            || filter_var($ascii, FILTER_VALIDATE_IP)
            || ! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/D', $ascii)
            || preg_match('/\.(localhost|local|internal|test|invalid|example)$/D', $ascii)) {
            throw ValidationException::withMessages(['origin' => 'Use a public HTTPS hostname without credentials, a custom port, path or query.']);
        }

        return strtolower($ascii);
    }

    public static function origin(string $origin): string
    {
        return 'https://'.self::hostname($origin);
    }
}
