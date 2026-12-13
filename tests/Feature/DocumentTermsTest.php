<?php

namespace Tests\Feature;

use App\Models\EsignDocument;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DocumentTermsTest extends TestCase
{
    public function test_booking_receipt_view_contains_shared_terms_and_conditions(): void
    {
        $html = view('receipts.booking', [
            'receipt' => (object) ['receipt_no' => 'REC-TERMS-1'],
            'booking' => $this->booking(),
            'customer' => (object) ['name' => 'Terms Customer', 'phone' => '+447700000001', 'email' => 'terms@example.test'],
            'payments' => collect(),
            'passengers' => collect(),
            'total' => 500.0,
            'paid' => 100.0,
            'balance' => 400.0,
            'logo' => null,
        ])->render();

        $this->assertStringContainsString('Terms &amp; Conditions', $html);
        $this->assertStringContainsString('DEPOSITS FOR HOLIDAY ARE NEITHER REFUNDABLE NOR CHANGEABLE', $html);
        $this->assertStringContainsString('https://rrtravels.co.uk/terms-and-conditions/', $html);
    }

    public function test_esign_source_and_signed_views_contain_shared_terms_and_conditions(): void
    {
        $document = new EsignDocument([
            'document_type' => 'invoice',
            'recipient_name' => 'Terms Customer',
            'recipient_email' => 'terms@example.test',
            'signing_token' => 'terms-token',
            'status' => 'sent',
        ]);
        $document->id = 123;

        $sourceHtml = view('esign.document', [
            'documentType' => 'Invoice',
            'booking' => $this->booking(),
            'payment' => (object) ['invoice_no' => 'INV-TERMS-1', 'amount' => 500],
            'receipt' => null,
            'customer' => (object) ['name' => 'Terms Customer', 'phone' => '+447700000001', 'email' => 'terms@example.test'],
            'passengers' => collect(),
            'logo' => null,
        ])->render();

        $signedHtml = view('esign.signed', [
            'document' => $document,
            'documentType' => 'Invoice',
            'booking' => $this->booking(),
            'payment' => (object) ['invoice_no' => 'INV-TERMS-1', 'amount' => 500],
            'receipt' => null,
            'customer' => (object) ['phone' => '+447700000001'],
            'passengers' => collect(),
            'logo' => null,
            'signature' => 'data:image/png;base64,'.base64_encode('signature'),
            'signedName' => 'Terms Customer',
            'ipAddress' => '127.0.0.1',
            'completedAt' => Carbon::parse('2026-07-01 10:00:00'),
            'sourcePdfName' => 'invoice.pdf',
        ])->render();

        foreach ([$sourceHtml, $signedHtml] as $html) {
            $this->assertStringContainsString('Terms &amp; Conditions', $html);
            $this->assertStringContainsString('Passport, Visa &amp; Immigration Requirements', $html);
            $this->assertStringContainsString('https://rrtravels.co.uk/terms-and-conditions/', $html);
        }
    }

    public function test_public_signing_page_shows_terms_before_signature(): void
    {
        $document = new EsignDocument([
            'document_type' => 'booking_confirmation',
            'recipient_name' => 'Terms Customer',
            'recipient_email' => 'terms@example.test',
            'signing_token' => 'terms-token',
            'status' => 'sent',
            'token_expires_at' => Carbon::parse('2026-07-02 10:00:00'),
        ]);

        $html = view('esign.sign', ['document' => $document, 'completed' => false])->render();

        $this->assertStringContainsString('Terms &amp; Conditions', $html);
        $this->assertStringContainsString('I agree and sign', $html);
        $this->assertLessThan(strpos($html, 'I agree and sign'), strpos($html, 'Terms &amp; Conditions'));
    }

    private function booking(): object
    {
        return (object) [
            'id' => 1,
            'booking_no' => 'RR-TERMS-1',
            'booking_date' => '2026-07-01',
            'customer_id' => null,
            'customer_name' => 'Terms Customer',
            'customer_phone' => '+447700000001',
            'customer_email' => 'terms@example.test',
            'services' => 'Flight',
            'destination' => 'Banjul',
            'destination_airport' => 'Banjul',
            'departure_airport' => 'London Heathrow',
            'departure_date' => '2026-08-01',
            'return_date' => '2026-08-14',
            'sale_price' => 500,
            'total_amount' => 500,
            'paid_amount' => 100,
        ];
    }
}
