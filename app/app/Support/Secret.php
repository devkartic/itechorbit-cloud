<?php

namespace App\Support;

use RuntimeException;

final class Secret
{
    public static function value(?string $path, ?string $fallback, string $name): ?string
    {
        if ($path !== null && $path !== '') {
            if (! is_readable($path)) {
                throw new RuntimeException('Required mounted secret is unavailable: '.$name);
            }
            $value = trim((string) file_get_contents($path));
            if ($value === '') {
                throw new RuntimeException('Required mounted secret is empty: '.$name);
            }

            return $value;
        }

        return $fallback;
    }
}
