<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class WhatsappMessageOrdering
{
    private static array $columnCache = [];

    public static function canonicalExpression(?string $table = null): string
    {
        $prefix = $table ? rtrim($table, '.').'.' : '';
        $canonicalColumn = self::hasColumn('canonical_order_at')
            ? "WHEN {$prefix}canonical_order_at IS NOT NULL THEN {$prefix}canonical_order_at"
            : '';

        return "CASE
            {$canonicalColumn}
            WHEN {$prefix}direction = 'outbound_admin' THEN COALESCE({$prefix}sent_at, {$prefix}created_at)
            WHEN {$prefix}whatsapp_timestamp IS NOT NULL THEN {$prefix}whatsapp_timestamp
            ELSE COALESCE({$prefix}sent_at, {$prefix}created_at)
        END";
    }

    public static function historyExpression(?string $table = null): string
    {
        $prefix = $table ? rtrim($table, '.').'.' : '';
        $payload = "CAST({$prefix}payload AS CHAR)";

        return "(
            {$payload} LIKE '%\"source\":\"history\"%'
            OR {$payload} LIKE '%\"source\": \"history\"%'
            OR {$payload} LIKE '%\"source\":\"meta_history\"%'
            OR {$payload} LIKE '%\"source\": \"meta_history\"%'
            OR {$payload} LIKE '%history_context%'
            OR {$payload} LIKE '%_history_context%'
        )";
    }

    public static function applyAscending(Builder $query, ?string $table = null): Builder
    {
        $prefix = $table ? rtrim($table, '.').'.' : '';
        $query->orderByRaw(self::canonicalExpression($table).' ASC');

        if (self::hasColumn('canonical_order_sequence')) {
            $query->orderByRaw("{$prefix}canonical_order_sequence ASC");
        }

        return $query->orderBy("{$prefix}id");
    }

    public static function applyDescending(Builder $query, ?string $table = null): Builder
    {
        $prefix = $table ? rtrim($table, '.').'.' : '';
        $query->orderByRaw(self::canonicalExpression($table).' DESC');

        if (self::hasColumn('canonical_order_sequence')) {
            $query->orderByRaw("{$prefix}canonical_order_sequence DESC");
        }

        return $query->orderByDesc("{$prefix}id");
    }

    public static function at(object $message): ?Carbon
    {
        if (self::hasColumn('canonical_order_at') && ($message->canonical_order_at ?? null)) {
            return self::parseAsUtc($message->canonical_order_at, 'UTC');
        }

        return self::calculatedAt($message);
    }

    public static function basis(object $message): string
    {
        if (self::hasColumn('canonical_order_at') && ($message->canonical_order_at ?? null)) {
            return 'canonical_order_at';
        }

        return self::calculatedBasis($message);
    }

    public static function calculatedAt(object $message): ?Carbon
    {
        $basis = self::calculatedBasis($message);
        $value = match ($basis) {
            'whatsapp_timestamp' => $message->whatsapp_timestamp ?? null,
            'sent_at' => $message->sent_at ?? null,
            default => $message->created_at ?? null,
        };

        if (! $value) {
            return null;
        }

        return match ($basis) {
            'sent_at', 'created_at' => self::parseAsUtc($value, self::appTimezone()),
            default => self::parseAsUtc($value, 'UTC'),
        };
    }

    public static function calculatedBasis(object $message): string
    {
        $direction = (string) ($message->direction ?? '');

        if ($direction === 'outbound_admin') {
            return ($message->sent_at ?? null) ? 'sent_at' : 'created_at';
        }

        return ($message->whatsapp_timestamp ?? null) ? 'whatsapp_timestamp' : 'created_at';
    }

    public static function expectedUtcAt(object $message): ?Carbon
    {
        return self::calculatedAt($message);
    }

    public static function timezoneBasis(object $message): string
    {
        $basis = self::calculatedBasis($message);

        return in_array($basis, ['sent_at', 'created_at'], true)
            ? self::appTimezone().' -> UTC'
            : 'UTC';
    }

    private static function parseAsUtc(mixed $value, string $timezone): ?Carbon
    {
        if ($value instanceof Carbon) {
            $value = $value->format('Y-m-d H:i:s');
        }

        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        if (preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/', $text) === 1) {
            return Carbon::parse($text)->utc();
        }

        return Carbon::parse($text, $timezone)->utc();
    }

    private static function appTimezone(): string
    {
        return (string) (config('app.timezone') ?: 'UTC');
    }

    private static function hasColumn(string $column): bool
    {
        if (array_key_exists($column, self::$columnCache)) {
            return self::$columnCache[$column];
        }

        try {
            return self::$columnCache[$column] = Schema::hasColumn('whatsapp_messages', $column);
        } catch (\Throwable) {
            return self::$columnCache[$column] = false;
        }
    }

    public static function isHistory(object $message): bool
    {
        $payload = $message->payload ?? [];
        if (is_string($payload)) {
            $payload = json_decode($payload, true) ?: [];
        }

        $source = strtolower((string) data_get($payload, 'source', ''));

        return in_array($source, ['history', 'meta_history', 'official_history', 'history_import'], true)
            || data_get($payload, 'history_context') !== null
            || data_get($payload, '_history_context') !== null
            || data_get($payload, 'message.history_context') !== null
            || data_get($payload, 'message._history_context') !== null;
    }
}
