<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BookingSupplierPayableService
{
    public function forBooking(object $booking): Collection
    {
        return $this->forBookings(collect([$booking]));
    }

    public function forBookings(Collection $bookings): Collection
    {
        if ($bookings->isEmpty()) {
            return collect();
        }

        $ids = $bookings->pluck('id')->filter()->unique()->values();

        $overrides = Schema::hasTable('booking_supplier_payables')
            ? DB::table('booking_supplier_payables as p')
                ->join(
                    'finance_suppliers as s',
                    's.id',
                    '=',
                    'p.supplier_id'
                )
                ->whereIn('p.booking_id', $ids)
                ->select(
                    'p.*',
                    's.name as supplier_name',
                    's.currency as supplier_currency'
                )
                ->get()
                ->groupBy('booking_id')
            : collect();

        $hotels = Schema::hasTable('booking_hotels')
            && Schema::hasColumn('booking_hotels', 'hotel_supplier')
            ? DB::table('booking_hotels')
                ->whereIn('booking_id', $ids)
                ->select('booking_id', 'hotel_supplier')
                ->get()
                ->groupBy('booking_id')
            : collect();

        $result = [];

        foreach ($bookings as $booking) {
            $bookingId = (int) $booking->id;
            $records = [];

            $add = function (
                $name,
                string $service,
                ?float $payable,
                string $source
            ) use (&$records, $bookingId): void {
                $name = trim((string) $name);

                if ($name === '') {
                    return;
                }

                $key = mb_strtolower($name).'|'.$service;

                $records[$key] = [
                    'booking_id' => $bookingId,
                    'supplier_name' => $name,
                    'service_type' => $service,
                    'payable' => $payable,
                    'source' => $source,
                    'supplier_id' => null,
                    'override_id' => null,
                ];
            };

            $flight = (float) ($booking->supplier_payable ?? 0);
            $visa = (float) ($booking->visa_supplier_payable ?? 0);

            $add(
                $booking->flight_supplier ?? null,
                'flight',
                $flight > 0 ? round($flight, 2) : null,
                'booking'
            );

            $add(
                $booking->visa_supplier ?? null,
                'visa',
                $visa > 0 ? round($visa, 2) : null,
                'booking'
            );

            $add(
                $booking->hotel_supplier ?? null,
                'hotel',
                null,
                'not_recorded'
            );

            $add(
                $booking->transport_supplier ?? null,
                'transport',
                null,
                'not_recorded'
            );

            foreach ($hotels->get($bookingId, collect()) as $hotel) {
                $add(
                    $hotel->hotel_supplier,
                    'additional_hotel',
                    null,
                    'not_recorded'
                );
            }

            foreach ($overrides->get($bookingId, collect()) as $row) {
                $add(
                    $row->supplier_name,
                    (string) $row->service_type,
                    round((float) $row->payable_amount, 2),
                    'finance_override'
                );

                $key = mb_strtolower(
                    trim((string) $row->supplier_name)
                ).'|'.$row->service_type;

                $records[$key]['supplier_id'] = (int) $row->supplier_id;
                $records[$key]['override_id'] = (int) $row->id;
            }

            foreach ($records as $record) {
                $result[] = $record;
            }
        }

        return collect($result);
    }
}
