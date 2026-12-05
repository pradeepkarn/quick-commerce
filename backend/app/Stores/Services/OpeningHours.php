<?php

namespace App\Stores\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

final class OpeningHours
{
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    private const DAY_MINUTES = 1440;

    private const WEEK_MINUTES = 10080;

    /**
     * @param  array<string, string|null>  $daily
     * @return array<string, list<array{opens_at: string, closes_at: string}>>
     */
    public static function fromForm(array $daily): array
    {
        $hours = [];
        foreach (self::DAYS as $day) {
            $value = trim($daily[$day] ?? '');
            if ($value === '') {
                continue;
            }

            foreach (explode(',', $value) as $interval) {
                if (! preg_match('/^((?:[01]\d|2[0-3]):[0-5]\d)\s*-\s*((?:[01]\d|2[0-3]):[0-5]\d)$/D', trim($interval), $times)
                    || $times[1] === $times[2]) {
                    throw ValidationException::withMessages(['form.hours.'.$day => 'Enter opening hours like 09:00-22:00. Start and end must differ.']);
                }

                $hours[$day][] = ['opens_at' => $times[1], 'closes_at' => $times[2]];
            }
        }

        $previousEnd = 0;
        foreach (self::ranges($hours) as [$start, $end, $day]) {
            if ($start < $previousEnd) {
                throw ValidationException::withMessages(['form.hours.'.$day => 'Opening intervals must not overlap, including after midnight.']);
            }

            $previousEnd = $end;
        }

        return $hours;
    }

    /** @param array<string, list<array{opens_at: string, closes_at: string}>> $hours */
    public static function contains(array $hours, CarbonInterface $at): bool
    {
        $localTime = $at->toImmutable()->setTimezone('Asia/Kolkata');
        $minute = ($localTime->dayOfWeekIso - 1) * self::DAY_MINUTES + $localTime->hour * 60 + $localTime->minute;
        foreach (self::ranges($hours) as [$start, $end]) {
            if ($start <= $minute && $minute < $end) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, list<array{opens_at: string, closes_at: string}>>  $hours
     * @return array{opens_at: string, closes_at: string, start: CarbonImmutable}|null
     */
    public static function currentOrNext(array $hours, CarbonInterface $at): ?array
    {
        $local = $at->toImmutable()->setTimezone('Asia/Kolkata');
        $best = null;
        for ($offset = -1; $offset <= 7; $offset++) {
            $day = $local->startOfDay()->addDays($offset);
            foreach ($hours[self::DAYS[$day->dayOfWeekIso - 1]] ?? [] as $interval) {
                $start = $day->addMinutes(self::minutes($interval['opens_at']));
                $end = $day->addMinutes(self::minutes($interval['closes_at']));
                if ($end->lt($start)) {
                    $end = $end->addDay();
                }
                if ($local->lt($end) && ($best === null || $start->lt($best['start']))) {
                    $best = $interval + ['start' => $start];
                }
            }
        }

        return $best;
    }

    /**
     * @param  array<string, list<array{opens_at: string, closes_at: string}>>  $hours
     * @return list<array{int, int, string}>
     */
    private static function ranges(array $hours): array
    {
        $ranges = [];
        foreach (self::DAYS as $weekday => $day) {
            $offset = $weekday * self::DAY_MINUTES;
            foreach ($hours[$day] ?? [] as $interval) {
                $start = $offset + self::minutes($interval['opens_at']);
                $end = $offset + self::minutes($interval['closes_at']);
                if ($end < $start) {
                    $end += self::DAY_MINUTES;
                }

                $ranges[] = [$start, min($end, self::WEEK_MINUTES), $day];
                if ($end > self::WEEK_MINUTES) {
                    $ranges[] = [0, $end - self::WEEK_MINUTES, $day];
                }
            }
        }

        sort($ranges);

        return $ranges;
    }

    private static function minutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }
}
