<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

// BOOKING_JOURNAL_PAYMENT_METHOD_SYNC_V1_20260819
class BookingJournalPaymentSyncService
{
    private const REFERENCE_PREFIX = 'JOURNAL:';

    public function hasLinkedPayment(
        int $entryId
    ): bool {
        $entryNo = DB::table(
            'finance_journal_entries'
        )
            ->where(
                'id',
                $entryId
            )
            ->value(
                'entry_no'
            );

        if (
            ! is_string($entryNo)
            || $entryNo === ''
        ) {
            return false;
        }

        return DB::table(
            'booking_payment_rows'
        )
            ->where(
                'payment_reference',
                $this->syncKey($entryNo)
            )
            ->exists();
    }

    public function sync(
        int $entryId
    ): array {
        $entry = DB::table(
            'finance_journal_entries'
        )
            ->where(
                'id',
                $entryId
            )
            ->first();

        if (! $entry) {
            throw new RuntimeException(
                'Journal entry not found for payment sync.'
            );
        }

        $syncKey = $this->syncKey(
            (string) $entry->entry_no
        );

        $existing = DB::table(
            'booking_payment_rows'
        )
            ->where(
                'payment_reference',
                $syncKey
            )
            ->first();

        $lines = DB::table(
            'finance_journal_lines as line'
        )
            ->join(
                'finance_transaction_heads as head',
                'head.id',
                '=',
                'line.transaction_head_id'
            )
            ->where(
                'line.journal_entry_id',
                $entryId
            )
            ->orderBy(
                'line.line_no'
            )
            ->get([
                'line.side',
                'line.amount',
                'line.booking_id',
                'line.transaction_head_id',
                'head.name as head_name',
                'head.account_type',
            ]);

        $bookingIds = collect([
            $entry->booking_id,
        ])
            ->merge(
                $lines->pluck(
                    'booking_id'
                )
            )
            ->filter(
                fn ($id): bool =>
                    (int) $id > 0
            )
            ->map(
                fn ($id): int =>
                    (int) $id
            )
            ->unique()
            ->values();

        $debits = $lines
            ->filter(
                fn (object $line): bool =>
                    strtolower(
                        (string) $line->side
                    ) === 'debit'
            )
            ->values();

        $credits = $lines
            ->filter(
                fn (object $line): bool =>
                    strtolower(
                        (string) $line->side
                    ) === 'credit'
            )
            ->values();

        $debit =
            $debits->first();

        $credit =
            $credits->first();

        $amount =
            $debit
                ? round(
                    (float) $debit->amount,
                    2
                )
                : 0.0;

        $creditAmount =
            $credit
                ? round(
                    (float) $credit->amount,
                    2
                )
                : 0.0;

        $eligible =
            strtolower(
                (string) $entry->status
            ) === 'approved'
            && $bookingIds->count() === 1
            && $debits->count() === 1
            && $credits->count() === 1
            && $debit
            && $credit
            && $amount > 0
            && abs(
                $amount - $creditAmount
            ) < 0.005
            && strtolower(
                trim(
                    (string) $credit->head_name
                )
            ) === 'customer'
            && $this->isReceiptHead(
                $debit
            );

        if (! $eligible) {
            $oldBookingId =
                $existing
                    ? (int) $existing->booking_id
                    : null;

            if ($existing) {
                DB::table(
                    'booking_payment_rows'
                )
                    ->where(
                        'id',
                        $existing->id
                    )
                    ->delete();
            }

            if ($oldBookingId) {
                $this->refreshBooking(
                    $oldBookingId
                );
            }

            return [
                'synced' => false,
                'removed' => (bool) $existing,
                'reason' =>
                    'Entry is not an approved single Bank/Cash/Card-to-Customer booking receipt.',
            ];
        }

        $bookingId =
            (int) $bookingIds->first();

        // LEGACY_DUPLICATE_MANUAL_PAYMENT_ONLY_V4
        // Legacy -> RR duplicated bookings accept live payments
        // only when Finance Team adds them manually.
        $isLegacyDuplicate =
            Schema::hasTable(
                'legacy_panel_import_map'
            )
            && DB::table(
                'legacy_panel_import_map'
            )
                ->where(
                    'entity',
                    'booking_duplicate'
                )
                ->where(
                    'local_id',
                    $bookingId
                )
                ->exists();

        if ($isLegacyDuplicate) {
            return [
                'synced' => false,
                'removed' => false,
                'reason' =>
                    'Legacy duplicate payment is manual-only. Finance Team must add the live payment manually.',
            ];
        }

        $bookingExists = DB::table(
            'bookings'
        )
            ->where(
                'id',
                $bookingId
            )
            ->exists();

        if (! $bookingExists) {
            throw new RuntimeException(
                'Linked booking was not found for payment sync.'
            );
        }

        $now = now();

        $method =
            $this->paymentMethod(
                (string) $debit->head_name
            );

        $transactionHeadId =
            (int) (
                $debit->transaction_head_id
                ?? 0
            );

        $description = trim(
            (string) (
                $entry->description
                ?? ''
            )
        );

        $reference = trim(
            (string) (
                $entry->reference
                ?? ''
            )
        );

        $values = [
            'booking_id' =>
                $bookingId,

            'method' =>
                $method,

            'transaction_head_id' =>
                $transactionHeadId > 0
                    ? $transactionHeadId
                    : null,

            'amount' =>
                number_format(
                    $amount,
                    2,
                    '.',
                    ''
                ),

            'payment_date' =>
                $entry->transaction_date,

            'reference_note' =>
                mb_substr(
                    trim(
                        (string) $entry->entry_no
                        . (
                            $description !== ''
                                ? ' — '.$description
                                : ''
                        )
                    ),
                    0,
                    255
                ),

            'card_holder_name' =>
                null,

            'card_last4' =>
                null,

            'card_expiry_month' =>
                null,

            'card_expiry_year' =>
                null,

            'payment_reference' =>
                $syncKey,

            'updated_at' =>
                $now,
        ];

        $oldBookingId =
            $existing
                ? (int) $existing->booking_id
                : null;

        if ($existing) {
            DB::table(
                'booking_payment_rows'
            )
                ->where(
                    'id',
                    $existing->id
                )
                ->update(
                    $values
                );

            $paymentRowId =
                (int) $existing->id;
        } else {
            $paymentRowId =
                (int) DB::table(
                    'booking_payment_rows'
                )
                    ->insertGetId([
                        ...$values,

                        'created_at' =>
                            $now,
                    ]);
        }

        if (
            $oldBookingId
            && $oldBookingId !== $bookingId
        ) {
            $this->refreshBooking(
                $oldBookingId
            );
        }

        $this->refreshBooking(
            $bookingId
        );

        return [
            'synced' => true,

            'payment_row_id' =>
                $paymentRowId,

            'booking_id' =>
                $bookingId,

            'entry_id' =>
                $entryId,

            'entry_no' =>
                (string) $entry->entry_no,

            'method' =>
                $method,

            'amount' =>
                number_format(
                    $amount,
                    2,
                    '.',
                    ''
                ),

            'payment_reference' =>
                $syncKey,

            'source_reference' =>
                $reference !== ''
                    ? $reference
                    : null,
        ];
    }

    public function remove(
        int $entryId
    ): array {
        $entryNo = DB::table(
            'finance_journal_entries'
        )
            ->where(
                'id',
                $entryId
            )
            ->value(
                'entry_no'
            );

        if (
            ! is_string($entryNo)
            || $entryNo === ''
        ) {
            return [
                'removed' => false,
            ];
        }

        $rows = DB::table(
            'booking_payment_rows'
        )
            ->where(
                'payment_reference',
                $this->syncKey($entryNo)
            )
            ->get([
                'id',
                'booking_id',
            ]);

        if ($rows->isEmpty()) {
            return [
                'removed' => false,
            ];
        }

        DB::table(
            'booking_payment_rows'
        )
            ->whereIn(
                'id',
                $rows->pluck('id')
            )
            ->delete();

        $rows
            ->pluck(
                'booking_id'
            )
            ->filter()
            ->unique()
            ->each(
                fn ($bookingId) =>
                    $this->refreshBooking(
                        (int) $bookingId
                    )
            );

        return [
            'removed' => true,
            'removed_rows' => $rows->count(),
        ];
    }

    private function isReceiptHead(
        object $line
    ): bool {
        if (
            strtolower(
                (string) $line->account_type
            ) === 'bank'
        ) {
            return true;
        }

        return preg_match(
            '/cash|stripe|square|card|pdq|lloyd|anna|barclays|revolut/i',
            (string) $line->head_name
        ) === 1;
    }

    private function paymentMethod(
        string $headName
    ): string {
        if (
            preg_match(
                '/stripe/i',
                $headName
            )
        ) {
            return 'Stripe';
        }

        if (
            preg_match(
                '/square/i',
                $headName
            )
        ) {
            return 'Square';
        }

        if (
            preg_match(
                '/cash/i',
                $headName
            )
        ) {
            return 'Cash';
        }

        if (
            preg_match(
                '/card|pdq/i',
                $headName
            )
        ) {
            return 'Card Machine';
        }

        $bankNames = [
            'ANNA Bank',
            'Brightsun Bank',
            'Company to Company Bank Transfer',
            'Lloyd Bank',
            'Pakistan Bank Account',
            'Revolut Bank',
            'Rothak International - Alfalah Bank',
            'Skylords Barclays Bank',
        ];

        foreach ($bankNames as $bankName) {
            if (
                strcasecmp(
                    trim($headName),
                    $bankName
                ) === 0
            ) {
                return $bankName;
            }
        }

        return 'Bank Transfer';
    }

    private function syncKey(
        string $entryNo
    ): string {
        return self::REFERENCE_PREFIX
            .trim($entryNo);
    }

    private function refreshBooking(
        int $bookingId
    ): void {
        app(
            BookingPaymentStateService::class
        )->syncTotals(
            $bookingId
        );

        // JOURNAL_DOCUMENT_SYNC_V1
        app(
            BookingDocumentService::class
        )->ensureForBooking(
            $bookingId
        );
    }
}
