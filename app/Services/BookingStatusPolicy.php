<?php

namespace App\Services;

final class BookingStatusPolicy
{
    private const BUCKETS = [
        'pending' => [
            'inquiry',
            'confirmed',
            'pending',
            'payment pending',
            'partial paid',
            'paid',
        ],

        'issued' => [
            'ticketed',
            'issued',
            'completed',
        ],

        'hold' => [
            'hold',
            'on hold',
        ],

        'cancelled' => [
            'cancelled',
            'canceled',
        ],
    ];

    public static function buckets(): array
    {
        return self::BUCKETS;
    }

    public static function forBucket(
        ?string $bucket
    ): array {
        $key = strtolower(
            trim(
                (string) $bucket
            )
        );

        return self::BUCKETS[$key]
            ?? [];
    }

    public static function normalize(
        ?string $status
    ): string {
        return strtolower(
            trim(
                (string) $status
            )
        );
    }

    public static function bucketForStatus(
        ?string $status
    ): ?string {
        $normalized =
            self::normalize(
                $status
            );

        foreach (
            self::BUCKETS
            as $bucket => $statuses
        ) {
            if (
                in_array(
                    $normalized,
                    $statuses,
                    true
                )
            ) {
                return $bucket;
            }
        }

        return null;
    }
}
