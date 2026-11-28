<?php

namespace App\Exports\Support;

use RuntimeException;

/**
 * Writes a CSV to a temporary stream: UTF-8 with a BOM (so Excel shows ₹ and Hindi), one header row, and a guard
 * against spreadsheet formulas in text typed by sellers and customers.
 */
final class CsvWriter
{
    /** @var resource */
    private $stream;

    private int $rows = 0;

    /**
     * @param  list<string>  $headings
     */
    public function __construct(array $headings)
    {
        $stream = fopen('php://temp', 'w+b');

        if ($stream === false) {
            throw new RuntimeException('Could not open a temporary stream for the export.');
        }

        $this->stream = $stream;
        fwrite($this->stream, "\xEF\xBB\xBF");
        $this->put($headings);
    }

    /**
     * @param  list<string|int|null>  $row
     */
    public function add(array $row): void
    {
        $this->put($row);
        $this->rows++;
    }

    public function rowCount(): int
    {
        return $this->rows;
    }

    /**
     * The finished file, rewound for reading. The caller closes it.
     *
     * @return resource
     */
    public function stream()
    {
        rewind($this->stream);

        return $this->stream;
    }

    /**
     * A cell starting with = + - @ tab or CR would run as a formula in Excel or Sheets, so it gets a leading
     * apostrophe. Plain numbers we write ourselves (including negative amounts) are left alone.
     */
    public static function guard(string|int|null $value): string
    {
        if ($value === null) {
            return '';
        }

        $value = (string) $value;

        if ($value !== '' && ! is_numeric($value) && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * @param  list<string|int|null>  $cells
     */
    private function put(array $cells): void
    {
        fputcsv($this->stream, array_map(self::guard(...), $cells), ',', '"', '');
    }
}
