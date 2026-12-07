<?php

namespace App\Services\Catalog\Data;

final readonly class AudioTechnical
{
    public function __construct(
        public int $sample_rate,
        public int $bit_depth,
        public int $channels,
        public float $duration_seconds,
        public string $codec,
    ) {}

    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public function violations(array $limits): array
    {
        $errors = [];
        if ($this->sample_rate < $limits['min_sample_rate']) {
            $errors[] = "Audio sample rate must be at least {$limits['min_sample_rate']} Hz.";
        }
        if ($this->bit_depth < $limits['min_bit_depth']) {
            $errors[] = "Audio bit depth must be at least {$limits['min_bit_depth']} bits.";
        }
        if (! in_array($this->channels, $limits['allowed_channels'], true)) {
            $errors[] = 'Audio channels must be one of: '.implode(', ', $limits['allowed_channels']).'.';
        }
        if ($this->duration_seconds < $limits['min_duration_seconds']) {
            $errors[] = "Audio duration must be at least {$limits['min_duration_seconds']} seconds.";
        }

        return $errors;
    }
}
