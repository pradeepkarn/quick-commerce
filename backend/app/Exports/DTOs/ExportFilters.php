<?php

namespace App\Exports\DTOs;

use Carbon\CarbonImmutable;

/**
 * A report's date range, picked as whole days in the display timezone, plus the report's own on/off options.
 */
final readonly class ExportFilters
{
    /**
     * @param  array<string, bool>  $options
     */
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public array $options = [],
    ) {}

    /**
     * @param  array{from: string, to: string, options?: array<string, scalar|null>}  $filters
     */
    public static function fromArray(array $filters): self
    {
        $timezone = self::timezone();

        return new self(
            CarbonImmutable::createFromFormat('Y-m-d', $filters['from'], $timezone)->startOfDay(),
            CarbonImmutable::createFromFormat('Y-m-d', $filters['to'], $timezone)->startOfDay(),
            array_map(fn ($value) => (bool) $value, $filters['options'] ?? []),
        );
    }

    /**
     * @return array{from: string, to: string, options: array<string, bool>}
     */
    public function toArray(): array
    {
        $options = $this->options;
        ksort($options);

        return ['from' => $this->from->toDateString(), 'to' => $this->to->toDateString(), 'options' => $options];
    }

    /**
     * Start of the first day, in UTC for queries.
     */
    public function startUtc(): CarbonImmutable
    {
        return $this->from->startOfDay()->utc();
    }

    /**
     * End of the last day, in UTC for queries.
     */
    public function endUtc(): CarbonImmutable
    {
        return $this->to->endOfDay()->utc();
    }

    public function option(string $name): bool
    {
        return $this->options[$name] ?? false;
    }

    public static function timezone(): string
    {
        return (string) config('app.display_timezone', 'Asia/Kolkata');
    }
}
