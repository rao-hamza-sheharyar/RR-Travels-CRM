<?php

namespace App\Services;

use App\Models\GdprErasureRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class CustomerPrivacyErasureService
{
    public function preview(int $customerId): array
    {
        $customer = $this->findCustomer($customerId);
        $bookingIds = $this->bookingIds($customerId, $customer);

        return [
            'customer_id' => $customerId,
            'bookings_to_anonymise' => count($bookingIds),
            'passengers_to_remove' => $this->countByIds('booking_passengers', 'booking_id', $bookingIds),
            'documents_to_remove' => $this->countWhere('customer_documents', 'customer_id', $customerId),
            'receipts_to_detach' => $this->countByIds('booking_receipts', 'booking_id', $bookingIds),
            'financial_rows_preserved_without_personal_fields' => true,
            'audit_evidence_preserved_without_personal_values' => true,
        ];
    }

    public function erase(int $customerId, int $actorId, string $reason): array
    {
        return DB::transaction(function () use ($customerId, $actorId, $reason): array {
            $customer = (array) DB::table('crm_customers')->where('id', $customerId)->lockForUpdate()->first();
            if ($customer === []) {
                throw new RuntimeException('Customer not found.');
            }

            $reference = hash('sha256', config('app.key').'|privacy-erasure|'.$customerId.'|'.($customer['created_at'] ?? ''));
            $bookingIds = $this->bookingIds($customerId, $customer);
            $bookingNumbers = $this->bookingNumbers($bookingIds);
            $leadIds = $this->leadIds($bookingIds, $customer);
            $documentIds = $this->idsWhere('customer_documents', 'customer_id', $customerId);
            $esignIds = $this->esignIds($bookingIds, $customerId, $customer);
            $conversationIds = $this->conversationIds($customerId, $customer);
            $paymentIds = $this->paymentIds($customerId, $bookingIds, $bookingNumbers);
            $paymentLinkIds = $this->paymentLinkIds($customerId, $bookingIds, $bookingNumbers, $customer);
            $receiptIds = $this->receiptIds($customerId, $bookingIds);
            $taskIds = $this->idsWhere('crm_tasks', 'customer_id', $customerId);

            $filesRemoved = $this->removeFiles($documentIds, $esignIds, $receiptIds);

            $removed = [
                'customer_document_versions' => $this->deleteByIds('customer_document_versions', 'customer_document_id', $documentIds),
                'customer_documents' => $this->deleteByIds('customer_documents', 'id', $documentIds),
                'booking_passengers' => $this->deleteByIds('booking_passengers', 'booking_id', $bookingIds),
                'customer_timeline_events' => $this->deleteWhere('customer_timeline_events', 'customer_id', $customerId),
                'customer_follow_ups' => $this->deleteWhere('customer_follow_ups', 'customer_id', $customerId),
                'esign_document_attachments' => $this->deleteByIds('esign_document_attachments', 'esign_document_id', $esignIds),
                'whatsapp_messages' => $this->deleteByIds('whatsapp_messages', 'conversation_id', $conversationIds),
                'whatsapp_conversations' => $this->deleteByIds('whatsapp_conversations', 'id', $conversationIds),
            ];

            $anonymised = [
                'bookings' => $this->updateByIds('bookings', 'id', $bookingIds, [
                    'customer_id' => null,
                    'customer_name' => 'Erased Customer '.substr($reference, 0, 10),
                    'customer_phone' => null,
                    'phone_no' => null,
                    'customer_email' => null,
                    'email' => null,
                    'customer_address' => null,
                    'customer_city' => null,
                    'postal_code' => null,
                    'passenger_first_name' => null,
                    'passenger_middle_name' => null,
                    'passenger_surname' => null,
                    'passenger_dob' => null,
                    'passenger_rows' => null,
                    'booking_note' => null,
                    'pnr_details' => null,
                    'service_documents_note' => null,
                    'updated_at' => now(),
                ]),
                'booking_payment_rows' => $this->updateByIds('booking_payment_rows', 'booking_id', $bookingIds, [
                    'card_holder_name' => null,
                    'card_last4' => null,
                    'reference_note' => null,
                    'payment_reference' => null,
                    'updated_at' => now(),
                ]),
                'payments' => $this->updateByIds('payments', 'id', $paymentIds, [
                    'customer_id' => null,
                    'customer_name' => 'Erased Customer '.substr($reference, 0, 10),
                    'customer_phone' => null,
                    'customer_email' => null,
                    'customer_address' => null,
                    'customer_city' => null,
                    'passport_no' => null,
                    'passenger_rows' => null,
                    'updated_at' => now(),
                ]),
                'booking_receipts' => $this->updateByIds('booking_receipts', 'id', $receiptIds, [
                    'customer_id' => null,
                    'pdf_path' => null,
                    'generation_error' => 'Personalised PDF removed after privacy erasure.',
                    'updated_at' => now(),
                ]),
                'payment_link_requests' => $this->updateByIds('payment_link_requests', 'id', $paymentLinkIds, [
                    'customer_name' => 'Erased Customer',
                    'customer_email' => null,
                    'customer_phone' => null,
                    'description' => null,
                    'agent_note' => null,
                    'finance_note' => null,
                    'updated_at' => now(),
                ]),
                'esign_documents' => $this->updateByIds('esign_documents', 'id', $esignIds, [
                    'customer_id' => null,
                    'recipient_name' => 'Erased Customer',
                    'recipient_email' => null,
                    'recipient_note' => null,
                    'signing_token' => null,
                    'signing_url' => null,
                    'source_pdf_path' => null,
                    'signed_pdf_path' => null,
                    'provider_payload' => null,
                    'last_email_error' => null,
                    'updated_at' => now(),
                ]),
                'crm_leads' => $this->updateByIds('crm_leads', 'id', $leadIds, [
                    'name' => 'Erased Lead '.substr($reference, 0, 10),
                    'phone' => null,
                    'email' => null,
                    'company' => null,
                    'notes' => null,
                    'updated_at' => now(),
                ]),
                'crm_tasks' => $this->updateByIds('crm_tasks', 'id', $taskIds, [
                    'customer_id' => null,
                    'related_to' => 'Erased Customer '.substr($reference, 0, 10),
                    'title' => 'Customer follow-up removed',
                    'updated_at' => now(),
                ]),
                'user_consents' => $this->updateWhere('user_consents', 'customer_id', $customerId, [
                    'customer_id' => null,
                    'ip_address' => null,
                    'user_agent' => null,
                    'metadata' => json_encode(['subject_reference' => $reference]),
                    'updated_at' => now(),
                ]),
            ];

            $this->redactAccessLogs($customerId, $bookingIds, $reference);
            $this->redactGeneralAudit($customerId, $bookingIds, $leadIds);

            DB::table('crm_customers')->where('id', $customerId)->delete();

            $summary = [
                'subject_reference' => $reference,
                'files_removed' => $filesRemoved,
                'rows_removed' => $removed,
                'rows_anonymised' => $anonymised,
            ];

            GdprErasureRequest::create([
                'customer_id' => null,
                'subject_reference' => $reference,
                'requested_by' => $actorId,
                'status' => 'completed',
                'reason' => $reason,
                'result_summary' => $summary,
                'requested_at' => now(),
                'completed_at' => now(),
            ]);

            return $summary;
        }, 3);
    }

    private function findCustomer(int $customerId): array
    {
        if (! Schema::hasTable('crm_customers')) {
            throw new RuntimeException('Customer table is unavailable.');
        }

        $customer = (array) DB::table('crm_customers')->where('id', $customerId)->first();
        if ($customer === []) {
            throw new RuntimeException('Customer not found.');
        }

        return $customer;
    }

    private function bookingIds(int $customerId, array $customer): array
    {
        if (! Schema::hasTable('bookings')) {
            return [];
        }

        $query = DB::table('bookings');
        if (Schema::hasColumn('bookings', 'customer_id')) {
            $query->where('customer_id', $customerId);
        } elseif (Schema::hasColumn('bookings', 'customer_email') && filled($customer['email'] ?? null)) {
            $query->whereRaw('LOWER(customer_email) = ?', [mb_strtolower((string) $customer['email'])]);
        } elseif (Schema::hasColumn('bookings', 'customer_phone') && filled($customer['phone'] ?? null)) {
            $query->where('customer_phone', $customer['phone']);
        } else {
            return [];
        }

        return $this->integerIds($query->pluck('id'));
    }

    private function bookingNumbers(array $bookingIds): array
    {
        if ($bookingIds === [] || ! Schema::hasTable('bookings') || ! Schema::hasColumn('bookings', 'booking_no')) {
            return [];
        }

        return DB::table('bookings')->whereIn('id', $bookingIds)->pluck('booking_no')->filter()->values()->all();
    }

    private function leadIds(array $bookingIds, array $customer): array
    {
        $ids = collect();
        if ($bookingIds !== [] && Schema::hasTable('bookings') && Schema::hasColumn('bookings', 'lead_id')) {
            $ids = $ids->merge(DB::table('bookings')->whereIn('id', $bookingIds)->pluck('lead_id'));
        }
        if (Schema::hasTable('crm_leads') && filled($customer['email'] ?? null) && Schema::hasColumn('crm_leads', 'email')) {
            $ids = $ids->merge(DB::table('crm_leads')->whereRaw('LOWER(email) = ?', [mb_strtolower((string) $customer['email'])])->pluck('id'));
        }
        if (Schema::hasTable('crm_leads') && filled($customer['phone'] ?? null) && Schema::hasColumn('crm_leads', 'phone')) {
            $ids = $ids->merge(DB::table('crm_leads')->where('phone', $customer['phone'])->pluck('id'));
        }

        return $this->integerIds($ids);
    }

    private function paymentIds(int $customerId, array $bookingIds, array $bookingNumbers): array
    {
        if (! Schema::hasTable('payments')) {
            return [];
        }

        $ids = collect();
        if (Schema::hasColumn('payments', 'customer_id')) {
            $ids = $ids->merge(DB::table('payments')->where('customer_id', $customerId)->pluck('id'));
        }
        if ($bookingIds !== [] && Schema::hasColumn('payments', 'booking_id')) {
            $ids = $ids->merge(DB::table('payments')->whereIn('booking_id', $bookingIds)->pluck('id'));
        }
        if ($bookingNumbers !== [] && Schema::hasColumn('payments', 'booking_no')) {
            $ids = $ids->merge(DB::table('payments')->whereIn('booking_no', $bookingNumbers)->pluck('id'));
        }

        return $this->integerIds($ids);
    }

    private function paymentLinkIds(int $customerId, array $bookingIds, array $bookingNumbers, array $customer): array
    {
        if (! Schema::hasTable('payment_link_requests')) {
            return [];
        }

        $ids = collect();
        if (Schema::hasColumn('payment_link_requests', 'customer_id')) {
            $ids = $ids->merge(DB::table('payment_link_requests')->where('customer_id', $customerId)->pluck('id'));
        }
        if ($bookingIds !== [] && Schema::hasColumn('payment_link_requests', 'booking_id')) {
            $ids = $ids->merge(DB::table('payment_link_requests')->whereIn('booking_id', $bookingIds)->pluck('id'));
        }
        if ($bookingNumbers !== [] && Schema::hasColumn('payment_link_requests', 'booking_no')) {
            $ids = $ids->merge(DB::table('payment_link_requests')->whereIn('booking_no', $bookingNumbers)->pluck('id'));
        }
        if (filled($customer['email'] ?? null) && Schema::hasColumn('payment_link_requests', 'customer_email')) {
            $ids = $ids->merge(DB::table('payment_link_requests')->whereRaw('LOWER(customer_email) = ?', [mb_strtolower((string) $customer['email'])])->pluck('id'));
        }

        return $this->integerIds($ids);
    }

    private function receiptIds(int $customerId, array $bookingIds): array
    {
        if (! Schema::hasTable('booking_receipts')) {
            return [];
        }

        $ids = collect();
        if (Schema::hasColumn('booking_receipts', 'customer_id')) {
            $ids = $ids->merge(DB::table('booking_receipts')->where('customer_id', $customerId)->pluck('id'));
        }
        if ($bookingIds !== [] && Schema::hasColumn('booking_receipts', 'booking_id')) {
            $ids = $ids->merge(DB::table('booking_receipts')->whereIn('booking_id', $bookingIds)->pluck('id'));
        }

        return $this->integerIds($ids);
    }

    private function esignIds(array $bookingIds, int $customerId, array $customer): array
    {
        if (! Schema::hasTable('esign_documents')) {
            return [];
        }

        $ids = collect();
        if (Schema::hasColumn('esign_documents', 'customer_id')) {
            $ids = $ids->merge(DB::table('esign_documents')->where('customer_id', $customerId)->pluck('id'));
        }
        if ($bookingIds !== [] && Schema::hasColumn('esign_documents', 'booking_id')) {
            $ids = $ids->merge(DB::table('esign_documents')->whereIn('booking_id', $bookingIds)->pluck('id'));
        }
        if (filled($customer['email'] ?? null) && Schema::hasColumn('esign_documents', 'recipient_email')) {
            $ids = $ids->merge(DB::table('esign_documents')->whereRaw('LOWER(recipient_email) = ?', [mb_strtolower((string) $customer['email'])])->pluck('id'));
        }

        return $this->integerIds($ids);
    }

    private function conversationIds(int $customerId, array $customer): array
    {
        if (! Schema::hasTable('whatsapp_conversations')) {
            return [];
        }

        $ids = collect();
        if (Schema::hasColumn('whatsapp_conversations', 'customer_id')) {
            $ids = $ids->merge(DB::table('whatsapp_conversations')->where('customer_id', $customerId)->pluck('id'));
        }
        foreach (['phone', 'customer_phone', 'wa_id'] as $column) {
            if (filled($customer['phone'] ?? null) && Schema::hasColumn('whatsapp_conversations', $column)) {
                $ids = $ids->merge(DB::table('whatsapp_conversations')->where($column, $customer['phone'])->pluck('id'));
            }
        }

        return $this->integerIds($ids);
    }

    private function removeFiles(array $documentIds, array $esignIds, array $receiptIds): int
    {
        $paths = collect();
        if ($documentIds !== [] && Schema::hasTable('customer_documents')) {
            $paths = $paths->merge(DB::table('customer_documents')->whereIn('id', $documentIds)->pluck('file_path'));
        }
        if ($documentIds !== [] && Schema::hasTable('customer_document_versions')) {
            $paths = $paths->merge(DB::table('customer_document_versions')->whereIn('customer_document_id', $documentIds)->pluck('file_path'));
        }
        if ($esignIds !== [] && Schema::hasTable('esign_documents')) {
            $paths = $paths->merge(DB::table('esign_documents')->whereIn('id', $esignIds)->pluck('source_pdf_path'));
            $paths = $paths->merge(DB::table('esign_documents')->whereIn('id', $esignIds)->pluck('signed_pdf_path'));
        }
        if ($esignIds !== [] && Schema::hasTable('esign_document_attachments')) {
            $paths = $paths->merge(DB::table('esign_document_attachments')->whereIn('esign_document_id', $esignIds)->pluck('file_path'));
        }
        if ($receiptIds !== [] && Schema::hasTable('booking_receipts')) {
            $paths = $paths->merge(DB::table('booking_receipts')->whereIn('id', $receiptIds)->pluck('pdf_path'));
        }

        $removed = 0;
        foreach ($paths->filter()->unique() as $path) {
            if (Storage::disk('local')->exists($path)) {
                Storage::disk('local')->delete($path);
                $removed++;
            }
        }

        return $removed;
    }

    private function redactAccessLogs(int $customerId, array $bookingIds, string $reference): void
    {
        if (! Schema::hasTable('personal_data_access_logs')) {
            return;
        }

        DB::table('personal_data_access_logs')
            ->where(function ($query) use ($customerId, $bookingIds): void {
                $query->where(function ($customer) use ($customerId): void {
                    $customer->where('subject_type', 'customer')->where('subject_id', $customerId);
                });
                if ($bookingIds !== []) {
                    $query->orWhere(function ($booking) use ($bookingIds): void {
                        $booking->where('subject_type', 'booking')->whereIn('subject_id', $bookingIds);
                    });
                }
            })
            ->update([
                'subject_id' => null,
                'metadata' => json_encode(['subject_reference' => $reference]),
            ]);
    }

    private function redactGeneralAudit(int $customerId, array $bookingIds, array $leadIds): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        DB::table('audit_logs')
            ->where(function ($query) use ($customerId, $bookingIds, $leadIds): void {
                $query->where(function ($customer) use ($customerId): void {
                    $customer->where('auditable_type', 'crm_customers')->where('auditable_id', $customerId);
                });
                if ($bookingIds !== []) {
                    $query->orWhere(function ($booking) use ($bookingIds): void {
                        $booking->where('auditable_type', 'bookings')->whereIn('auditable_id', $bookingIds);
                    });
                }
                if ($leadIds !== []) {
                    $query->orWhere(function ($lead) use ($leadIds): void {
                        $lead->where('auditable_type', 'crm_leads')->whereIn('auditable_id', $leadIds);
                    });
                }
            })
            ->update([
                'old_values' => json_encode(['redacted' => true]),
                'new_values' => json_encode(['redacted' => true]),
                'updated_at' => now(),
            ]);
    }

    private function updateByIds(string $table, string $column, array $ids, array $values): int
    {
        if ($ids === [] || ! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }

        $payload = array_intersect_key($values, array_flip(Schema::getColumnListing($table)));

        return $payload === [] ? 0 : DB::table($table)->whereIn($column, $ids)->update($payload);
    }

    private function updateWhere(string $table, string $column, int $value, array $values): int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }

        $payload = array_intersect_key($values, array_flip(Schema::getColumnListing($table)));

        return $payload === [] ? 0 : DB::table($table)->where($column, $value)->update($payload);
    }

    private function idsWhere(string $table, string $column, int $value): array
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return [];
        }

        return $this->integerIds(DB::table($table)->where($column, $value)->pluck('id'));
    }

    private function countWhere(string $table, string $column, int $value): int
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, $column)
            ? DB::table($table)->where($column, $value)->count()
            : 0;
    }

    private function countByIds(string $table, string $column, array $ids): int
    {
        return $ids !== [] && Schema::hasTable($table) && Schema::hasColumn($table, $column)
            ? DB::table($table)->whereIn($column, $ids)->count()
            : 0;
    }

    private function deleteWhere(string $table, string $column, int $value): int
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, $column)
            ? DB::table($table)->where($column, $value)->delete()
            : 0;
    }

    private function deleteByIds(string $table, string $column, array $ids): int
    {
        return $ids !== [] && Schema::hasTable($table) && Schema::hasColumn($table, $column)
            ? DB::table($table)->whereIn($column, $ids)->delete()
            : 0;
    }

    private function integerIds(Collection $ids): array
    {
        return $ids->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }
}
