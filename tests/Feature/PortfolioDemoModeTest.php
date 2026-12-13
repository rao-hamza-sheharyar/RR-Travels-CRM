<?php

namespace Tests\Feature;

use App\Http\Middleware\MaskPortfolioDemoData;
use Illuminate\Http\Request;
use Tests\TestCase;

class PortfolioDemoModeTest extends TestCase
{
    public function test_portfolio_demo_mode_masks_private_json_fields(): void
    {
        config(['portfolio.demo_mode' => true]);

        $middleware = new MaskPortfolioDemoData();
        $response = $middleware->handle(Request::create('/api/demo'), function () {
            return response()->json([
                'customer_name' => 'Real Customer',
                'customer_email' => 'real@example.com',
                'customer_phone' => '+447700000000',
                'latest_message' => 'My passport number is private.',
                'booking_no' => 'RR-1001',
                'status' => 'paid',
                'amount' => 250.50,
            ]);
        });

        $data = $response->getData(true);

        $this->assertNotSame('Real Customer', $data['customer_name']);
        $this->assertSame('demo.customer@example.com', $data['customer_email']);
        $this->assertSame('+44 7700 900123', $data['customer_phone']);
        $this->assertNotSame('My passport number is private.', $data['latest_message']);
        $this->assertSame('RR-1001', $data['booking_no']);
        $this->assertSame('paid', $data['status']);
        $this->assertSame(250.50, $data['amount']);
    }
}
