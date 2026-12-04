<?php

declare(strict_types=1);

/**
 * -------------------------------------------------------------------------
 * ChangeGuard plugin for GLPI 11 & 12
 * Copyright (C) 2026 0xNath
 * License: GPL-3.0-or-later
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Changeguard;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Entity-scoped & recurring change freeze window evaluator.
 *
 * Supports:
 * - Enforcement modes: 'warn' | 'block'
 * - Presets: 'payroll' | 'fiscal_close' | 'peak_retail' | 'custom'
 * - Recurrence types:
 *     - 'once'                 : explicit start_at .. end_at
 *     - 'daily'                : every day between start_time .. end_time (supports overnight)
 *     - 'weekly'               : specific ISO weekdays (1=Mon..7=Sun) + start_time .. end_time
 *     - 'monthly_day'          : day range within every month (e.g. payroll 25..28)
 *     - 'monthly_nth_weekday'  : Nth weekday of month (e.g. last Friday)
 *     - 'yearly_range'         : recurring MM-DD .. MM-DD (supports year wrap, e.g. 12-15..01-05)
 * - Entity scoping with recursive ancestor inheritance.
 */
final class FreezeWindow
{
    public const ENFORCEMENT_WARN = 'warn';
    public const ENFORCEMENT_BLOCK = 'block';

    public const PRESET_PAYROLL = 'payroll';
    public const PRESET_FISCAL_CLOSE = 'fiscal_close';
    public const PRESET_PEAK_RETAIL = 'peak_retail';
    public const PRESET_CUSTOM = 'custom';

    public const RECURRENCE_ONCE = 'once';
    public const RECURRENCE_DAILY = 'daily';
    public const RECURRENCE_WEEKLY = 'weekly';
    public const RECURRENCE_MONTHLY_DAY = 'monthly_day';
    public const RECURRENCE_MONTHLY_NTH_WEEKDAY = 'monthly_nth_weekday';
    public const RECURRENCE_YEARLY_RANGE = 'yearly_range';

    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly int $entitiesId,
        public readonly bool $isRecursive,
        public readonly string $enforcement = self::ENFORCEMENT_WARN,
        public readonly string $preset = self::PRESET_CUSTOM,
        public readonly string $recurrence = self::RECURRENCE_ONCE,
        public readonly ?string $startAt = null,
        public readonly ?string $endAt = null,
        /** @var array<string, mixed> */
        public readonly array $recurrenceRule = [],
        public readonly string $timezone = 'UTC',
        public readonly bool $isActive = true,
        public readonly string $comment = '',
    ) {
    }

    /**
     * Build a FreezeWindow from a database row or associative array.
     *
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        $rule = $row['recurrence_rule'] ?? [];
        if (is_string($rule) && $rule !== '') {
            $decoded = json_decode($rule, true);
            $rule = is_array($decoded) ? $decoded : [];
        } elseif (!is_array($rule)) {
            $rule = [];
        }

        $enforcement = strtolower((string) ($row['enforcement'] ?? self::ENFORCEMENT_WARN));
        if (!in_array($enforcement, [self::ENFORCEMENT_WARN, self::ENFORCEMENT_BLOCK], true)) {
            $enforcement = self::ENFORCEMENT_WARN;
        }

        return new self(
            id: (int) ($row['id'] ?? 0),
            name: (string) ($row['name'] ?? 'Unnamed Freeze'),
            entitiesId: (int) ($row['entities_id'] ?? 0),
            isRecursive: (bool) ($row['is_recursive'] ?? true),
            enforcement: $enforcement,
            preset: (string) ($row['preset'] ?? self::PRESET_CUSTOM),
            recurrence: (string) ($row['recurrence'] ?? self::RECURRENCE_ONCE),
            startAt: isset($row['start_at']) && $row['start_at'] !== '' ? (string) $row['start_at'] : null,
            endAt: isset($row['end_at']) && $row['end_at'] !== '' ? (string) $row['end_at'] : null,
            recurrenceRule: $rule,
            timezone: (string) ($row['timezone'] ?? 'UTC') ?: 'UTC',
            isActive: array_key_exists('is_active', $row) ? (bool) $row['is_active'] : true,
            comment: (string) ($row['comment'] ?? ''),
        );
    }

    /**
     * Built-in freeze calendar presets ready to persist or evaluate.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function presets(): array
    {
        return [
            self::PRESET_PAYROLL => [
                'name'            => 'Monthly Payroll Freeze',
                'preset'          => self::PRESET_PAYROLL,
                'enforcement'     => self::ENFORCEMENT_BLOCK,
                'recurrence'      => self::RECURRENCE_MONTHLY_DAY,
                'recurrence_rule' => ['day_start' => 25, 'day_end' => 28, 'start_time' => '00:00', 'end_time' => '23:59'],
                'timezone'        => 'UTC',
            ],
            self::PRESET_FISCAL_CLOSE => [
                'name'            => 'Fiscal Year-End Close',
                'preset'          => self::PRESET_FISCAL_CLOSE,
                'enforcement'     => self::ENFORCEMENT_BLOCK,
                'recurrence'      => self::RECURRENCE_YEARLY_RANGE,
                'recurrence_rule' => ['start_md' => '12-20', 'end_md' => '01-05'],
                'timezone'        => 'UTC',
            ],
            self::PRESET_PEAK_RETAIL => [
                'name'            => 'Peak Retail / Black Friday Freeze',
                'preset'          => self::PRESET_PEAK_RETAIL,
                'enforcement'     => self::ENFORCEMENT_BLOCK,
                'recurrence'      => self::RECURRENCE_YEARLY_RANGE,
                'recurrence_rule' => ['start_md' => '11-20', 'end_md' => '12-02'],
                'timezone'        => 'UTC',
            ],
        ];
    }

    /**
     * Check whether this freeze window applies to a target entity given its ancestor chain.
     *
     * @param int        $targetEntityId
     * @param list<int>  $targetEntityAncestors Ancestor entity IDs (excluding or including targetEntityId).
     */
    public function appliesToEntity(int $targetEntityId, array $targetEntityAncestors = []): bool
    {
        if ($this->entitiesId === $targetEntityId) {
            return true;
        }

        if (!$this->isRecursive) {
            return false;
        }

        return in_array($this->entitiesId, $targetEntityAncestors, true);
    }

    /**
     * Check if a planned change window [changeStart, changeEnd] overlaps this freeze window.
     */
    public function overlaps(
        DateTimeImmutable $changeStart,
        DateTimeImmutable $changeEnd,
        int $targetEntityId,
        array $targetEntityAncestors = [],
    ): bool {
        if (!$this->isActive) {
            return false;
        }

        if (!$this->appliesToEntity($targetEntityId, $targetEntityAncestors)) {
            return false;
        }

        if ($changeEnd < $changeStart) {
            $changeEnd = $changeStart;
        }

        $tz = $this->resolveTimezone();
        $localStart = $changeStart->setTimezone($tz);
        $localEnd = $changeEnd->setTimezone($tz);

        return match ($this->recurrence) {
            self::RECURRENCE_ONCE => $this->overlapsOnce($localStart, $localEnd, $tz),
            self::RECURRENCE_DAILY => $this->overlapsDaily($localStart, $localEnd),
            self::RECURRENCE_WEEKLY => $this->overlapsWeekly($localStart, $localEnd),
            self::RECURRENCE_MONTHLY_DAY => $this->overlapsMonthlyDay($localStart, $localEnd),
            self::RECURRENCE_MONTHLY_NTH_WEEKDAY => $this->overlapsMonthlyNthWeekday($localStart, $localEnd),
            self::RECURRENCE_YEARLY_RANGE => $this->overlapsYearlyRange($localStart, $localEnd),
            default => false,
        };
    }

    /**
     * Evaluate a list of freeze windows against a planned change interval.
     *
     * @param list<self> $windows
     * @param list<int>  $entityAncestors
     * @return list<self>
     */
    public static function findMatching(
        array $windows,
        DateTimeImmutable $changeStart,
        DateTimeImmutable $changeEnd,
        int $targetEntityId,
        array $entityAncestors = [],
    ): array {
        $matches = [];
        foreach ($windows as $window) {
            if ($window->overlaps($changeStart, $changeEnd, $targetEntityId, $entityAncestors)) {
                $matches[] = $window;
            }
        }
        return $matches;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'              => $this->id,
            'name'            => $this->name,
            'entities_id'     => $this->entitiesId,
            'is_recursive'    => $this->isRecursive,
            'enforcement'     => $this->enforcement,
            'preset'          => $this->preset,
            'recurrence'      => $this->recurrence,
            'start_at'        => $this->startAt,
            'end_at'          => $this->endAt,
            'recurrence_rule' => $this->recurrenceRule,
            'timezone'        => $this->timezone,
            'is_active'       => $this->isActive,
            'comment'         => $this->comment,
        ];
    }

    private function resolveTimezone(): DateTimeZone
    {
        try {
            return new DateTimeZone($this->timezone);
        } catch (\Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    private function overlapsOnce(DateTimeImmutable $localStart, DateTimeImmutable $localEnd, DateTimeZone $tz): bool
    {
        if ($this->startAt === null || $this->endAt === null) {
            return false;
        }

        try {
            $freezeStart = new DateTimeImmutable($this->startAt, $tz);
            $freezeEnd = new DateTimeImmutable($this->endAt, $tz);
        } catch (\Throwable) {
            return false;
        }

        return $localStart <= $freezeEnd && $localEnd >= $freezeStart;
    }

    private function overlapsDaily(DateTimeImmutable $localStart, DateTimeImmutable $localEnd): bool
    {
        $startTime = (string) ($this->recurrenceRule['start_time'] ?? '00:00');
        $endTime = (string) ($this->recurrenceRule['end_time'] ?? '23:59');

        return $this->overlapsDayTimeWindow($localStart, $localEnd, $startTime, $endTime, static fn (DateTimeImmutable $day): bool => true);
    }

    private function overlapsWeekly(DateTimeImmutable $localStart, DateTimeImmutable $localEnd): bool
    {
        $days = $this->recurrenceRule['days'] ?? [];
        if (!is_array($days) || $days === []) {
            return false;
        }
        $allowedDays = array_map('intval', $days);
        $startTime = (string) ($this->recurrenceRule['start_time'] ?? '00:00');
        $endTime = (string) ($this->recurrenceRule['end_time'] ?? '23:59');

        return $this->overlapsDayTimeWindow(
            $localStart,
            $localEnd,
            $startTime,
            $endTime,
            static fn (DateTimeImmutable $day): bool => in_array((int) $day->format('N'), $allowedDays, true)
        );
    }

    private function overlapsMonthlyDay(DateTimeImmutable $localStart, DateTimeImmutable $localEnd): bool
    {
        $dayStart = max(1, min(31, (int) ($this->recurrenceRule['day_start'] ?? 1)));
        $dayEnd = max(1, min(31, (int) ($this->recurrenceRule['day_end'] ?? $dayStart)));
        $startTime = (string) ($this->recurrenceRule['start_time'] ?? '00:00');
        $endTime = (string) ($this->recurrenceRule['end_time'] ?? '23:59');

        return $this->overlapsDayTimeWindow(
            $localStart,
            $localEnd,
            $startTime,
            $endTime,
            static function (DateTimeImmutable $day) use ($dayStart, $dayEnd): bool {
                $dom = (int) $day->format('j');
                if ($dayStart <= $dayEnd) {
                    return $dom >= $dayStart && $dom <= $dayEnd;
                }
                // Month-wrap (e.g. 28..02)
                return $dom >= $dayStart || $dom <= $dayEnd;
            }
        );
    }

    private function overlapsMonthlyNthWeekday(DateTimeImmutable $localStart, DateTimeImmutable $localEnd): bool
    {
        $weekday = max(1, min(7, (int) ($this->recurrenceRule['weekday'] ?? 5)));
        $nth = (int) ($this->recurrenceRule['nth'] ?? -1); // -1 means last occurrence in month
        $startTime = (string) ($this->recurrenceRule['start_time'] ?? '00:00');
        $endTime = (string) ($this->recurrenceRule['end_time'] ?? '23:59');

        return $this->overlapsDayTimeWindow(
            $localStart,
            $localEnd,
            $startTime,
            $endTime,
            static function (DateTimeImmutable $day) use ($weekday, $nth): bool {
                if ((int) $day->format('N') !== $weekday) {
                    return false;
                }
                if ($nth < 0) {
                    $nextWeek = $day->modify('+7 days');
                    return $nextWeek->format('m') !== $day->format('m');
                }
                $occurrence = intdiv((int) $day->format('j') - 1, 7) + 1;
                return $occurrence === $nth;
            }
        );
    }

    private function overlapsYearlyRange(DateTimeImmutable $localStart, DateTimeImmutable $localEnd): bool
    {
        $startMd = (string) ($this->recurrenceRule['start_md'] ?? '');
        $endMd = (string) ($this->recurrenceRule['end_md'] ?? '');
        if (!preg_match('/^\d{2}-\d{2}$/', $startMd) || !preg_match('/^\d{2}-\d{2}$/', $endMd)) {
            return false;
        }

        $cursor = $localStart->setTime(0, 0, 0);
        $limit = $localEnd->setTime(0, 0, 0);
        $maxDays = 366;
        $steps = 0;

        while ($cursor <= $limit && $steps <= $maxDays) {
            $md = $cursor->format('m-d');
            if ($startMd <= $endMd) {
                if ($md >= $startMd && $md <= $endMd) {
                    return true;
                }
            } else {
                // Wraps across New Year (e.g. 12-20 .. 01-05)
                if ($md >= $startMd || $md <= $endMd) {
                    return true;
                }
            }
            $cursor = $cursor->modify('+1 day');
            $steps++;
        }

        return false;
    }

    /**
     * Evaluate daily/weekly/monthly time-of-day windows, supporting overnight ranges (e.g. 22:00..04:00).
     *
     * @param callable(DateTimeImmutable): bool $dayMatches
     */
    private function overlapsDayTimeWindow(
        DateTimeImmutable $localStart,
        DateTimeImmutable $localEnd,
        string $startTime,
        string $endTime,
        callable $dayMatches,
    ): bool {
        [$sh, $sm] = $this->parseTime($startTime);
        [$eh, $em] = $this->parseTime($endTime);
        $isOvernight = ($eh < $sh) || ($eh === $sh && $em < $sm);

        // Start one day earlier so an overnight window starting the previous day is caught.
        $cursor = $localStart->setTime(0, 0, 0)->modify('-1 day');
        $limit = $localEnd->setTime(0, 0, 0);
        $maxDays = 400;
        $steps = 0;

        while ($cursor <= $limit && $steps <= $maxDays) {
            if ($dayMatches($cursor)) {
                $winStart = $cursor->setTime($sh, $sm, 0);
                $winEnd = $isOvernight
                    ? $cursor->modify('+1 day')->setTime($eh, $em, 59)
                    : $cursor->setTime($eh, $em, 59);

                if ($localStart <= $winEnd && $localEnd >= $winStart) {
                    return true;
                }
            }
            $cursor = $cursor->modify('+1 day');
            $steps++;
        }

        return false;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseTime(string $hhmm): array
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($hhmm), $m)) {
            return [0, 0];
        }
        return [
            max(0, min(23, (int) $m[1])),
            max(0, min(59, (int) $m[2])),
        ];
    }
}
