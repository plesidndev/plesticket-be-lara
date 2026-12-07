<?php

namespace App\Services\Catalog;

use App\Services\Catalog\Data\AudioTechnical;
use InvalidArgumentException;

/** Header inspection only: this does not decode or certify the audio payload. */
final class AudioInspector
{
    public function inspect(string $path): AudioTechnical
    {
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new InvalidArgumentException('Audio header is unreadable.');
        }
        try {
            $size = fstat($stream)['size'];
            $marker = $this->read($stream, 4);

            return match ($marker) {
                'RIFF' => $this->wav($stream, $size),
                'fLaC' => $this->flac($stream, $size),
                default => throw new InvalidArgumentException('Audio must be PCM WAV or FLAC.'),
            };
        } finally {
            fclose($stream);
        }
    }

    private function wav($stream, int $size): AudioTechnical
    {
        $end = unpack('V', $this->read($stream, 4))[1] + 8;
        if ($this->read($stream, 4) !== 'WAVE' || $end > $size || $end < 12) {
            throw new InvalidArgumentException('Invalid or truncated WAV header.');
        }
        $format = null;
        $dataSize = null;
        while (ftell($stream) + 8 <= $end) {
            $id = $this->read($stream, 4);
            $length = unpack('V', $this->read($stream, 4))[1];
            $start = ftell($stream);
            if ($start + $length + ($length % 2) > $end) {
                throw new InvalidArgumentException('Truncated WAV chunk.');
            }
            if ($id === 'fmt ') {
                if ($length < 16) {
                    throw new InvalidArgumentException('Invalid WAV format chunk.');
                }
                $format = unpack('vtag/vchannels/Vrate/Vbyte_rate/valign/vbits', $this->read($stream, 16));
                if ($format['tag'] === 0xFFFE) {
                    if ($length < 40) {
                        throw new InvalidArgumentException('Invalid extensible WAV format.');
                    }
                    $extra = $this->read($stream, 24);
                    $extension = unpack('vsize/vvalid_bits/Vmask', substr($extra, 0, 8));
                    if ($extension['size'] < 22 || $length < $extension['size'] + 18 || substr($extra, 8, 16) !== hex2bin('0100000000001000800000aa00389b71')) {
                        throw new InvalidArgumentException('Audio must use PCM WAV encoding.');
                    }
                    $format['valid_bits'] = $extension['valid_bits'] ?: $format['bits'];
                    $format['tag'] = 1;
                }
            } elseif ($id === 'data') {
                $dataSize = ($dataSize ?? 0) + $length;
            }
            fseek($stream, $start + $length + ($length % 2));
        }
        if ($format === null || $dataSize === null || $format['tag'] !== 1 || $format['rate'] < 1 || $format['channels'] < 1 || $format['bits'] < 1 || $format['bits'] % 8 !== 0 || ($format['valid_bits'] ?? $format['bits']) > $format['bits']) {
            throw new InvalidArgumentException('Invalid PCM WAV header.');
        }
        $align = $format['channels'] * intdiv($format['bits'], 8);
        if ($format['align'] !== $align || $format['byte_rate'] !== $format['rate'] * $align || $dataSize % $align !== 0) {
            throw new InvalidArgumentException('Invalid PCM WAV block alignment.');
        }

        return new AudioTechnical($format['rate'], $format['valid_bits'] ?? $format['bits'], $format['channels'], $dataSize / ($format['rate'] * $align), 'pcm');
    }

    private function flac($stream, int $size): AudioTechnical
    {
        $block = $this->read($stream, 4);
        $length = unpack('N', "\0".substr($block, 1, 3))[1];
        if ((ord($block[0]) & 0x7F) !== 0 || $length !== 34 || $size < 42) {
            throw new InvalidArgumentException('Invalid FLAC STREAMINFO block.');
        }
        $info = $this->read($stream, 34);
        $packed = unpack('Nhigh/Nlow', substr($info, 10, 8));
        $rate = $packed['high'] >> 12;
        $channels = (($packed['high'] >> 9) & 7) + 1;
        $bits = (($packed['high'] >> 4) & 31) + 1;
        $samples = (($packed['high'] & 15) << 32) | $packed['low'];
        if ($rate === 0 || $samples === 0) {
            throw new InvalidArgumentException('FLAC must declare a sample rate and total sample count.');
        }

        return new AudioTechnical($rate, $bits, $channels, $samples / $rate, 'flac');
    }

    private function read($stream, int $length): string
    {
        $bytes = fread($stream, $length);
        if ($bytes === false || strlen($bytes) !== $length) {
            throw new InvalidArgumentException('Audio header is unreadable or truncated.');
        }

        return $bytes;
    }
}
