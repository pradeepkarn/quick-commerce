<?php

namespace App\Exports\Services;

use App\Exports\Contracts\ExportReport;
use InvalidArgumentException;

/**
 * The reports listed in config/exports.php, resolved from the container.
 */
class ReportRegistry
{
    /**
     * @return array<string, ExportReport>
     */
    public function all(): array
    {
        $reports = [];

        foreach (array_keys($this->classes()) as $key) {
            $reports[$key] = $this->get($key);
        }

        return $reports;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->classes());
    }

    public function get(string $key): ExportReport
    {
        $class = $this->classes()[$key] ?? null;

        if ($class === null) {
            throw new InvalidArgumentException("Unknown export report [{$key}].");
        }

        $report = app($class);

        if (! $report instanceof ExportReport) {
            throw new InvalidArgumentException("Export report [{$key}] must implement ".ExportReport::class.'.');
        }

        return $report;
    }

    /**
     * @return array<string, class-string>
     */
    private function classes(): array
    {
        /** @var array<string, class-string> */
        return (array) config('exports.reports', []);
    }
}
