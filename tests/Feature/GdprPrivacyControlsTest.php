<?php

namespace Tests\Feature;

use App\Models\PersonalDataAccessLog;
use App\Models\User;
use App\Models\UserConsent;
use App\Services\PersonalDataCipher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GdprPrivacyControlsTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_data_cipher_uses_versioned_aes_encryption(): void
    {
        $cipher = app(PersonalDataCipher::class);
        $encrypted = $cipher->encrypt('AB1234567');

        $this->assertIsString($encrypted);
        $this->assertStringStartsWith(PersonalDataCipher::PREFIX, $encrypted);
        $this->assertNotSame('AB1234567', $encrypted);
        $this->assertSame('AB1234567', $cipher->decrypt($encrypted));
        $this->assertSame($encrypted, $cipher->encrypt($encrypted));
    }

    public function test_authorised_employee_can_record_immutable_consent_history(): void
    {
        $employee = User::factory()->create([
            'role' => 'Super Admin',
            'must_change_password' => false,
        ]);
        $subject = User::factory()->create();

        $response = $this->actingAs($employee)->postJson('/api/gdpr/consents', [
            'user_id' => $subject->id,
            'consent_given' => true,
            'consent_purpose' => 'booking',
            'source' => 'test',
        ]);

        $response->assertCreated()
            ->assertJsonPath('user_id', $subject->id)
            ->assertJsonPath('consent_given', true)
            ->assertJsonPath('consent_purpose', 'booking');

        $this->assertDatabaseHas('user_consents', [
            'user_id' => $subject->id,
            'consent_given' => 1,
            'consent_purpose' => 'booking',
        ]);
    }

    public function test_viewing_consent_records_creates_employee_access_log_without_copying_payload(): void
    {
        $employee = User::factory()->create([
            'role' => 'Super Admin',
            'must_change_password' => false,
        ]);

        UserConsent::create([
            'user_id' => $employee->id,
            'consent_given' => true,
            'consent_purpose' => 'marketing',
            'consented_at' => now(),
        ]);

        $this->actingAs($employee)
            ->getJson('/api/gdpr/consents?user_id='.$employee->id)
            ->assertOk();

        $log = PersonalDataAccessLog::query()->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($employee->id, $log->employee_id);
        $this->assertSame('view', $log->action);
        $this->assertArrayNotHasKey('response_body', $log->metadata ?? []);
    }

    public function test_customer_erasure_requires_confirmation_and_removes_direct_customer_record(): void
    {
        $employee = User::factory()->create([
            'role' => 'Super Admin',
            'must_change_password' => false,
        ]);

        $customerId = DB::table('crm_customers')->insertGetId([
            'name' => 'Privacy Test Customer',
            'phone' => '+447700900001',
            'email' => 'privacy-test@example.test',
            'customer_type' => 'Individual',
            'lifetime_value' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($employee)->deleteJson('/api/gdpr/customers/'.$customerId, [
            'reason' => 'Verified customer privacy request.',
            'confirmation' => 'WRONG CONFIRMATION',
        ])->assertStatus(422);

        $this->assertDatabaseHas('crm_customers', ['id' => $customerId]);

        $this->actingAs($employee)->deleteJson('/api/gdpr/customers/'.$customerId, [
            'reason' => 'Verified customer privacy request.',
            'confirmation' => 'ERASE CUSTOMER '.$customerId,
        ])->assertOk()->assertJsonPath('completed', true);

        $this->assertDatabaseMissing('crm_customers', ['id' => $customerId]);
        $this->assertDatabaseCount('gdpr_erasure_requests', 1);
    }
}
