<?php

namespace Tests\Support;

class CatalogAudio
{
    public static function wav(int $rate = 44100, int $bits = 16, int $channels = 2, float $seconds = 1, bool $extensible = false, bool $oddChunk = false): string
    {
        $align = $channels * intdiv($bits, 8);
        $format = pack('vvVVvv', $extensible ? 0xFFFE : 1, $channels, $rate, $rate * $align, $align, $bits);
        if ($extensible) {
            $format .= pack('vvV', 22, $bits, 3).hex2bin('0100000000001000800000aa00389b71');
        }
        $samples = str_repeat("\0", (int) ($rate * $seconds) * $align);
        $body = 'WAVE'.($oddChunk ? 'JUNK'.pack('V', 1).'x'."\0" : '').'fmt '.pack('V', strlen($format)).$format.'data'.pack('V', strlen($samples)).$samples;
        if (strlen($samples) % 2) {
            $body .= "\0";
        }

        return 'RIFF'.pack('V', strlen($body)).$body;
    }

    public static function flac(int $rate = 48000, int $bits = 24, int $channels = 2, int $samples = 96000): string
    {
        $high = ($rate << 12) | (($channels - 1) << 9) | (($bits - 1) << 4) | ($samples >> 32);

        return 'fLaC'."\x80\x00\x00\x22".pack('nn', 4096, 4096).str_repeat("\0", 6).pack('NN', $high, $samples & 0xFFFFFFFF).str_repeat("\0", 16);
    }
}
