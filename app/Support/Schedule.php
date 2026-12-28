<?php

namespace App\Support;

/**
 * A doctor's working week, as plain rules (no database, so it can be checked exactly).
 *
 * A week is a list of 7 days, numbered like Carbon: 0 = Sunday … 5 = Friday, 6 = Saturday. Each day:
 *   day, on (works that day), from, to ("HH:MM"), break_from, break_to (both empty or both set).
 *
 * A slot is a bookable start time. It must fit completely inside a working window, so with 20-minute
 * slots a window ending at 09:50 has its last slot at 09:20 (it ends 09:40; 09:40 would end at 10:00).
 */
final class Schedule
{
    public const SLOT_CHOICES = [10, 15, 20, 30, 45, 60];

    /** Saturday to Thursday, 09:00–17:00, Friday off. */
    public static function defaults(): array
    {
        return array_map(fn (int $d) => [
            'day' => $d, 'on' => $d !== 5, 'from' => '09:00', 'to' => '17:00', 'break_from' => null, 'break_to' => null,
        ], range(0, 6));
    }

    /** Whatever was submitted, made into exactly 7 well-formed days (missing days are off). */
    public static function normalize(?array $input): array
    {
        $byDay = [];
        foreach ((array) $input as $row) {
            if (is_array($row) && isset($row['day']) && is_numeric($row['day']) && $row['day'] >= 0 && $row['day'] <= 6) {
                $byDay[(int) $row['day']] = $row;
            }
        }

        $out = [];
        foreach (range(0, 6) as $d) {
            $r = $byDay[$d] ?? [];
            $on = (bool) ($r['on'] ?? false);
            $out[] = [
                'day'        => $d,
                'on'         => $on,
                'from'       => self::time($r['from'] ?? null) ?? '09:00',
                'to'         => self::time($r['to'] ?? null) ?? '17:00',
                'break_from' => self::time($r['break_from'] ?? null),
                'break_to'   => self::time($r['break_to'] ?? null),
            ];
        }

        return $out;
    }

    /**
     * What is wrong with a week, as [dayIndex => reason]. Empty when it is fine.
     * Reasons: end_before_start, break_incomplete, break_backwards, break_outside.
     */
    public static function problems(array $week): array
    {
        $found = [];

        foreach (self::normalize($week) as $i => $day) {
            if (! $day['on']) {
                continue;
            }

            $from = self::minutes($day['from']);
            $to   = self::minutes($day['to']);

            if ($to <= $from) {
                $found[$i] = 'end_before_start';
                continue;
            }

            $hasFrom = $day['break_from'] !== null;
            $hasTo   = $day['break_to'] !== null;

            if ($hasFrom xor $hasTo) {
                $found[$i] = 'break_incomplete';
            } elseif ($hasFrom && $hasTo) {
                $bf = self::minutes($day['break_from']);
                $bt = self::minutes($day['break_to']);

                if ($bt <= $bf) {
                    $found[$i] = 'break_backwards';
                } elseif ($bf < $from || $bt > $to) {
                    $found[$i] = 'break_outside';
                }
            }
        }

        return $found;
    }

    /** The working stretches of one day, break taken out: [["09:00","13:00"],["14:00","17:00"]]. */
    public static function windows(array $day): array
    {
        if (empty($day['on'])) {
            return [];
        }

        $from = self::minutes($day['from']);
        $to   = self::minutes($day['to']);

        if ($to <= $from) {
            return [];
        }

        if (empty($day['break_from']) || empty($day['break_to'])) {
            return [[self::clock($from), self::clock($to)]];
        }

        $bf = self::minutes($day['break_from']);
        $bt = self::minutes($day['break_to']);

        $windows = [];
        if ($bf > $from) {
            $windows[] = [self::clock($from), self::clock(min($bf, $to))];
        }
        if ($bt < $to) {
            $windows[] = [self::clock(max($bt, $from)), self::clock($to)];
        }

        return $windows;
    }

    /** Every bookable start time of one day, e.g. ["09:00","09:20", …]. */
    public static function slots(array $day, int $slotMinutes): array
    {
        if ($slotMinutes < 5) {
            return [];
        }

        $slots = [];
        foreach (self::windows($day) as [$from, $to]) {
            for ($t = self::minutes($from); $t + $slotMinutes <= self::minutes($to); $t += $slotMinutes) {
                $slots[] = self::clock($t);
            }
        }

        return $slots;
    }

    /** "09:30" → 570. */
    public static function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time)) + [0, 0];

        return $h * 60 + $m;
    }

    /** 570 → "09:30". */
    public static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** "9:5", "09:05:00" or "09:05" → "09:05"; anything else → null. */
    private static function time(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d{1,2}):(\d{1,2})(?::\d{2})?$/', trim($value), $m)) {
            return null;
        }

        return ((int) $m[1] <= 23 && (int) $m[2] <= 59) ? sprintf('%02d:%02d', $m[1], $m[2]) : null;
    }
}
