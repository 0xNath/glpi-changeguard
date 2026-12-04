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
 * RFC 5545 iCalendar (.ics) exporter for ChangeGuard freeze windows and scheduled CAB changes.
 *
 * Guarantees:
 * - Strict CRLF (\r\n) line endings
 * - RFC 5545 §3.1 75-octet UTF-8 safe line folding
 * - UTC timestamps (YYYYMMDDTHHMMSSZ)
 * - Deterministic UIDs for clean calendar subscription updates
 * - Risk-tier and enforcement CATEGORIES for color-coding in Outlook/Thunderbird/Google Calendar
 */
final class CalendarExporter
{
    public const CRLF = "\r\n";
    public const MAX_LINE_OCTETS = 75;

    public function __construct(
        private readonly string $uidDomain = 'glpi-changeguard.local',
        private readonly string $calendarName = 'GLPI ChangeGuard Calendar',
    ) {
    }

    /**
     * Export freeze windows and scheduled CAB changes as an RFC 5545 .ics string.
     *
     * @param list<FreezeWindow>         $freezeWindows
     * @param list<array<string, mixed>> $scheduledChanges
     */
    public function export(
        array $freezeWindows,
        array $scheduledChanges = [],
        ?DateTimeImmutable $rangeStart = null,
        ?DateTimeImmutable $rangeEnd = null,
        ?DateTimeImmutable $dtStamp = null,
    ): string {
        $utc = new DateTimeZone('UTC');
        $stamp = ($dtStamp ?? new DateTimeImmutable('now', $utc))->setTimezone($utc);
        $start = ($rangeStart ?? $stamp->setTime(0, 0, 0))->setTimezone($utc);
        $end = ($rangeEnd ?? $start->modify('+90 days'))->setTimezone($utc);

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//0xNath//GLPI ChangeGuard 0.2.0//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . self::escapeText($this->calendarName),
            'X-WR-TIMEZONE:UTC',
        ];

        foreach ($freezeWindows as $window) {
            if (!$window->isActive) {
                continue;
            }
            $occurrences = $this->expandFreezeWindow($window, $start, $end);
            foreach ($occurrences as $occ) {
                $lines = array_merge($lines, $this->buildFreezeEvent($window, $occ['start'], $occ['end'], $stamp));
            }
        }

        foreach ($scheduledChanges as $change) {
            $eventLines = $this->buildChangeEvent($change, $stamp);
            if ($eventLines !== []) {
                $lines = array_merge($lines, $eventLines);
            }
        }

        $lines[] = 'END:VCALENDAR';

        $folded = array_map(static fn (string $line): string => self::foldLine($line), $lines);
        return implode(self::CRLF, $folded) . self::CRLF;
    }

    /**
     * Fold a single iCalendar content line to at most 75 octets (RFC 5545 §3.1)
     * without splitting multi-byte UTF-8 sequences.
     */
    public static function foldLine(string $line): string
    {
        if (strlen($line) <= self::MAX_LINE_OCTETS) {
            return $line;
        }

        $chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars)) {
            return $line;
        }

        $chunks = [];
        $current = '';
        $limit = self::MAX_LINE_OCTETS;

        foreach ($chars as $char) {
            $charBytes = strlen($char);
            if ($current !== '' && (strlen($current) + $charBytes) > $limit) {
                $chunks[] = $current;
                $current = ' ' . $char;
                $limit = self::MAX_LINE_OCTETS;
            } else {
                $current .= $char;
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return implode(self::CRLF, $chunks);
    }

    /**
     * Escape RFC 5545 TEXT values (\, ;, ,, newlines).
     */
    public static function escapeText(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = str_replace('\\', '\\\\', $value);
        $value = str_replace(';', '\;', $value);
        $value = str_replace(',', '\,', $value);
        return str_replace("\n", '\n', $value);
    }

    /**
     * Format a DateTimeImmutable as UTC RFC 5545 timestamp (YYYYMMDDTHHMMSSZ).
     */
    public static function formatUtc(DateTimeImmutable $dt): string
    {
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }

    /**
     * @return list<string>
     */
    private function buildFreezeEvent(
        FreezeWindow $window,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        DateTimeImmutable $stamp,
    ): array {
        $startUtc = self::formatUtc($start);
        $endUtc = self::formatUtc($end);
        $uidSeed = sprintf('freeze:%d:%d:%s:%s', $window->id, $window->entitiesId, $startUtc, $window->name);
        $uid = sprintf(
            'changeguard-freeze-%d-%s@%s',
            $window->id,
            substr(hash('sha256', $uidSeed), 0, 12),
            $this->uidDomain
        );

        $enforcementTag = strtoupper($window->enforcement);
        $categories = ['CHANGEGUARD', 'FREEZE', 'FREEZE-' . $enforcementTag];
        if ($window->preset !== '' && $window->preset !== FreezeWindow::PRESET_CUSTOM) {
            $categories[] = strtoupper($window->preset);
        }

        $summary = sprintf('[FREEZE:%s] %s', $enforcementTag, $window->name);
        $descParts = [
            sprintf('Enforcement: %s', $enforcementTag),
            sprintf('Entity ID: %d (recursive: %s)', $window->entitiesId, $window->isRecursive ? 'yes' : 'no'),
            sprintf('Recurrence: %s', $window->recurrence),
        ];
        if ($window->comment !== '') {
            $descParts[] = 'Notes: ' . $window->comment;
        }

        return [
            'BEGIN:VEVENT',
            'UID:' . $uid,
            'DTSTAMP:' . self::formatUtc($stamp),
            'DTSTART:' . $startUtc,
            'DTEND:' . $endUtc,
            'SUMMARY:' . self::escapeText($summary),
            'DESCRIPTION:' . self::escapeText(implode("\n", $descParts)),
            'CATEGORIES:' . implode(',', $categories),
            'STATUS:CONFIRMED',
            'TRANSP:' . ($window->enforcement === FreezeWindow::ENFORCEMENT_BLOCK ? 'OPAQUE' : 'TRANSPARENT'),
            'END:VEVENT',
        ];
    }

    /**
     * @param array<string, mixed> $change
     * @return list<string>
     */
    private function buildChangeEvent(array $change, DateTimeImmutable $stamp): array
    {
        $start = $this->parseDate($change['start_at'] ?? null);
        if ($start === null) {
            return [];
        }
        $end = $this->parseDate($change['end_at'] ?? null) ?? $start->modify('+1 hour');
        if ($end <= $start) {
            $end = $start->modify('+30 minutes');
        }

        $id = (int) ($change['id'] ?? 0);
        $name = trim((string) ($change['name'] ?? 'Untitled Change')) ?: 'Untitled Change';
        $tier = strtolower(trim((string) ($change['risk_tier'] ?? $change['tier'] ?? 'low')));
        if (!in_array($tier, ['low', 'medium', 'high', 'critical'], true)) {
            $tier = 'low';
        }
        $score = isset($change['risk_score']) ? (int) $change['risk_score'] : (isset($change['score']) ? (int) $change['score'] : null);
        $approval = (string) ($change['approval_level'] ?? 'standard');
        $freezeStatus = (string) ($change['freeze_status'] ?? 'clear');

        $uid = $id > 0
            ? sprintf('changeguard-change-%d@%s', $id, $this->uidDomain)
            : sprintf(
                'changeguard-change-adhoc-%s@%s',
                substr(hash('sha256', $name . '|' . self::formatUtc($start)), 0, 12),
                $this->uidDomain
            );

        $tierUpper = strtoupper($tier);
        $summary = $id > 0
            ? sprintf('[CHG #%d | %s] %s', $id, $tierUpper, $name)
            : sprintf('[CHG | %s] %s', $tierUpper, $name);

        $descParts = [
            sprintf('Risk Tier: %s%s', $tierUpper, $score !== null ? " ({$score}/100)" : ''),
            sprintf('Approval Level: %s', $approval),
            sprintf('Freeze Status: %s', strtoupper($freezeStatus)),
        ];
        if (isset($change['rollback_readiness'])) {
            $descParts[] = sprintf('Rollback Readiness: %d/100', (int) $change['rollback_readiness']);
        }

        $categories = ['CHANGEGUARD', 'CHANGE', 'RISK-' . $tierUpper];

        return [
            'BEGIN:VEVENT',
            'UID:' . $uid,
            'DTSTAMP:' . self::formatUtc($stamp),
            'DTSTART:' . self::formatUtc($start),
            'DTEND:' . self::formatUtc($end),
            'SUMMARY:' . self::escapeText($summary),
            'DESCRIPTION:' . self::escapeText(implode("\n", $descParts)),
            'CATEGORIES:' . implode(',', $categories),
            'STATUS:CONFIRMED',
            'TRANSP:OPAQUE',
            'END:VEVENT',
        ];
    }

    /**
     * Expand a FreezeWindow into concrete [start, end] intervals within [rangeStart, rangeEnd].
     *
     * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable}>
     */
    private function expandFreezeWindow(
        FreezeWindow $window,
        DateTimeImmutable $rangeStart,
        DateTimeImmutable $rangeEnd,
    ): array {
        $tz = $this->resolveTimezone($window->timezone);
        $localStart = $rangeStart->setTimezone($tz);
        $localEnd = $rangeEnd->setTimezone($tz);

        return match ($window->recurrence) {
            FreezeWindow::RECURRENCE_ONCE => $this->expandOnce($window, $localStart, $localEnd, $tz),
            FreezeWindow::RECURRENCE_DAILY => $this->expandDayMatched(
                $window,
                $localStart,
                $localEnd,
                static fn (DateTimeImmutable $d): bool => true
            ),
            FreezeWindow::RECURRENCE_WEEKLY => $this->expandWeekly($window, $localStart, $localEnd),
            FreezeWindow::RECURRENCE_MONTHLY_DAY => $this->expandMonthlyDay($window, $localStart, $localEnd),
            FreezeWindow::RECURRENCE_MONTHLY_NTH_WEEKDAY => $this->expandMonthlyNthWeekday($window, $localStart, $localEnd),
            FreezeWindow::RECURRENCE_YEARLY_RANGE => $this->expandYearlyRange($window, $localStart, $localEnd),
            default => [],
        };
    }

    /**
     * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable}>
     */
    private function expandOnce(
        FreezeWindow $window,
        DateTimeImmutable $localStart,
        DateTimeImmutable $localEnd,
        DateTimeZone $tz,
    ): array {
        if ($window->startAt === null || $window->endAt === null) {
            return [];
        }
        try {
            $s = new DateTimeImmutable($window->startAt, $tz);
            $e = new DateTimeImmutable($window->endAt, $tz);
        } catch (\Throwable) {
            return [];
        }
        if ($e < $localStart || $s > $localEnd) {
            return [];
        }
        return [['start' => $s, 'end' => $e]];
    }

    /**
     * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable}>
     */
    private function expandWeekly(FreezeWindow $window, DateTimeImmutable $localStart, DateTimeImmutable $localEnd): array
    {
        $days = $window->recurrenceRule['days'] ?? [];
        if (!is_array($days) || $days === []) {
            return [];
        }
        $allowed = array_map('intval', $days);
        return $this->expandDayMatched(
            $window,
            $localStart,
            $localEnd,
            static fn (DateTimeImmutable $d): bool => in_array((int) $d->format('N'), $allowed, true)
        );
    }

    /**
     * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable}>
     */
    private function expandMonthlyDay(FreezeWindow $window, DateTimeImmutable $localStart, DateTimeImmutable $localEnd): array
    {
        $dayStart = max(1, min(31, (int) ($window->recurrenceRule['day_start'] ?? 1)));
        $dayEnd = max(1, min(31, (int) ($window->recurrenceRule['day_end'] ?? $dayStart)));
        return $this->expandDayMatched(
            $window,
            $localStart,
            $localEnd,
            static function (DateTimeImmutable $d) use ($dayStart, $dayEnd): bool {
                $dom = (int) $d->format('j');
                return $dayStart <= $dayEnd
                    ? ($dom >= $dayStart && $dom <= $dayEnd)
                    : ($dom >= $dayStart || $dom <= $dayEnd);
            }
        );
    }

    /**
     * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable}>
     */
    private function expandMonthlyNthWeekday(FreezeWindow $window, DateTimeImmutable $localStart, DateTimeImmutable $localEnd): array
    {
        $weekday = max(1, min(7, (int) ($window->recurrenceRule['weekday'] ?? 5)));
        $nth = (int) ($window->recurrenceRule['nth'] ?? -1);
        return $this->expandDayMatched(
            $window,
            $localStart,
            $localEnd,
            static function (DateTimeImmutable $d) use ($weekday, $nth): bool {
                if ((int) $d->format('N') !== $weekday) {
                    return false;
                }
                if ($nth < 0) {
                    return $d->modify('+7 days')->format('m') !== $d->format('m');
                }
                return (intdiv((int) $d->format('j') - 1, 7) + 1) === $nth;
            }
        );
    }

    /**
     * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable}>
     */
    private function expandYearlyRange(FreezeWindow $window, DateTimeImmutable $localStart, DateTimeImmutable $localEnd): array
    {
        $startMd = (string) ($window->recurrenceRule['start_md'] ?? '');
        $endMd = (string) ($window->recurrenceRule['end_md'] ?? '');
        if (!preg_match('/^\d{2}-\d{2}$/', $startMd) || !preg_match('/^\d{2}-\d{2}$/', $endMd)) {
            return [];
        }

        $tz = $localStart->getTimezone();
        $startYear = (int) $localStart->format('Y') - 1;
        $endYear = (int) $localEnd->format('Y') + 1;
        $occurrences = [];

        for ($year = $startYear; $year <= $endYear; $year++) {
            $sStr = sprintf('%04d-%s 00:00:00', $year, $startMd);
            $eYear = ($startMd <= $endMd) ? $year : $year + 1;
            $eStr = sprintf('%04d-%s 23:59:59', $eYear, $endMd);

            try {
                $s = new DateTimeImmutable($sStr, $tz);
                $e = new DateTimeImmutable($eStr, $tz);
            } catch (\Throwable) {
                continue;
            }

            if ($e >= $localStart && $s <= $localEnd) {
                $occurrences[] = ['start' => $s, 'end' => $e];
            }
        }

        return $occurrences;
    }

    /**
     * @param callable(DateTimeImmutable): bool $dayMatches
     * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable}>
     */
    private function expandDayMatched(
        FreezeWindow $window,
        DateTimeImmutable $localStart,
        DateTimeImmutable $localEnd,
        callable $dayMatches,
    ): array {
        [$sh, $sm] = $this->parseTime((string) ($window->recurrenceRule['start_time'] ?? '00:00'));
        [$eh, $em] = $this->parseTime((string) ($window->recurrenceRule['end_time'] ?? '23:59'));
        $isOvernight = ($eh < $sh) || ($eh === $sh && $em < $sm);

        $cursor = $localStart->setTime(0, 0, 0);
        $limit = $localEnd->setTime(0, 0, 0);
        $occurrences = [];
        $maxDays = 366;
        $steps = 0;

        while ($cursor <= $limit && $steps <= $maxDays) {
            if ($dayMatches($cursor)) {
                $s = $cursor->setTime($sh, $sm, 0);
                $e = $isOvernight
                    ? $cursor->modify('+1 day')->setTime($eh, $em, 59)
                    : $cursor->setTime($eh, $em, 59);
                if ($e >= $localStart && $s <= $localEnd) {
                    $occurrences[] = ['start' => $s, 'end' => $e];
                }
            }
            $cursor = $cursor->modify('+1 day');
            $steps++;
        }

        return $occurrences;
    }

    private function resolveTimezone(string $tzName): DateTimeZone
    {
        try {
            return new DateTimeZone($tzName ?: 'UTC');
        } catch (\Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    private function parseDate(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }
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
