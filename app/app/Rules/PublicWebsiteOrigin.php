<?php

namespace App\Rules;

use App\Domain\Websites\WebsiteHost;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\ValidationException;

final class PublicWebsiteOrigin implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            if (! is_string($value)) {
                throw new \InvalidArgumentException;
            }
            WebsiteHost::origin($value);
        } catch (\InvalidArgumentException|ValidationException) {
            $fail('Use a public HTTPS hostname without credentials, a custom port, path or query.');
        }
    }
}
