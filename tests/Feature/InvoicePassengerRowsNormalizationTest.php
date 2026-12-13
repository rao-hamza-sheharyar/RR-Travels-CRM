<?php

namespace Tests\Feature;

use App\Http\Middleware\NormalizeInvoicePassengerRows;
use Illuminate\Http\Request;
use Tests\TestCase;

class InvoicePassengerRowsNormalizationTest extends TestCase
{
    public function test_json_passenger_rows_are_rendered_as_names_and_totals(): void
    {
        [$data, $content] = $this->runMiddleware([
            [
                'id' => 101,
                'customer_name' => 'ZAHOOR ILLAHI',
                'amount' => 750,
                'passenger_rows' => json_encode([
                    [
                        'title' => 'Mr',
                        'first_name' => 'ZAHOOR',
                        'middle_name' => null,
                        'surname' => 'ILLAHI',
                        'flight_amount' => '750.00',
                        'hotel_amount' => '0.00',
                        'cab_amount' => '0.00',
                        'fee_amount' => '0.00',
                        'total_amount' => '750.00',
                    ],
                ]),
            ],
        ]);

        $this->assertSame('Mr ZAHOOR ILLAHI|750.00', $data[0]['passenger_rows']);
        $this->assertStringNotContainsString('"first_name":"ZAHOOR"', $content);
        $this->assertStringNotContainsString('"surname":"ILLAHI"', $content);
    }

    public function test_multiple_json_passengers_remain_separate_invoice_rows(): void
    {
        [$data] = $this->runMiddleware([
            [
                'id' => 102,
                'customer_name' => 'Lead Customer',
                'amount' => 900,
                'passenger_rows' => json_encode([
                    ['title' => 'Mr', 'first_name' => 'Ali', 'surname' => 'Khan', 'total_amount' => 500],
                    ['title' => 'Ms', 'first_name' => 'Sara', 'surname' => 'Khan', 'flight_amount' => 400],
                ]),
            ],
        ]);

        $this->assertSame("Mr Ali Khan|500.00\nMs Sara Khan|400.00", $data[0]['passenger_rows']);
    }

    public function test_invalid_passenger_payload_never_prints_as_a_name(): void
    {
        [$data, $content] = $this->runMiddleware([
            [
                'id' => 103,
                'customer_name' => 'Safe Customer',
                'amount' => 125,
                'passenger_rows' => '[invalid-json-payload',
            ],
        ]);

        $this->assertSame('Safe Customer|125.00', $data[0]['passenger_rows']);
        $this->assertStringNotContainsString('invalid-json-payload', $content);
    }

    public function test_legacy_name_amount_lines_are_preserved(): void
    {
        [$data] = $this->runMiddleware([
            [
                'id' => 104,
                'customer_name' => 'Customer',
                'amount' => 300,
                'passenger_rows' => "Mr Existing Passenger|200\nMs Second Passenger|100.5",
            ],
        ]);

        $this->assertSame("Mr Existing Passenger|200.00\nMs Second Passenger|100.50", $data[0]['passenger_rows']);
    }

    private function runMiddleware(array $payload): array
    {
        $request = Request::create('/api/crm/payments', 'GET');
        $response = app(NormalizeInvoicePassengerRows::class)->handle(
            $request,
            fn () => response()->json($payload),
        );
        $content = (string) $response->getContent();
        $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

        return [$data, $content];
    }
}
