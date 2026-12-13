{{-- ESIGN_FLIGHT_DETAILS_V1 --}}
@php
    // ESIGN_LEGACY_FLIGHT_ORIGIN_FILTER_V1B
    $flightBooking =
        $esignFlightBooking
        ?? $booking
        ?? null;

    $flightValue = static function ($value) {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        if (
            $value === ''
            || $value === '-'
        ) {
            return null;
        }

        return $value;
    };

    $airline =
        $flightValue(
            $flightBooking->airline
            ?? null
        );

    $airlineConfirmation =
        $flightValue(
            $flightBooking->airline_confirmation
            ?? null
        );

    $pnr =
        $flightValue(
            $flightBooking->pnr
            ?? null
        );

    $ticketNumber =
        $flightValue(
            $flightBooking->client_ticket_number
            ?? null
        );

    $departureAirport =
        $flightValue(
            $flightBooking->departure_airport
            ?? null
        );

    $destinationAirport =
        $flightValue(
            $flightBooking->destination_airport
            ?? null
        );

    $via =
        $flightValue(
            $flightBooking->via
            ?? null
        );

    $flightType =
        $flightValue(
            $flightBooking->flight_type
            ?? null
        );

    $departureDate =
        $flightValue(
            $flightBooking->departure_date
            ?? null
        );

    $returnDate =
        $flightValue(
            $flightBooking->return_date
            ?? null
        );

    $cabinClass =
        $flightValue(
            $flightBooking->cabin_class
            ?? null
        );

    $pnrDetails =
        $flightValue(
            $flightBooking->pnr_details
            ?? null
        );

    $hasFlightDetails =
        collect([
            $airline,
            $airlineConfirmation,
            $pnr,
            $ticketNumber,
            $departureAirport,
            $destinationAirport,
            $via,
            $flightType,
            $departureDate,
            $returnDate,
            $cabinClass,
            $pnrDetails,
        ])->filter()->isNotEmpty();
@endphp

@if($hasFlightDetails)
    <h2>Flight Details</h2>

    <table class="grid">
        @if($airline || $flightType)
            <tr>
                <th>Airline</th>
                <td>{{ $airline ?: '-' }}</td>

                <th>Flight Type</th>
                <td>{{ $flightType ?: '-' }}</td>
            </tr>
        @endif

        @if($departureAirport || $destinationAirport)
            <tr>
                <th>Departure Airport</th>
                <td>{{ $departureAirport ?: '-' }}</td>

                <th>Destination Airport</th>
                <td>{{ $destinationAirport ?: '-' }}</td>
            </tr>
        @endif

        @if($via)
            <tr>
                <th>Via</th>
                <td colspan="3">{{ $via }}</td>
            </tr>
        @endif

        @if($departureDate || $returnDate)
            <tr>
                <th>Departure Date</th>
                <td>{{ $departureDate ?: '-' }}</td>

                <th>Return Date</th>
                <td>{{ $returnDate ?: '-' }}</td>
            </tr>
        @endif

        @if($cabinClass || $pnr)
            <tr>
                <th>Cabin Class</th>
                <td>{{ $cabinClass ?: '-' }}</td>

                <th>PNR</th>
                <td>{{ $pnr ?: '-' }}</td>
            </tr>
        @endif

        @if($airlineConfirmation || $ticketNumber)
            <tr>
                <th>Airline Confirmation</th>
                <td>{{ $airlineConfirmation ?: '-' }}</td>

                <th>Client Ticket Number</th>
                <td>{{ $ticketNumber ?: '-' }}</td>
            </tr>
        @endif

        @if($pnrDetails)
            {{-- ESIGN_PNR_SEGMENT_LINE_BREAKS_V2 --}}
            <tr>
                <th>PNR Details</th>
                <td colspan="3">
                    <div style="
                        font-family: DejaVu Sans Mono, monospace;
                        font-size: 10px;
                        line-height: 1.55;
                        overflow-wrap: anywhere;
                        word-break: break-word;
                    ">{!! nl2br(e(
                        preg_replace(
                            "/\\r\\n?|\\n/",
                            "\n",
                            $pnrDetails
                        )
                    )) !!}</div>
                </td>
            </tr>
        @endif
    </table>
@endif
