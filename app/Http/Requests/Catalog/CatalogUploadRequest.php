<?php

namespace App\Http\Requests\Catalog;

use App\Rules\RgbArtwork;
use Illuminate\Foundation\Http\FormRequest;

class CatalogUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function messages(): array
    {
        $minimum = (int) config('catalog.min_artwork_px');

        return ['file.dimensions' => "The cover must be square and at least {$minimum} × {$minimum} pixels."];
    }

    public function rules(): array
    {
        $fileRules = match ($this->input('kind')) {
            'artwork' => [new RgbArtwork, 'image', 'mimes:jpg,jpeg,png', 'extensions:jpg,jpeg,png', 'max:'.config('catalog.max_artwork_kb'), 'dimensions:ratio=1,min_width='.config('catalog.min_artwork_px').',min_height='.config('catalog.min_artwork_px')],
            'audio' => ['mimetypes:audio/wav,audio/x-wav,audio/vnd.wave,audio/wave,audio/flac,audio/x-flac', 'extensions:wav,flac', 'max:'.config('catalog.max_audio_kb')],
            'video' => ['mimetypes:video/mp4,video/quicktime', 'extensions:mp4,mov', 'max:'.config('catalog.max_video_kb')],
            default => [],
        };

        return [
            'kind' => ['required', 'in:artwork,audio,video'],
            'track_id' => ['required_if:kind,audio', 'prohibited_unless:kind,audio', 'uuid'],
            'file' => ['required', 'file', ...$fileRules],
        ];
    }
}
