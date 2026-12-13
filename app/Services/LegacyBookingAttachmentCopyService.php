<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class LegacyBookingAttachmentCopyService
{
    public function copyToBooking(
        string $legacyNo,
        int $bookingId,
        ?int $uploadedBy = null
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

        foreach ([
            'bookings',
            'booking_files',
            'customer_documents',
            'legacy_panel_import_map',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException(
                    "Required table missing: {$table}"
                );
            }
        }

        $booking = DB::table('bookings')
            ->where('id', $bookingId)
            ->first([
                'id',
                'customer_id',
                'created_by_user_id',
            ]);

        if (! $booking) {
            throw new RuntimeException(
                "Destination booking {$bookingId} not found."
            );
        }

        $documents = DB::table(
            'legacy_panel_import_map as m'
        )
            ->join(
                'customer_documents as d',
                'd.id',
                '=',
                'm.local_id'
            )
            ->where(
                'm.entity',
                'booking_document'
            )
            ->where(
                'm.legacy_id',
                'like',
                $legacyNo.'|%'
            )
            ->select([
                'd.id',
                'd.file_path',
                'd.original_name',
                'd.mime_type',
                'd.size',
            ])
            ->orderBy('d.id')
            ->get();

        $result = [
            'legacy_no' => $legacyNo,
            'booking_id' => $bookingId,
            'total' => $documents->count(),
            'copied' => 0,
            'existing' => 0,
            'missing' => 0,
            'created_paths' => [],
        ];

        $disk = Storage::disk('local');

        $targetDirectory =
            'booking-files/'
            .$bookingId
            .'/legacy';

        $disk->makeDirectory(
            $targetDirectory
        );

        foreach ($documents as $document) {
            $sourcePath =
                (string) (
                    $document->file_path
                    ?? ''
                );

            if (
                $sourcePath === ''
                || ! $disk->exists(
                    $sourcePath
                )
            ) {
                $result['missing']++;

                continue;
            }

            $originalName =
                trim(
                    (string) (
                        $document->original_name
                        ?: basename(
                            $sourcePath
                        )
                    )
                );

            if ($originalName === '') {
                $originalName =
                    'legacy-document-'
                    .$document->id;
            }

            $extension =
                strtolower(
                    pathinfo(
                        $originalName,
                        PATHINFO_EXTENSION
                    )
                );

            $extension =
                preg_match(
                    '/^[a-z0-9]{1,10}$/',
                    $extension
                )
                    ? '.'.$extension
                    : '';

            $targetPath =
                $targetDirectory
                .'/legacy-'
                .$legacyNo
                .'-document-'
                .$document->id
                .$extension;

            $marker =
                'LEGACY_ATTACHMENT_SOURCE:'
                .$legacyNo
                .':'
                .$document->id;

            $existing =
                DB::table(
                    'booking_files'
                )
                    ->where(
                        'booking_id',
                        $bookingId
                    )
                    ->where(
                        function ($query) use (
                            $targetPath,
                            $marker
                        ): void {
                            $query
                                ->where(
                                    'file_path',
                                    $targetPath
                                )
                                ->orWhere(
                                    'notes',
                                    'like',
                                    '%'.$marker.'%'
                                );
                        }
                    )
                    ->first();

            if ($existing) {
                if (
                    ! $disk->exists(
                        (string) $existing->file_path
                    )
                ) {
                    $disk->copy(
                        $sourcePath,
                        (string) $existing->file_path
                    );
                }

                $result['existing']++;

                continue;
            }

            $createdPhysical = false;

            if (! $disk->exists($targetPath)) {
                if (
                    ! $disk->copy(
                        $sourcePath,
                        $targetPath
                    )
                ) {
                    throw new RuntimeException(
                        'Could not copy legacy attachment '
                        .$document->id
                        .' for booking '
                        .$bookingId
                        .'.'
                    );
                }

                $createdPhysical = true;
            }

            try {
                DB::table(
                    'booking_files'
                )->insert([
                    'booking_id' =>
                        $bookingId,

                    'customer_id' =>
                        $booking->customer_id,

                    'category' =>
                        'Legacy Attachment',

                    'title' =>
                        'Legacy attachment: '
                        .$originalName,

                    'notes' =>
                        'Copied from LEGACY-'
                        .$legacyNo
                        .'. '
                        .$marker,

                    'file_path' =>
                        $targetPath,

                    'original_name' =>
                        $originalName,

                    'mime_type' =>
                        $document->mime_type
                        ?: 'application/octet-stream',

                    'size' =>
                        (int) (
                            $document->size
                            ?: $disk->size(
                                $sourcePath
                            )
                        ),

                    'uploaded_by' =>
                        $uploadedBy
                        ?: (
                            $booking
                                ->created_by_user_id
                            ?? null
                        ),

                    'created_at' =>
                        now(),

                    'updated_at' =>
                        now(),
                ]);
            } catch (\Throwable $exception) {
                if ($createdPhysical) {
                    $disk->delete(
                        $targetPath
                    );
                }

                throw $exception;
            }

            $result['copied']++;
            $result['created_paths'][] =
                $targetPath;
        }

        return $result;
    }
}
