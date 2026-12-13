<?php

declare(strict_types=1);

namespace App\Services;

final class BookingServicePriceCalculator
{
    private static function cents(mixed $value): int
    {
        return (int) round(((float) ($value ?? 0)) * 100);
    }

    private static function amount(int $cents): float
    {
        return round($cents / 100, 2);
    }

    public function analyze(
        array|object $booking,
        iterable $passengers = [],
        iterable $additionalHotels = [],
        bool $hasRecordedPayments = false
    ): array {
        $booking = (array) $booking;

        $services = array_values(array_unique(array_filter(
            array_map(
                static fn (string $name): string =>
                    trim(strtolower($name)),
                explode(',', (string) ($booking['services'] ?? ''))
            )
        )));

        $has = static fn (string $name): bool =>
            in_array($name, $services, true);

        $rows = [];

        foreach ($passengers as $passenger) {
            $rows[] = (array) $passenger;
        }

        $pax = [
            'flight' => 0,
            'hotel' => 0,
            'cab' => 0,
            'fee' => 0,
            'total' => 0,
        ];

        foreach ($rows as $row) {
            foreach ($pax as $name => $_) {
                $field = match ($name) {
                    'cab' => 'cab_amount',
                    'fee' => 'fee_amount',
                    'total' => 'total_amount',
                    default => $name.'_amount',
                };

                $pax[$name] += self::cents($row[$field] ?? 0);
            }
        }

        $base = 0;

        foreach (['sale_price', 'total_amount'] as $name) {
            $candidate = self::cents($booking[$name] ?? null);

            if ($candidate > 0) {
                $base = $candidate;
                break;
            }
        }

        if (!$base && $pax['total'] > 0) {
            $base = $pax['total'];
        }

        if (!$base) {
            $base = self::cents(
                $booking['passenger_total'] ?? null
            );
        }

        $hotel = $has('hotel')
            ? self::cents($booking['hotel_total_amount'] ?? null)
            : 0;

        $visa = $has('visa')
            ? self::cents($booking['visa_total_amount'] ?? null)
            : 0;

        $transport = (
            $has('transportation') || $has('transport')
        )
            ? self::cents(
                $booking['transport_total_amount'] ?? null
            )
            : 0;

        $extraHotels = 0;

        if ($has('hotel')) {
            foreach ($additionalHotels as $row) {
                $extraHotels += self::cents(
                    ((array) $row)['hotel_total_amount'] ?? null
                );
            }
        }

        $warnings = [];
        $additions = [];

        $separateFromFlight = count($services) > 1
            && count($rows) > 0
            && $base > 0
            && abs($pax['total'] - $base) <= 1
            && $pax['flight'] > 0
            && abs($pax['flight'] - $pax['total']) <= 1
            && $pax['hotel'] === 0
            && $pax['cab'] === 0
            && $pax['fee'] === 0;

        if ($hotel > 0) {
            if ($pax['hotel'] > 0) {
                if ($hotel > $pax['hotel'] + 1) {
                    $warnings[] =
                        'HOTEL_AMOUNT_DIFFERS_FROM_PASSENGER_COMPONENT';
                }
            } elseif ($separateFromFlight) {
                $additions['hotel'] = $hotel;
            } elseif ($base > 0) {
                $warnings[] = 'HOTEL_INCLUSION_UNCLEAR';
            }
        }

        if ($transport > 0) {
            if ($pax['cab'] > 0) {
                if ($transport > $pax['cab'] + 1) {
                    $warnings[] =
                        'TRANSPORT_AMOUNT_DIFFERS_FROM_PASSENGER_COMPONENT';
                }
            } elseif ($separateFromFlight) {
                $additions['transportation'] = $transport;
            } elseif ($base > 0) {
                $warnings[] = 'TRANSPORT_INCLUSION_UNCLEAR';
            }
        }

        if ($visa > 0) {
            if ($separateFromFlight) {
                $additions['visa'] = $visa;
            } elseif ($base > 0) {
                $warnings[] = 'VISA_INCLUSION_UNCLEAR';
            }
        }

        if (
            $extraHotels > 0
            && !(
                $base === 0
                && $rows === []
                && count($services) > 1
                && ! $has('flight')
                && $has('hotel')
            )
        ) {
            $warnings[] = 'ADDITIONAL_HOTELS_REQUIRE_RECONCILIATION';
        }

        // MULTI_SERVICE_NO_FLIGHT_TOTAL_V2
        // With no passenger/base price, individual selected
        // non-flight services are independent selling items.
        if (
            $base === 0
            && $rows === []
            && count($services) > 1
            && ! $has('flight')
        ) {
            $additions = [];

            foreach ([
                'hotel' => $hotel,
                'visa' => $visa,
                'transportation' => $transport,
            ] as $service => $amount) {
                if ($amount > 0) {
                    $additions[$service] = $amount;
                }
            }

            if ($has('hotel') && $extraHotels > 0) {
                $additions['additional_hotels'] = $extraHotels;
            }

            if ($has('others')) {
                $warnings[] = 'OTHERS_AMOUNT_REQUIRES_REVIEW';
            }
        } elseif ($base === 0) {
            foreach ([$visa, $hotel, $transport] as $candidate) {
                if ($candidate > 0) {
                    $base = $candidate;
                    break;
                }
            }

            if ($base > 0 && count($services) > 1) {
                $warnings[] = 'MISSING_BASE_PRICE';
            }

            $additions = [];
        }

        // MULTI_SERVICE_PAYMENT_HISTORY_LOCK_V1
        // Never turn a previously recorded payment into an
        // unexpected new outstanding balance automatically.
        // CUSTOMER_PAYMENT_CONTINUITY_V2
        // Historic unreconciled paid bookings remain protected.
        // A booking whose invoice already confirms the full
        // service amount retains that amount after new payments.
        if (
            $hasRecordedPayments
            && $base > 0
            && array_sum($additions) > 0
            && ! $this->hasReconciledInvoiceAmount(
                $booking,
                self::amount($base + array_sum($additions))
            )
        ) {
            $warnings[] =
                'RECORDED_PAYMENTS_REQUIRE_RECONCILIATION';
        }

        if ($warnings !== []) {
            $additions = [];
        }

        return [
            'base' => self::amount($base),
            'total' => self::amount(
                $base + array_sum($additions)
            ),
            'additions' => array_map(
                self::amount(...),
                $additions
            ),
            'warnings' => $warnings,
            'needs_review' => count($warnings) > 0,
        ];
    }

    protected function hasReconciledInvoiceAmount(
        array|object $booking,
        float $expected
    ): bool {
        if (
            ! class_exists(
                \Illuminate\Support\Facades\Facade::class
            )
            || ! \Illuminate\Support\Facades\Facade::
                getFacadeApplication()
        ) {
            return false;
        }

        if (
            ! \Illuminate\Support\Facades\Schema::
                hasTable('payments')
            || ! \Illuminate\Support\Facades\Schema::
                hasColumn('payments', 'booking_id')
            || ! \Illuminate\Support\Facades\Schema::
                hasColumn('payments', 'amount')
        ) {
            return false;
        }

        $row = (array) $booking;
        $bookingId = (int) ($row['id'] ?? 0);

        if ($bookingId <= 0 || $expected <= 0) {
            return false;
        }

        $invoices = \Illuminate\Support\Facades\DB::
            table('payments')
            ->where('booking_id', $bookingId)
            ->get(['amount']);

        foreach ($invoices as $invoice) {
            if (
                abs(
                    (float) $invoice->amount - $expected
                ) <= 0.009
            ) {
                return true;
            }
        }

        return false;
    }

}
