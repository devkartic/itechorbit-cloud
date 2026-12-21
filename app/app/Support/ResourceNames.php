<?php

namespace App\Support;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Normalizer;

final class ResourceNames
{
    public static function display(string $name, string $resource, string $field = 'name'): string
    {
        $name = Normalizer::normalize(Str::squish($name), Normalizer::FORM_C);
        if ($name === false || $name === '' || mb_strlen($name) > 100) {
            throw ValidationException::withMessages([$field => "Enter a {$resource} name between 1 and 100 characters."]);
        }

        return $name;
    }

    public static function key(string $name): string
    {
        $name = Normalizer::normalize(Str::squish($name), Normalizer::FORM_C);

        return mb_convert_case($name === false ? '' : $name, MB_CASE_FOLD, 'UTF-8');
    }
}
