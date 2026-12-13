<?php

namespace App\Services;

use Illuminate\Support\Carbon;

class LeadSourceDateResolver
{
    private const MIN_LEAD_DATE = '2020-01-01 00:00:00';
    private const MAX_LEAD_DATE = '2035-12-31 23:59:59';

    public const DATE_KEYS = [
        'created_time',
        'created at',
        'created_at',
        'date',
        'lead date',
        'lead_date',
        'inquiry_assigned_date',
        'inquiry assigned date',
        'timestamp',
        'submitted_at',
        'submitted at',
        'source_date',
        'lead_received_at',
        'first_inquiry_at',
        'meta_created_time',
        'facebook_created_time',
    ];

    public function fromRow(array $row): ?Carbon
    {
        $normalized = [];
        foreach ($row as $key => $value) {
            $normalized[$this->normalizeKey((string) $key)] = $value;
        }

        foreach (self::DATE_KEYS as $key) {
            $value = $normalized[$this->normalizeKey($key)] ?? null;
            $date = $this->parse($value);
            if ($date) {
                return $date;
            }
        }

        $datePart = $normalized['date'] ?? $normalized['lead_date'] ?? null;
        $timePart = $normalized['time'] ?? null;
        if ($datePart && $timePart && ! str_contains((string) $datePart, ':')) {
            return $this->parse(trim((string) $datePart).' '.trim((string) $timePart));
        }

        return null;
    }

    public function parse(mixed $value): ?Carbon
    {
        $text = trim((string) $value);
        if ($value === null || $text === '') {
            return null;
        }

        if (preg_match('/^\d{1,2}:\d{2}(?::\d{2})?\s*(?:am|pm)?$/i', $text)) {
            return null;
        }

        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{2}|\d{4})(?:\s+(.+))?$/', $text, $matches)) {
            return $this->parseSlashDate($matches);
        }

        if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{1,4}/', $text)) {
            return null;
        }

        if (is_numeric($value)) {
            $numeric = (float) $value;
            if ($numeric > 1000000000) {
                return $this->withinAllowedLeadDate(Carbon::createFromTimestamp((int) $numeric));
            }

            if ($numeric > 25569) {
                return $this->withinAllowedLeadDate(Carbon::create(1899, 12, 30)->addDays((int) floor($numeric))->addSeconds((int) round(($numeric - floor($numeric)) * 86400)));
            }
        }

        try {
            return $this->withinAllowedLeadDate(Carbon::parse($text));
        } catch (\Throwable) {
            return null;
        }
    }

    public function isAllowedLeadDate(?Carbon $date): bool
    {
        return $date !== null && $this->withinAllowedLeadDate($date) !== null;
    }

    private function parseSlashDate(array $matches): ?Carbon
    {
        $day = (int) $matches[1];
        $month = (int) $matches[2];
        $yearText = (string) $matches[3];
        $year = (int) $yearText;
        if (strlen($yearText) === 2) {
            $year += 2000;
        }

        if ($year < 2020 || $year > 2035 || ! checkdate($month, $day, $year)) {
            return null;
        }

        $date = Carbon::create($year, $month, $day)->startOfDay();
        if (! empty($matches[4])) {
            $time = $this->parseTime((string) $matches[4]);
            if (! $time) {
                return null;
            }
            $date->setTime($time->hour, $time->minute, $time->second);
        }

        return $this->withinAllowedLeadDate($date);
    }

    private function parseTime(string $value): ?Carbon
    {
        $text = trim($value);
        if ($text === '') {
            return Carbon::create(2000, 1, 1)->startOfDay();
        }

        if (! preg_match('/^\d{1,2}:\d{2}(?::\d{2})?\s*(?:am|pm)?$/i', $text)) {
            return null;
        }

        try {
            return Carbon::parse($text);
        } catch (\Throwable) {
            return null;
        }
    }

    private function withinAllowedLeadDate(Carbon $date): ?Carbon
    {
        $min = Carbon::parse(self::MIN_LEAD_DATE);
        $max = Carbon::parse(self::MAX_LEAD_DATE);

        return $date->betweenIncluded($min, $max) ? $date : null;
    }

    private function normalizeKey(string $key): string
    {
        return trim(preg_replace('/_+/', '_', strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', trim($key)))), '_');
    }
}
