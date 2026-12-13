<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class LegacyBookingNoteCopyService
{
    // LEGACY_DUPLICATE_EXACT_NOTE_V3_20260918
    public function copyToBooking(
        string $legacyNo,
        int $bookingId
    ): array {
        $legacyNo = preg_replace(
            '/[^0-9]/',
            '',
            $legacyNo
        ) ?: '';

        if ($legacyNo === '') {
            throw new RuntimeException(
                'Legacy booking number is invalid.'
            );
        }

        if (
            ! Schema::hasTable('bookings')
            || ! Schema::hasColumn(
                'bookings',
                'booking_note'
            )
        ) {
            throw new RuntimeException(
                'Booking note field is unavailable.'
            );
        }

        $source = DB::table('bookings')
            ->where(
                'booking_no',
                'LEGACY-'.$legacyNo
            )
            ->first();

        $target = DB::table('bookings')
            ->where('id', $bookingId)
            ->first();

        if (! $source || ! $target) {
            throw new RuntimeException(
                'Legacy or destination booking was not found.'
            );
        }

        $cipher = app(
            PersonalDataCipher::class
        );

        $sourceData = (array)
            $cipher->decryptRecursive(
                (array) $source
            );

        $targetData = (array)
            $cipher->decryptRecursive(
                (array) $target
            );

        $sourceNote = $this->normalize(
            $sourceData['booking_note']
            ?? ''
        );

        $targetNote = $this->normalize(
            $targetData['booking_note']
            ?? ''
        );

        if ($targetNote === $sourceNote) {
            return [
                'changed' => false,
                'exact' => true,
                'legacy_no' => $legacyNo,
                'booking_id' => $bookingId,
            ];
        }

        if (
            $targetNote !== ''
            && ! $this->isGeneratedDuplicateNote(
                $targetNote,
                $sourceNote,
                $legacyNo
            )
        ) {
            throw new RuntimeException(
                "RR booking {$bookingId} contains non-generated note edits; exact sync was not applied."
            );
        }

        DB::table('bookings')
            ->where('id', $bookingId)
            ->update([
                'booking_note' =>
                    $sourceNote !== ''
                        ? $sourceNote
                        : null,
            ]);

        return [
            'changed' => true,
            'exact' => true,
            'legacy_no' => $legacyNo,
            'booking_id' => $bookingId,
        ];
    }

    private function isGeneratedDuplicateNote(
        string $target,
        string $source,
        string $legacyNo
    ): bool {
        if ($target === '') {
            return true;
        }

        $escaped =
            preg_quote(
                $legacyNo,
                '/'
            );

        $pattern =
            '/\n\nDuplicated from LEGACY-'
            .$escaped
            .' on [^\n]+ by [^\n]+\.\s*'
            .'\n\nLegacy Booking Reference: LEGACY-'
            .$escaped
            .'\s*\z/u';

        $stripped = preg_replace(
            $pattern,
            '',
            $target,
            1,
            $count
        );

        return $count === 1
            && $this->normalize($stripped)
                === $source;
    }

    private function normalize(mixed $value): string
    {
        $text = (string) ($value ?? '');

        $text = str_replace(
            ["\r\n", "\r"],
            "\n",
            $text
        );

        return trim($text);
    }
}
