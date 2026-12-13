<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class BookingPaymentBankBookSyncService
{
    private const REFERENCE_PREFIX = 'BOOKING-PAYMENT:';

    private const METHOD_HEADS = [
        'Cash' => 'UK Office Cash',
        'Stripe' => 'Stripe',
        'Square' => 'Square',
    ];

    public function syncBooking(int $bookingId, ?int $userId = null): array
    {
        $booking = DB::table('bookings')
            ->where('id', $bookingId)
            ->first();

        if (! $booking) {
            throw new RuntimeException('Booking not found for Bank Book sync.');
        }

        $customerHeadId = $this->customerHeadId();

        $rows = DB::table('booking_payment_rows')
            ->where('booking_id', $bookingId)
            ->orderBy('id')
            ->get();

        $activeKeys = [];
        $synced = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            if ($this->isJournalOriginated($row)) {
                $skipped++;
                continue;
            }

            $headId = $this->resolveReceivingHead($row);

            if (! $headId) {
                $skipped++;
                continue;
            }

            $syncKey = trim((string) ($row->bank_book_sync_key ?? ''));

            if ($syncKey === '') {
                $syncKey = (string) \Illuminate\Support\Str::uuid();

                DB::table('booking_payment_rows')
                    ->where('id', $row->id)
                    ->where(function ($query) {
                        $query->whereNull('bank_book_sync_key')
                            ->orWhere('bank_book_sync_key', '');
                    })
                    ->update([
                        'bank_book_sync_key' => $syncKey,
                        'updated_at' => now(),
                    ]);

                $syncKey = trim((string) (
                    DB::table('booking_payment_rows')
                        ->where('id', $row->id)
                        ->value('bank_book_sync_key')
                    ?: $syncKey
                ));

                $row->bank_book_sync_key = $syncKey;
            }

            $activeKeys[] = $syncKey;

            $entryId = $this->upsertJournal(
                $booking,
                $row,
                $headId,
                $customerHeadId,
                $userId
            );

            DB::table('booking_payment_rows')
                ->where('id', $row->id)
                ->update([
                    'transaction_head_id' => $headId,
                    'finance_journal_entry_id' => $entryId,
                    'updated_at' => now(),
                ]);

            $synced++;
        }

        $voided = $this->voidRemovedPayments(
            $bookingId,
            $activeKeys,
            $userId
        );

        return [
            'synced' => $synced,
            'skipped' => $skipped,
            'voided' => $voided,
        ];
    }

    private function upsertJournal(
        object $booking,
        object $row,
        int $receivingHeadId,
        int $customerHeadId,
        ?int $userId
    ): int {
        $syncKey = trim((string) $row->bank_book_sync_key);
        $reference = self::REFERENCE_PREFIX.$syncKey;
        $amount = number_format((float) $row->amount, 2, '.', '');
        $bookingReference = trim((string) ($booking->booking_no ?? ''));
        $method = trim((string) $row->method);

        $entry = null;

        if (filled($row->finance_journal_entry_id ?? null)) {
            $entry = DB::table('finance_journal_entries')
                ->where('id', (int) $row->finance_journal_entry_id)
                ->where('reference', $reference)
                ->first();
        }

        if (! $entry) {
            $entry = DB::table('finance_journal_entries')
                ->where('reference', $reference)
                ->first();
        }

        $entryData = [
            'transaction_date' => $row->payment_date,
            'booking_id' => (int) $booking->id,
            'reference' => $reference,
            'authorization' => 'Booking Payment Auto Sync',
            'description' => $this->paymentDescription(
                $bookingReference,
                $method,
                $row
            ),
            'total_debit' => $amount,
            'total_credit' => $amount,
            'currency' => 'GBP',
            'status' => 'approved',
            'approved_by' => $userId,
            'approved_at' => now(),
            'voided_by' => null,
            'voided_at' => null,
            'void_reason' => null,
            'updated_at' => now(),
        ];

        if ($entry) {
            $entryId = (int) $entry->id;

            DB::table('finance_journal_entries')
                ->where('id', $entryId)
                ->update($entryData);

            DB::table('finance_journal_lines')
                ->where('journal_entry_id', $entryId)
                ->delete();
        } else {
            $entryId = DB::table('finance_journal_entries')
                ->insertGetId([
                    ...$entryData,
                    'entry_no' => null,
                    'created_by' => $userId,
                    'created_at' => now(),
                ]);

            DB::table('finance_journal_entries')
                ->where('id', $entryId)
                ->update([
                    'entry_no' => 'JRN-'.str_pad(
                        (string) $entryId,
                        7,
                        '0',
                        STR_PAD_LEFT
                    ),
                ]);
        }

        $memo = $this->memo($bookingReference, $method, $row);

        DB::table('finance_journal_lines')->insert([
            [
                'journal_entry_id' => $entryId,
                'line_no' => 1,
                'side' => 'debit',
                'transaction_head_id' => $receivingHeadId,
                'booking_id' => (int) $booking->id,
                'booking_reference' => $bookingReference ?: null,
                'amount' => $amount,
                'memo' => $memo,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'journal_entry_id' => $entryId,
                'line_no' => 2,
                'side' => 'credit',
                'transaction_head_id' => $customerHeadId,
                'booking_id' => (int) $booking->id,
                'booking_reference' => $bookingReference ?: null,
                'amount' => $amount,
                'memo' => $memo,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        return $entryId;
    }

    private function voidRemovedPayments(
        int $bookingId,
        array $activeKeys,
        ?int $userId
    ): int {
        $query = DB::table('finance_journal_entries')
            ->where('booking_id', $bookingId)
            ->where('reference', 'like', self::REFERENCE_PREFIX.'%')
            ->whereIn('status', ['pending', 'approved']);

        if ($activeKeys !== []) {
            $references = array_map(
                fn (string $key): string => self::REFERENCE_PREFIX.$key,
                $activeKeys
            );

            $query->whereNotIn('reference', $references);
        }

        return $query->update([
            'status' => 'voided',
            'voided_by' => $userId,
            'voided_at' => now(),
            'void_reason' => 'Booking payment removed during automatic Bank Book sync.',
            'updated_at' => now(),
        ]);
    }

    private function resolveReceivingHead(object $row): ?int
    {
        $method = trim((string) $row->method);

        if ($method === 'Bank Transfer') {
            $headId = (int) ($row->transaction_head_id ?? 0);

            if (! $this->isActiveBankHead($headId)) {
                throw ValidationException::withMessages([
                    'payment_rows' =>
                        'A valid bank account is required for Bank Transfer.',
                ]);
            }

            return $headId;
        }

        $headName = self::METHOD_HEADS[$method] ?? null;

        if (! $headName) {
            return null;
        }

        $headId = DB::table('finance_transaction_heads')
            ->where('name', $headName)
            ->where('account_type', 'bank')
            ->where('is_active', true)
            ->value('id');

        if (! $headId) {
            throw new RuntimeException(
                "Finance transaction head '{$headName}' is unavailable."
            );
        }

        return (int) $headId;
    }

    private function customerHeadId(): int
    {
        $headId = DB::table('finance_transaction_heads')
            ->where('name', 'Customer')
            ->where('account_type', 'customer')
            ->where('is_active', true)
            ->value('id');

        if (! $headId) {
            throw new RuntimeException(
                'Active Customer finance transaction head is unavailable.'
            );
        }

        return (int) $headId;
    }

    private function isActiveBankHead(int $headId): bool
    {
        return $headId > 0
            && DB::table('finance_transaction_heads')
                ->where('id', $headId)
                ->where('account_type', 'bank')
                ->where('is_active', true)
                ->exists();
    }

    private function isJournalOriginated(object $row): bool
    {
        return str_starts_with(
            trim((string) ($row->payment_reference ?? '')),
            'JOURNAL:'
        );
    }

    private function paymentDescription(
        string $bookingReference,
        string $method,
        object $row
    ): string {
        $description = trim(
            (string) ($row->reference_note ?? '')
        );

        if ($description !== '') {
            return mb_substr($description, 0, 500);
        }

        return trim(
            'Booking payment'
            .($bookingReference !== '' ? ' '.$bookingReference : '')
            .' - '.$method
        );
    }

    private function memo(
        string $bookingReference,
        string $method,
        object $row
    ): string {
        $parts = array_filter([
            $bookingReference !== '' ? 'Booking '.$bookingReference : null,
            $method !== '' ? 'Method '.$method : null,
            filled($row->reference_note ?? null)
                ? 'Ref '.trim((string) $row->reference_note)
                : null,
        ]);

        return mb_substr(implode(' | ', $parts), 0, 500);
    }
}
