<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CustomerDocumentSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_cannot_open_or_list_another_agent_customer_documents(): void
    {
        Storage::fake('local');
        $jenny = $this->user('Jenny Agent');
        $peter = $this->user('Peter Agent');
        $ownedCustomer = $this->customer('Jenny Customer');
        $otherCustomer = $this->customer('Peter Customer');
        $this->lead($jenny, $ownedCustomer);
        $this->lead($peter, $otherCustomer);
        $documentId = $this->document($otherCustomer, 'customer-documents/'.$otherCustomer.'/passport.pdf');
        Storage::disk('local')->put('customer-documents/'.$otherCustomer.'/passport.pdf', 'secret');

        $this->actingAs($jenny)->getJson("/api/customers/{$otherCustomer}/documents")->assertForbidden();
        $this->actingAs($jenny)->get("/api/documents/{$documentId}/preview")->assertForbidden();
    }

    public function test_new_customer_documents_use_private_storage(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $admin = $this->user('Admin User', 'Admin');
        $customerId = $this->customer('Private Customer');

        $response = $this->actingAs($admin)->postJson("/api/customers/{$customerId}/documents", [
            'document_type' => 'Passport',
            'title' => 'Passport copy',
            'document' => UploadedFile::fake()->create('passport.pdf', 8, 'application/pdf'),
        ])->assertCreated();

        $path = (string) DB::table('customer_documents')->where('id', $response->json('id'))->value('file_path');
        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
        $this->assertNull($response->json('url'));
    }

    public function test_existing_public_document_fallback_still_streams_through_authorized_route(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $agent = $this->user('Jenny Agent');
        $customerId = $this->customer('Legacy Customer');
        $this->lead($agent, $customerId);
        $path = 'customer-documents/'.$customerId.'/legacy.pdf';
        Storage::disk('public')->put($path, 'legacy-public-file');
        $documentId = $this->document($customerId, $path);

        $this->actingAs($agent)->get("/api/documents/{$documentId}/download")
            ->assertOk()
            ->assertSee('legacy-public-file');
    }

    public function test_super_admin_delete_removes_current_and_historical_files(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $superAdmin = $this->user('Super User', 'Super Admin');
        $customerId = $this->customer('Delete Customer');
        $currentPath = 'customer-documents/'.$customerId.'/current.pdf';
        $oldPath = 'customer-documents/'.$customerId.'/old.pdf';
        Storage::disk('local')->put($currentPath, 'current');
        Storage::disk('public')->put($oldPath, 'old');
        $documentId = $this->document($customerId, $currentPath);
        DB::table('customer_document_versions')->insert([
            'customer_document_id' => $documentId,
            'version' => 1,
            'file_path' => $oldPath,
            'original_name' => 'old.pdf',
            'mime_type' => 'application/pdf',
            'size' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($superAdmin)->deleteJson("/api/customers/{$customerId}/documents/{$documentId}")->assertOk();

        Storage::disk('local')->assertMissing($currentPath);
        Storage::disk('public')->assertMissing($oldPath);
        $this->assertDatabaseMissing('customer_documents', ['id' => $documentId]);
    }

    private function user(string $name, string $role = 'Agent'): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
            'role' => $role,
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }

    private function customer(string $name): int
    {
        return DB::table('crm_customers')->insertGetId([
            'name' => $name,
            'phone' => '+447700900999',
            'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
            'customer_type' => 'Individual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function lead(User $agent, int $customerId): int
    {
        return DB::table('crm_leads')->insertGetId([
            'customer_id' => $customerId,
            'name' => 'Document Lead',
            'phone' => '+447700900999',
            'normalized_phone' => '447700900999',
            'email' => 'document.lead@example.test',
            'destination' => 'Dubai',
            'stage' => 'New Lead',
            'source' => 'whatsapp',
            'inquiry_status' => 'new',
            'assigned_agent_id' => $agent->id,
            'first_inquiry_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function document(int $customerId, string $path): int
    {
        return DB::table('customer_documents')->insertGetId([
            'customer_id' => $customerId,
            'document_type' => 'Passport',
            'title' => 'Passport',
            'file_path' => $path,
            'original_name' => basename($path),
            'mime_type' => 'application/pdf',
            'size' => 10,
            'current_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
