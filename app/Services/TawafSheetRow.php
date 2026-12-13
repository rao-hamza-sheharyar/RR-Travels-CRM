<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

final class TawafSheetRow
{
    public const HEADERS = [
        'Lead ID',
        'Received at (UTC)',
        'Brand',
        'Source',
        'Full name',
        'Phone',
        'Email',
        'Departure airport',
        'Travel month',
        'Travellers',
        'Stay preference',
        'Package',
        'Campaign ID',
        'Ad set ID',
        'Ad ID',
        'Meta lead ID',
        'Consent at (UTC)',
        'CRM lead ID',
        'Sync status',
        'Lead status',
        'Assigned to',
        'Notes',
    ];

    private static function utc(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return (new DateTimeImmutable(
            (string) $value,
            new DateTimeZone('UTC')
        ))->setTimezone(
            new DateTimeZone('UTC')
        )->format('Y-m-d\TH:i:s\Z');
    }

    public static function map(object $lead): array
    {
        $details = json_decode(
            $lead->details ?? '{}',
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (!is_array($details)) {
            throw new RuntimeException('Invalid details');
        }

        $source = match ($lead->source) {
            'website' => 'Website',
            'meta_ads' => 'Meta Ads',
            default => throw new RuntimeException(
                'Unsupported Tawaf source'
            ),
        };

        $notes = [];

        foreach ([
            'duration' => 'Duration',
            'room' => 'Room',
            'flexibility' => 'Flexibility',
            'priorities' => 'Priorities',
            'additional_notes' => 'Notes',
        ] as $key => $label) {
            if (!empty($details[$key])) {
                $notes[] = $label.': '.$details[$key];
            }
        }

        return [
            (string) $lead->reference,
            self::utc($lead->received_at),
            'Tawaf Tours',
            $source,
            (string) $lead->name,
            (string) $lead->phone,
            (string) ($lead->email ?? ''),
            (string) ($details['airport'] ?? ''),
            (string) ($details['month'] ?? ''),
            (string) ($details['travellers'] ?? ''),
            (string) ($details['stay'] ?? ''),
            (string) ($details['package'] ?? ''),
            (string) ($details['campaign_id'] ?? ''),
            (string) ($details['adset_id'] ?? ''),
            (string) ($details['ad_id'] ?? ''),
            (string) ($details['meta_lead_id'] ?? ''),
            self::utc($lead->consent_at ?? null),
            (string) $lead->id,
            'synced',
            (string) $lead->status,
            '',
            implode(' | ', $notes),
        ];
    }

    public static function rowNumber(int $id): int
    {
        if ($id < 1 || $id > 100000) {
            throw new RuntimeException(
                'CRM ID outside configured row capacity'
            );
        }

        return $id + 1;
    }

    public static function normalize(array $row): array
    {
        if (count($row) > 22) {
            throw new RuntimeException(
                'Unexpected row width'
            );
        }

        return array_pad($row, 22, '');
    }

    public static function decision(
        array $current,
        array $references,
        array $expected,
        int $targetRow
    ): string {
        $reference = $expected[0];

        foreach ($references as $index => $entry) {
            if (
                ($entry[0] ?? '') === $reference &&
                ($index + 2) !== $targetRow
            ) {
                throw new RuntimeException(
                    'Reference found in another row'
                );
            }
        }

        $current = self::normalize($current);

        if ($current === $expected) {
            return 'already_synced';
        }

        if ($current === array_fill(0, 22, '')) {
            return 'write';
        }

        throw new RuntimeException(
            'Target row occupied or modified'
        );
    }
}
