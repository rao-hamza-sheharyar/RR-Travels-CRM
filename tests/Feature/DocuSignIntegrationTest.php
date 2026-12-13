<?php

namespace Tests\Feature;

use App\Models\EsignDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocuSignIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_send_booking_for_signature(): void
    {
        Storage::fake('local');
        config(['services.docusign.enabled' => false]);

        $admin = $this->activeUser('Super Admin');
        $bookingId = $this->booking();

        $this->actingAs($admin)->postJson('/api/esign/documents/send', [
            'document_type' => 'booking_confirmation',
            'booking_id' => $bookingId,
        ])->assertCreated()
            ->assertJsonPath('document.status', 'sent')
            ->assertJsonPath('document.provider', 'internal');

        $this->assertDatabaseHas('esign_documents', [
            'booking_id' => $bookingId,
            'status' => 'sent',
            'provider' => 'internal',
            'sent_by' => $admin->id,
        ]);

        $document = EsignDocument::firstOrFail();
        $this->assertNotEmpty($document->signing_token);
        $this->assertStringContainsString('/sign/'.$document->signing_token, (string) $document->signing_url);
    }

    public function test_agent_cannot_send_for_signature(): void
    {
        $agent = $this->activeUser('Agent');

        $this->actingAs($agent)->postJson('/api/esign/documents/send', [
            'document_type' => 'booking_confirmation',
            'booking_id' => $this->booking(),
            'recipient_email' => 'customer@example.com',
        ])->assertForbidden();
    }

    public function test_built_in_signing_works_without_docusign_credentials(): void
    {
        Storage::fake('local');
        config(['services.docusign.enabled' => false]);

        $admin = $this->activeUser('Super Admin');
        $bookingId = $this->booking();

        $this->actingAs($admin)->postJson('/api/esign/documents/send', [
            'document_type' => 'booking_confirmation',
            'booking_id' => $bookingId,
        ])->assertCreated();

        $this->assertDatabaseHas('esign_documents', [
            'booking_id' => $bookingId,
            'status' => 'sent',
            'provider' => 'internal',
        ]);
    }

    public function test_booking_search_and_reference_create_internal_signing_link(): void
    {
        Storage::fake('local');
        config(['services.docusign.enabled' => false]);

        $admin = $this->activeUser('Super Admin');
        $bookingId = $this->booking('RR-1008');

        $this->actingAs($admin)
            ->getJson('/api/esign/bookings?search=1008')
            ->assertOk()
            ->assertJsonPath('bookings.0.id', $bookingId)
            ->assertJsonPath('bookings.0.booking_no', 'RR-1008');

        $this->actingAs($admin)->postJson('/api/esign/documents/send', [
            'document_type' => 'booking_confirmation',
            'booking_ref' => '1008',
        ])->assertCreated()
            ->assertJsonPath('document.booking_id', $bookingId)
            ->assertJsonPath('document.provider', 'internal');
    }

    public function test_missing_booking_reference_returns_friendly_error(): void
    {
        $admin = $this->activeUser('Super Admin');

        $this->actingAs($admin)->postJson('/api/esign/documents/send', [
            'document_type' => 'booking_confirmation',
            'booking_ref' => 'RR-NOT-FOUND',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['booking_ref']);
    }

    public function test_customer_can_sign_with_mouse_signature_and_pdf_is_saved(): void
    {
        Storage::fake('local');
        config(['services.docusign.enabled' => false]);
        $admin = $this->activeUser('Super Admin');
        $bookingId = $this->booking();

        $this->actingAs($admin)->postJson('/api/esign/documents/send', [
            'document_type' => 'booking_confirmation',
            'booking_id' => $bookingId,
        ])->assertCreated();
        $document = EsignDocument::latest('id')->firstOrFail();

        $this->get(route('esign.public.sign', $document->signing_token))
            ->assertOk()
            ->assertSee('Review & Sign Document');

        $this->post(route('esign.public.submit', $document->signing_token), [
            'signed_name' => 'QA Signed Customer',
            'signature_data' => $this->signaturePng(),
            'terms_accepted' => '1',
        ])->assertRedirect(route('esign.public.sign', $document->signing_token));

        $document->refresh();
        $this->assertSame('completed', $document->status);
        $this->assertSame('QA Signed Customer', $document->signed_name);
        $this->assertNotNull($document->completed_at);
        $this->assertNotNull($document->signed_pdf_path);
        Storage::disk('local')->assertExists($document->signed_pdf_path);
    }

    public function test_docusign_webhook_remains_optional_for_legacy_envelopes(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('esign/signed/env-complete.pdf', '%PDF signed');

        $document = EsignDocument::create([
            'document_type' => 'invoice',
            'envelope_id' => 'env-complete',
            'recipient_name' => 'QA Customer',
            'recipient_email' => 'qa.customer@example.com',
            'provider' => 'docusign',
            'status' => 'sent',
        ]);

        $this->postJson('/webhooks/docusign', [
            'data' => [
                'envelopeId' => 'env-complete',
                'envelopeSummary' => ['status' => 'completed'],
            ],
        ])->assertOk();

        $document->refresh();
        $this->assertSame('completed', $document->status);
        $this->assertNotNull($document->completed_at);
    }

    public function test_docusign_webhook_missing_production_secret_is_rejected(): void
    {
        $originalEnvironment = app()->environment();
        app()->detectEnvironment(fn () => 'production');
        config(['services.docusign.webhook_secret' => '']);

        try {
            $this->postJson('/webhooks/docusign', [
                'data' => ['envelopeId' => 'env-missing-secret'],
            ])->assertUnauthorized();
        } finally {
            app()->detectEnvironment(fn () => $originalEnvironment);
        }
    }
    public function test_create_and_send_email_with_log_mailer_saves_fallback_status(): void
    {
        Storage::fake('local');
        config(['mail.default' => 'log']);
        $admin = $this->activeUser('Super Admin');
        $bookingId = $this->booking();

        $this->actingAs($admin)->postJson('/api/esign/documents/send', [
            'document_type' => 'booking_confirmation',
            'booking_id' => $bookingId,
            'recipient_note' => 'Please sign before payment deadline.',
            'send_email' => true,
        ])->assertCreated()
          ->assertJsonPath('email.sent', false);

        $document = EsignDocument::latest('id')->firstOrFail();
        $this->assertSame('Please sign before payment deadline.', $document->recipient_note);
        $this->assertNull($document->email_sent_at);
        $this->assertStringContainsString('MAIL_MAILER is log', (string) $document->last_email_error);
    }

    public function test_admin_can_delete_esign_record_and_agent_cannot_delete(): void
    {
        Storage::fake('local');
        $admin = $this->activeUser('Admin');
        $agent = $this->activeUser('Agent');
        $document = EsignDocument::create([
            'document_type' => 'booking_confirmation',
            'recipient_name' => 'Delete Test',
            'recipient_email' => 'delete@example.com',
            'provider' => 'internal',
            'status' => 'sent',
            'signing_token' => 'delete-token',
            'source_pdf_path' => 'esign/source/delete.pdf',
        ]);
        Storage::disk('local')->put('esign/source/delete.pdf', '%PDF test');

        $this->actingAs($agent)->deleteJson('/api/esign/documents/'.$document->id)->assertForbidden();
        $this->actingAs($admin)->deleteJson('/api/esign/documents/'.$document->id)->assertOk();

        $this->assertDatabaseMissing('esign_documents', ['id' => $document->id]);
        Storage::disk('local')->assertMissing('esign/source/delete.pdf');
    }
    private function signaturePng(): string
    {
        return 'data:image/png;base64,'.base64_encode(base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        ));
    }

    private function activeUser(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }

    private function booking(?string $bookingNo = null): int
    {
        $row = [
            'booking_no' => $bookingNo ?: 'QA-DOCUSIGN-'.uniqid(),
            'customer_name' => 'QA DocuSign Customer',
            'package_title' => 'QA Umrah Package',
            'destination' => 'Jeddah',
            'departure_date' => now()->addMonth()->toDateString(),
            'pax' => 1,
            'status' => 'Pending',
            'total_amount' => 500,
            'paid_amount' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        foreach ([
            'customer_email' => 'qa.docusign@example.com',
            'customer_phone' => '+447700900123',
            'booking_date' => now()->toDateString(),
            'booking_brand' => 'RR Travels',
            'services' => 'Flight',
            'source' => 'QA',
            'paying_by' => 'Self',
            'agent_name' => 'QA Agent',
        ] as $column => $value) {
            if (Schema::hasColumn('bookings', $column)) {
                $row[$column] = $value;
            }
        }

        return (int) DB::table('bookings')->insertGetId($row);
    }
}
