<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

class RgbArtwork implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            return;
        }
        $info = @getimagesize($value->getRealPath());
        $colour = null;
        if (($info[2] ?? null) === IMAGETYPE_JPEG) {
            $colour = match ($info['channels'] ?? null) {
                3 => null, 4 => 'CMYK', 1 => 'greyscale', default => 'an unknown colour space',
            };
        } elseif (($info[2] ?? null) === IMAGETYPE_PNG) {
            $header = file_get_contents($value->getRealPath(), false, null, 0, 26);
            $colour = match (strlen($header) === 26 ? ord($header[25]) : -1) {
                2, 6 => null, 0, 4 => 'greyscale', 3 => 'palette indexed', default => 'an unknown colour space',
            };
        }
        if ($colour !== null) {
            $fail("Artwork must be RGB; this file is {$colour}.");
        }
    }
}
