<?php

namespace Tests\Unit;

use App\Services\Catalog\AudioInspector;
use App\Services\Catalog\Data\AudioTechnical;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\CatalogAudio;

class AudioInspectorTest extends TestCase
{
    public function test_pcm_extensible_and_flac_headers_are_parsed(): void
    {
        foreach ([CatalogAudio::wav(), CatalogAudio::wav(extensible: true, oddChunk: true), CatalogAudio::flac()] as $index => $bytes) {
            $technical = $this->inspect($bytes);
            $this->assertSame($index === 2 ? 48000 : 44100, $technical->sample_rate);
            $this->assertSame($index === 2 ? 24 : 16, $technical->bit_depth);
            $this->assertSame(2, $technical->channels);
            $this->assertSame($index === 2 ? 2.0 : 1.0, $technical->duration_seconds);
            $this->assertSame($index === 2 ? 'flac' : 'pcm', $technical->codec);
        }
        $technical = $this->inspect(CatalogAudio::flac(samples: (1 << 32) + 48000));
        $this->assertEqualsWithDelta(((1 << 32) + 48000) / 48000, $technical->duration_seconds, 0.00001);
    }

    public function test_bad_headers_truncation_float_wav_and_unknown_flac_duration_are_rejected(): void
    {
        $float = CatalogAudio::wav();
        $float = substr_replace($float, pack('v', 3), 20, 2);
        foreach (['fake', substr(CatalogAudio::wav(), 0, 100), $float, CatalogAudio::flac(samples: 0), substr(CatalogAudio::flac(), 0, 20)] as $bytes) {
            try {
                $this->inspect($bytes);
                $this->fail('Expected unreadable or unsupported header to fail.');
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    private function inspect(string $bytes): AudioTechnical
    {
        $path = tempnam(sys_get_temp_dir(), 'audio-test-');
        try {
            file_put_contents($path, $bytes);

            return (new AudioInspector)->inspect($path);
        } finally {
            unlink($path);
        }
    }
}
