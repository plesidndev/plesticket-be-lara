<?php

namespace App\Services\Catalog\Revenue;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/**
 * Streams an ONErpm "Details" workbook: the `Masters` sheet row by row, plus the Net total of the
 * `Summary` sheet when it can be read. Rows are handed to the caller as they are parsed.
 */
class DetailsReportParser
{
    private const REQUIRED = ['upc', 'isrc', 'track title', 'store', 'territory', 'transaction month', 'accounted date', 'currency', 'gross', 'net'];

    private const MAX_ERRORS = 20;

    /**
     * @param  callable(array<string, mixed>): void  $sink  receives each parsed row
     * @return array{rows: int, summary_net: ?string}
     */
    public function parse(string $path, int $maxRows, callable $sink): array
    {
        // Keeping empty rows makes the iterator key the worksheet's own row number.
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));
        try {
            $reader->open($path);
            $summary = null;
            $rows = null;
            foreach ($reader->getSheetIterator() as $sheet) {
                $name = trim($sheet->getName());
                if (strcasecmp($name, 'Masters') === 0) {
                    $rows = $this->masters($sheet->getRowIterator(), $maxRows, $sink);
                } elseif (strcasecmp($name, 'Summary') === 0) {
                    $summary = $this->summary($sheet->getRowIterator());
                }
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['file' => 'This file is not a readable .xlsx workbook.']);
        } finally {
            try {
                $reader->close();
            } catch (Throwable) {
                // The reader never opened.
            }
        }
        if ($rows === null) {
            throw ValidationException::withMessages(['file' => 'The workbook has no "Masters" sheet.']);
        }

        return ['rows' => $rows, 'summary_net' => $summary];
    }

    private function masters(iterable $iterator, int $maxRows, callable $sink): int
    {
        $columns = null;
        $count = 0;
        $errors = [];
        foreach ($iterator as $number => $row) {
            $cells = $row->toArray();
            if ($this->blank($cells)) {
                continue;
            }
            if ($columns === null) {
                $columns = $this->columns($cells);

                continue;
            }
            if (++$count > $maxRows) {
                throw ValidationException::withMessages(['file' => "The report has more than {$maxRows} rows."]);
            }
            try {
                $sink($this->line($columns, $cells, (int) $number));
            } catch (InvalidArgumentException $e) {
                $errors[] = "Row {$number}: {$e->getMessage()}";
                if (count($errors) >= self::MAX_ERRORS) {
                    break;
                }
            }
        }
        if ($columns === null) {
            throw ValidationException::withMessages(['file' => 'The "Masters" sheet is empty.']);
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => $errors]);
        }
        if ($count === 0) {
            throw ValidationException::withMessages(['file' => 'The "Masters" sheet has no rows.']);
        }

        return $count;
    }

    /** @return array<string, int> normalized header => column index */
    private function columns(array $header): array
    {
        $columns = [];
        foreach ($header as $index => $value) {
            $name = $this->header($value);
            if ($name !== '' && ! isset($columns[$name])) {
                $columns[$name] = $index;
            }
        }
        $missing = array_diff(self::REQUIRED, array_keys($columns));
        if ($missing) {
            throw ValidationException::withMessages(['file' => 'Missing columns in "Masters": '.implode(', ', $missing).'.']);
        }

        return $columns;
    }

    /** @return array<string, mixed> */
    private function line(array $columns, array $cells, int $number): array
    {
        $text = function (string $name, int $limit = 255) use ($columns, $cells): ?string {
            $value = isset($columns[$name]) ? ($cells[$columns[$name]] ?? null) : null;
            $value = $value instanceof DateTimeInterface ? $value->format('Y-m-d') : trim(str_replace("\u{00A0}", ' ', (string) ($value ?? '')));

            return $value === '' ? null : mb_substr($value, 0, $limit);
        };
        $raw = fn (string $name): mixed => isset($columns[$name]) ? ($cells[$columns[$name]] ?? null) : null;
        $money = function (string $name, bool $required) use ($raw): ?string {
            $value = $raw($name);
            if ($value === null || (is_string($value) && trim($value) === '')) {
                return $required ? throw new InvalidArgumentException(ucfirst($name).' is empty.') : null;
            }
            try {
                $number = Decimal::parse($value);
            } catch (InvalidArgumentException) {
                throw new InvalidArgumentException(ucfirst($name).' is not a number.');
            }
            // The columns are numeric(20,10): ten digits before the point.
            if (! Decimal::fits($number, 10)) {
                throw new InvalidArgumentException(ucfirst($name).' is out of range.');
            }

            return $number;
        };
        $count = function (string $name) use ($money): int {
            $value = $money($name, false);
            if ($value === null) {
                return 0;
            }
            if (! str_ends_with($value, '.0000000000')) {
                throw new InvalidArgumentException(ucfirst($name).' must be a whole number.');
            }

            return (int) substr($value, 0, -11);
        };
        $currency = strtoupper((string) $text('currency', 10));
        if ($currency !== 'USD') {
            throw new InvalidArgumentException('Currency must be USD.');
        }
        $store = $text('store', 100);
        if ($store === null) {
            throw new InvalidArgumentException('Store is empty.');
        }
        $code = fn (string $name): ?string => ($value = $text($name, 40)) === null ? null : mb_substr(strtoupper(preg_replace('/[\s-]+/', '', $value)), 0, 20);

        return [
            'row_number' => $number,
            'upc' => $code('upc'),
            'isrc' => $code('isrc'),
            'album_title' => $text('album title'),
            'track_title' => $text('track title'),
            'product_type' => $text('product type', 50),
            'store' => $store,
            'territory' => $text('territory', 10),
            'sale_type' => $text('sale type', 50),
            'transaction_month' => $this->date($raw('transaction month'), 'Transaction Month')->format('Y-m-01'),
            'accounted_date' => $this->date($raw('accounted date'), 'Accounted Date')->format('Y-m-d'),
            'gross' => $money('gross', true),
            'net' => $money('net', true),
            'fees' => $money('fees', false),
            'onerpm_share_pct' => $money('% share', false),
            'quantity' => $count('quantity'),
            'creations' => $count('creations'),
            'views' => $count('views'),
        ];
    }

    private function date(mixed $value, string $name): DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }
        if (is_int($value) || is_float($value)) {
            // An unformatted Excel date serial.
            if ($value > 20000 && $value < 80000) {
                return (new DateTimeImmutable('1899-12-30'))->modify('+'.(int) $value.' days');
            }
        }
        $text = trim(str_replace("\u{00A0}", ' ', (string) ($value ?? '')));
        foreach (['Y-m-d', 'Y/m/d', 'Y-m', 'Y/m', 'd/m/Y', 'm/Y', 'M Y', 'F Y', 'M-y', 'Y-m-d H:i:s'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $text);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                $year = (int) $date->format('Y');
                if ($year >= 2000 && $year <= 2100) {
                    return $date;
                }
            }
        }
        throw new InvalidArgumentException("{$name} is not a valid date.");
    }

    /**
     * The Net total on the Summary sheet: the value under a "Net" column on a "Total" row, else the
     * number beside the last label that reads "Net". Returns null when neither is found.
     */
    private function summary(iterable $iterator): ?string
    {
        $netColumn = null;
        $byTotal = $byLabel = null;
        foreach ($iterator as $row) {
            $cells = array_values($row->toArray());
            $headers = array_map(fn ($cell) => $this->header($cell), $cells);
            if ($netColumn === null && ($index = array_search('net', $headers, true)) !== false && $this->numbers($cells, $index + 1) === []) {
                $netColumn = $index;

                continue;
            }
            if ($netColumn !== null && preg_match('/^(grand )?total\b/', $headers[0] ?? '') && ($value = $this->number($cells[$netColumn] ?? null)) !== null) {
                $byTotal = $value;
            }
            foreach ($headers as $index => $header) {
                if (preg_match('/^(total )?net( revenue| amount| total)?( \(.*\))?:?$/', $header) && ($values = $this->numbers($cells, $index + 1))) {
                    $byLabel = $values[0];
                }
            }
        }

        $found = $byTotal ?? $byLabel;

        return $found !== null && Decimal::fits($found, 10) ? $found : null;
    }

    /** @return array<int, string> */
    private function numbers(array $cells, int $from): array
    {
        return array_values(array_filter(array_map(fn ($cell) => $this->number($cell), array_slice($cells, $from)), fn ($value) => $value !== null));
    }

    private function number(mixed $value): ?string
    {
        if ($value === null || $value instanceof DateTimeInterface || is_bool($value)) {
            return null;
        }
        try {
            return Decimal::parse(is_string($value) ? preg_replace('/^(USD|US\$|\$)\s*/i', '', trim($value)) : $value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function header(mixed $value): string
    {
        return is_string($value) ? trim(mb_strtolower(preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $value)) ?? '')) : '';
    }

    private function blank(array $cells): bool
    {
        foreach ($cells as $cell) {
            if ($cell instanceof DateTimeInterface || trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }
}
