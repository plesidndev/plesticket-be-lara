<?php

namespace App\Services;

use Illuminate\Support\Str;

class MasterDataCode
{
    /** @param iterable<string> $existingCodes */
    public static function generate(string $name, iterable $existingCodes): string
    {
        $base = Str::slug($name, '_');
        if ($base === '' || ! preg_match('/^[a-z]/', $base)) {
            $base = 'entry_'.$base;
        }
        $base = rtrim(substr($base, 0, 40), '_');
        $existing = array_fill_keys(is_array($existingCodes) ? $existingCodes : iterator_to_array($existingCodes), true);
        $code = $base;
        for ($suffix = 2; isset($existing[$code]); $suffix++) {
            $tail = '_'.$suffix;
            $code = rtrim(substr($base, 0, 40 - strlen($tail)), '_').$tail;
        }

        return $code;
    }
}
