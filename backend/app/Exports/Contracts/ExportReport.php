<?php

namespace App\Exports\Contracts;

use App\Exports\DTOs\ExportFilters;
use App\Exports\DTOs\ExportScope;

/**
 * One downloadable report. Implemented inside the module that owns the data and listed in config/exports.php.
 * Format cells with App\Exports\Support\Cell so every report writes money, dates and labels the same way.
 */
interface ExportReport
{
    /**
     * Shown in the report picker, e.g. "Settlements".
     */
    public function label(): string;

    /**
     * One plain sentence on what each row is.
     */
    public function description(): string;

    /**
     * On/off filters besides the date range, as name => label (e.g. ['include_void' => 'Include cancelled orders']).
     *
     * @return array<string, string>
     */
    public function options(): array;

    /**
     * @return list<string>
     */
    public function headings(): array;

    /**
     * The rows, read in chunks. Each row has one cell per heading.
     *
     * @return iterable<list<string|int|null>>
     */
    public function rows(ExportScope $scope, ExportFilters $filters): iterable;
}
