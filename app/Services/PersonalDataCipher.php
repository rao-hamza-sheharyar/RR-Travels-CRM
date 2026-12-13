<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class PersonalDataCipher
{
    public const PREFIX = 'rrenc:v1:';

    public function encrypt(mixed $value): mixed
    {
        if (! is_string($value) || trim($value) === '' || $this->isEncrypted($value)) {
            return $value;
        }

        return self::PREFIX.Crypt::encryptString($value);
    }

    public function decrypt(mixed $value): mixed
    {
        if (! is_string($value) || ! $this->isEncrypted($value)) {
            return $value;
        }

        try {
            return Crypt::decryptString(substr($value, strlen(self::PREFIX)));
        } catch (Throwable) {
            return '[Encrypted data unavailable]';
        }
    }

    public function decryptRecursive(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->decryptRecursive($item), $value);
        }

        if (is_object($value)) {
            foreach (get_object_vars($value) as $key => $item) {
                $value->{$key} = $this->decryptRecursive($item);
            }

            return $value;
        }

        return $this->decrypt($value);
    }

    public function openBooking(int $bookingId): void
    {
        if ($bookingId < 1 || ! Schema::hasTable('bookings')) {
            return;
        }

        $this->transformRecord('bookings', $bookingId, [
            'passenger_first_name',
            'passenger_middle_name',
            'passenger_surname',
            'passenger_rows',
        ], false);

        if (Schema::hasTable('booking_passengers')) {
            DB::table('booking_passengers')
                ->where('booking_id', $bookingId)
                ->orderBy('id')
                ->get()
                ->each(fn (object $row) => $this->transformRecord('booking_passengers', (int) $row->id, [
                    'first_name',
                    'middle_name',
                    'surname',
                    'passport_no',
                ], false));
        }

        $booking = DB::table('bookings')->where('id', $bookingId)->first();
        if (! $booking) {
            return;
        }

        if (Schema::hasTable('crm_customers') && ! empty($booking->customer_id)) {
            $this->openCustomer((int) $booking->customer_id);
        }

        if (Schema::hasTable('payments')) {
            DB::table('payments')
                ->where(function ($query) use ($bookingId, $booking): void {
                    if (Schema::hasColumn('payments', 'booking_id')) {
                        $query->where('booking_id', $bookingId);
                    }
                    if (Schema::hasColumn('payments', 'booking_no') && filled($booking->booking_no ?? null)) {
                        $query->orWhere('booking_no', $booking->booking_no);
                    }
                })
                ->get()
                ->each(fn (object $row) => $this->transformRecord('payments', (int) $row->id, ['passport_no', 'passenger_rows'], false));
        }
    }

    public function sealBooking(int $bookingId, array $submittedPassengers = []): void
    {
        if ($bookingId < 1 || ! Schema::hasTable('bookings')) {
            return;
        }

        $this->transformRecord('bookings', $bookingId, [
            'passenger_first_name',
            'passenger_middle_name',
            'passenger_surname',
            'passenger_rows',
        ], true);

        if (Schema::hasTable('booking_passengers')) {
            $rows = DB::table('booking_passengers')->where('booking_id', $bookingId)->orderBy('id')->get();
            foreach ($rows as $index => $row) {
                if (Schema::hasColumn('booking_passengers', 'passport_no')) {
                    $submittedPassport = trim((string) ($submittedPassengers[$index]['passport_no'] ?? ''));
                    if ($submittedPassport !== '') {
                        DB::table('booking_passengers')->where('id', $row->id)->update([
                            'passport_no' => $submittedPassport,
                            'updated_at' => now(),
                        ]);
                    }
                }

                $this->transformRecord('booking_passengers', (int) $row->id, [
                    'first_name',
                    'middle_name',
                    'surname',
                    'passport_no',
                ], true);
            }
        }

        $booking = DB::table('bookings')->where('id', $bookingId)->first();
        if (! $booking) {
            return;
        }

        if (Schema::hasTable('crm_customers') && ! empty($booking->customer_id)) {
            $this->sealCustomer((int) $booking->customer_id);
        }

        if (Schema::hasTable('payments')) {
            DB::table('payments')
                ->where(function ($query) use ($bookingId, $booking): void {
                    if (Schema::hasColumn('payments', 'booking_id')) {
                        $query->where('booking_id', $bookingId);
                    }
                    if (Schema::hasColumn('payments', 'booking_no') && filled($booking->booking_no ?? null)) {
                        $query->orWhere('booking_no', $booking->booking_no);
                    }
                })
                ->get()
                ->each(fn (object $row) => $this->transformRecord('payments', (int) $row->id, ['passport_no', 'passenger_rows'], true));
        }
    }

    public function openCustomer(int $customerId): void
    {
        $this->transformRecord('crm_customers', $customerId, ['passport_no'], false);
    }

    public function sealCustomer(int $customerId): void
    {
        $this->transformRecord('crm_customers', $customerId, ['passport_no'], true);
    }

    public function openPayment(int $paymentId): void
    {
        $this->transformRecord('payments', $paymentId, ['passport_no', 'passenger_rows'], false);
    }

    public function sealPayment(int $paymentId): void
    {
        $this->transformRecord('payments', $paymentId, ['passport_no', 'passenger_rows'], true);
    }

    public function bookingIdByNumber(?string $bookingNo): ?int
    {
        if (! $bookingNo || ! Schema::hasTable('bookings')) {
            return null;
        }

        $id = DB::table('bookings')->where('booking_no', $bookingNo)->value('id');

        return $id ? (int) $id : null;
    }

    public function encryptTable(string $table, array $fields, ?string $foreignKey = null, ?int $foreignId = null): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }

        $query = DB::table($table)->orderBy('id');
        if ($foreignKey && $foreignId && Schema::hasColumn($table, $foreignKey)) {
            $query->where($foreignKey, $foreignId);
        }

        $changed = 0;
        $query->chunkById(100, function ($rows) use ($table, $fields, &$changed): void {
            foreach ($rows as $row) {
                $changed += $this->transformRecord($table, (int) $row->id, $fields, true) ? 1 : 0;
            }
        });

        return $changed;
    }

    private function transformRecord(string $table, int $id, array $fields, bool $encrypt): bool
    {
        if ($id < 1 || ! Schema::hasTable($table)) {
            return false;
        }

        $available = array_values(array_filter($fields, fn (string $field): bool => Schema::hasColumn($table, $field)));
        if ($available === []) {
            return false;
        }

        $row = DB::table($table)->where('id', $id)->first($available);
        if (! $row) {
            return false;
        }

        $updates = [];
        foreach ($available as $field) {
            $current = $row->{$field} ?? null;
            $next = $encrypt ? $this->encrypt($current) : $this->decrypt($current);
            if ($next !== $current) {
                $updates[$field] = $next;
            }
        }

        if ($updates === []) {
            return false;
        }

        if (Schema::hasColumn($table, 'updated_at')) {
            $updates['updated_at'] = now();
        }

        DB::table($table)->where('id', $id)->update($updates);

        return true;
    }

    private function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }
}
