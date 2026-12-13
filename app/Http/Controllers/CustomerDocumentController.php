<?php

namespace App\Http\Controllers;

use App\Models\CustomerTimelineEvent;
use App\Services\AuditLogger;
use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class CustomerDocumentController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request, int $customerId): JsonResponse
    {
        $this->authorizeCustomerAccess($request, $customerId);

        return response()->json(DB::table('customer_documents')
            ->where('customer_id', $customerId)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($document) => $this->formatDocument((array) $document)));
    }

    public function vault(Request $request): JsonResponse
    {
        $type = (string) $request->query('type', '');
        $customer = (string) $request->query('customer', '');

        $documents = DB::table('customer_documents')
            ->leftJoin('crm_customers', 'crm_customers.id', '=', 'customer_documents.customer_id')
            ->select('customer_documents.*', 'crm_customers.name as customer_name', 'crm_customers.phone as customer_phone', 'crm_customers.email as customer_email')
            ->when($type !== '', fn ($query) => $query->where('customer_documents.document_type', $type))
            ->when($customer !== '', function ($query) use ($customer): void {
                $like = '%'.$customer.'%';
                $query->where(function ($inner) use ($like): void {
                    $inner->where('crm_customers.name', 'like', $like)
                        ->orWhere('crm_customers.phone', 'like', $like)
                        ->orWhere('crm_customers.email', 'like', $like)
                        ->orWhere('customer_documents.title', 'like', $like)
                        ->orWhere('customer_documents.original_name', 'like', $like);
                });
            })
            ->when(! $this->canAccessAllDocuments($request), fn ($query) => $this->scopeDocumentsForUser($query, $request))
            ->orderByDesc('customer_documents.updated_at')
            ->limit(500)
            ->get()
            ->map(fn ($document) => $this->formatDocument((array) $document));

        return response()->json($documents);
    }

    public function centralStore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:crm_customers,id'],
            'document_type' => ['required', Rule::in(['Passport', 'CNIC', 'Visa Documents', 'Ticket PDFs', 'Hotel Vouchers'])],
            'title' => ['nullable', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'document' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx'],
        ]);

        $this->authorizeCustomerAccess($request, (int) $data['customer_id'], 'create');

        return $this->storeForCustomer($request, (int) $data['customer_id'], $data);
    }

    public function store(Request $request, int $customerId): JsonResponse
    {
        abort_if(! DB::table('crm_customers')->where('id', $customerId)->exists(), 404, 'Customer not found.');
        $this->authorizeCustomerAccess($request, $customerId, 'create');

        $data = $request->validate([
            'document_type' => ['required', Rule::in(['Passport', 'CNIC', 'Visa Documents', 'Ticket PDFs', 'Hotel Vouchers'])],
            'title' => ['nullable', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'document' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx'],
        ]);

        return $this->storeForCustomer($request, $customerId, $data);
    }

    public function replace(Request $request, int $documentId): JsonResponse
    {
        $document = (array) DB::table('customer_documents')->find($documentId);
        abort_if(! $document, 404, 'Document not found.');
        $this->authorizeDocumentAccess($request, $document, 'update');

        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
            'document' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx'],
        ]);

        $this->ensureOriginalVersion($documentId, $document);
        $version = $this->nextVersion($documentId);
        $file = $request->file('document');
        $path = $file->store('customer-documents/'.$document['customer_id'], 'local');

        DB::table('customer_document_versions')->insert([
            'customer_document_id' => $documentId,
            'version' => $version,
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize() ?: 0,
            'notes' => $data['notes'] ?? null,
            'uploaded_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $old = $document;
        DB::table('customer_documents')->where('id', $documentId)->update([
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize() ?: 0,
            'notes' => $data['notes'] ?? $document['notes'],
            'current_version' => $version,
            'updated_at' => now(),
        ]);

        $updated = (array) DB::table('customer_documents')->find($documentId);
        CustomerTimelineEvent::create([
            'customer_id' => $document['customer_id'],
            'user_id' => $request->user()?->id,
            'event_type' => 'document_updated',
            'title' => $document['document_type'].' updated',
            'description' => 'Version '.$version.' uploaded: '.$file->getClientOriginalName(),
            'metadata' => ['document_id' => $documentId, 'version' => $version],
        ]);
        $this->audit->log($request, 'customer_document.version_created', 'customer_documents', $documentId, $old, $updated);

        return response()->json($this->formatDocument($updated));
    }

    public function versions(Request $request, int $documentId): JsonResponse
    {
        $document = (array) DB::table('customer_documents')->find($documentId);
        abort_if(! $document, 404, 'Document not found.');
        $this->authorizeDocumentAccess($request, $document);

        $versions = DB::table('customer_document_versions')
            ->leftJoin('users', 'users.id', '=', 'customer_document_versions.uploaded_by')
            ->where('customer_document_id', $documentId)
            ->select('customer_document_versions.*', 'users.name as uploaded_by_name')
            ->orderByDesc('version')
            ->get()
            ->map(fn ($version) => $this->formatVersion((array) $version))
            ->values();

        if ($versions->isEmpty()) {
            $versions->push([
                'id' => null,
                'version' => (int) ($document['current_version'] ?? 1),
                'original_name' => $document['original_name'],
                'mime_type' => $document['mime_type'],
                'size' => $document['size'],
                'size_label' => $this->sizeLabel((int) ($document['size'] ?? 0)),
                'notes' => $document['notes'],
                'uploaded_by_name' => null,
                'created_at' => $document['created_at'],
                'preview_url' => route('documents.preview', ['documentId' => $documentId]),
                'download_url' => route('documents.download', ['documentId' => $documentId]),
            ]);
        }

        return response()->json($versions);
    }

    public function preview(Request $request, int $documentId)
    {
        $document = (array) DB::table('customer_documents')->find($documentId);
        abort_if(! $document, 404, 'Document not found.');
        $this->authorizeDocumentAccess($request, $document);

        return $this->streamFile($document['file_path'], $document['mime_type'] ?? 'application/octet-stream', $document['original_name'], false);
    }

    public function download(Request $request, int $documentId)
    {
        $document = (array) DB::table('customer_documents')->find($documentId);
        abort_if(! $document, 404, 'Document not found.');
        $this->authorizeDocumentAccess($request, $document);

        return $this->streamFile($document['file_path'], $document['mime_type'] ?? 'application/octet-stream', $document['original_name'], true);
    }

    public function previewVersion(Request $request, int $versionId)
    {
        $version = (array) DB::table('customer_document_versions')->find($versionId);
        abort_if(! $version, 404, 'Version not found.');
        $document = (array) DB::table('customer_documents')->find($version['customer_document_id']);
        abort_if(! $document, 404, 'Document not found.');
        $this->authorizeDocumentAccess($request, $document);

        return $this->streamFile($version['file_path'], $version['mime_type'] ?? 'application/octet-stream', $version['original_name'], false);
    }

    public function downloadVersion(Request $request, int $versionId)
    {
        $version = (array) DB::table('customer_document_versions')->find($versionId);
        abort_if(! $version, 404, 'Version not found.');
        $document = (array) DB::table('customer_documents')->find($version['customer_document_id']);
        abort_if(! $document, 404, 'Document not found.');
        $this->authorizeDocumentAccess($request, $document);

        return $this->streamFile($version['file_path'], $version['mime_type'] ?? 'application/octet-stream', $version['original_name'], true);
    }

    private function storeForCustomer(Request $request, int $customerId, array $data): JsonResponse
    {
        $file = $request->file('document');
        $path = $file->store('customer-documents/'.$customerId, 'local');

        $id = DB::table('customer_documents')->insertGetId([
            'customer_id' => $customerId,
            'document_type' => $data['document_type'],
            'title' => $data['title'] ?: $data['document_type'],
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize() ?: 0,
            'notes' => $data['notes'] ?? null,
            'current_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('customer_document_versions')->insert([
            'customer_document_id' => $id,
            'version' => 1,
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize() ?: 0,
            'notes' => $data['notes'] ?? null,
            'uploaded_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $document = (array) DB::table('customer_documents')->find($id);
        CustomerTimelineEvent::create([
            'customer_id' => $customerId,
            'user_id' => $request->user()?->id,
            'event_type' => 'document_uploaded',
            'title' => $data['document_type'].' uploaded',
            'description' => $document['original_name'],
            'metadata' => ['document_id' => $id],
        ]);
        $this->audit->log($request, 'customer_document.created', 'customer_documents', $id, null, $document);

        return response()->json($this->formatDocument($document), 201);
    }

    public function destroy(Request $request, int $customerId, int $documentId): JsonResponse
    {
        abort_unless(RbacService::normalizeRole($request->user()?->role) === 'Super Admin', 403, 'Only Super Admin can permanently delete CRM data.');
        $document = (array) DB::table('customer_documents')
            ->where('customer_id', $customerId)
            ->where('id', $documentId)
            ->first();

        abort_if(! $document, 404, 'Document not found.');

        $versions = DB::table('customer_document_versions')->where('customer_document_id', $documentId)->get();
        foreach ($versions as $version) {
            $this->deleteStoredFile((string) $version->file_path);
        }
        $this->deleteStoredFile((string) $document['file_path']);
        DB::table('customer_documents')->where('id', $documentId)->delete();
        $this->audit->log($request, 'customer_document.deleted', 'customer_documents', $documentId, $document, null);

        return response()->json(['deleted' => true]);
    }

    private function formatDocument(array $document): array
    {
        return [
            ...$document,
            'url' => null,
            'preview_url' => route('documents.preview', ['documentId' => $document['id']]),
            'download_url' => route('documents.download', ['documentId' => $document['id']]),
            'size_label' => $this->sizeLabel((int) ($document['size'] ?? 0)),
            'can_preview' => str_starts_with((string) ($document['mime_type'] ?? ''), 'image/') || ($document['mime_type'] ?? '') === 'application/pdf',
        ];
    }

    private function formatVersion(array $version): array
    {
        return [
            ...$version,
            'preview_url' => route('documents.versions.preview', ['versionId' => $version['id']]),
            'download_url' => route('documents.versions.download', ['versionId' => $version['id']]),
            'size_label' => $this->sizeLabel((int) ($version['size'] ?? 0)),
        ];
    }

    private function streamFile(string $path, string $mimeType, string $name, bool $download)
    {
        $disk = Storage::disk('local')->exists($path) ? Storage::disk('local') : Storage::disk('public');
        abort_unless($disk->exists($path), 404, 'File not found.');

        return Response::make($disk->get($path), 200, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="'.addslashes($name).'"',
        ]);
    }

    private function nextVersion(int $documentId): int
    {
        return ((int) DB::table('customer_document_versions')
            ->where('customer_document_id', $documentId)
            ->max('version')) + 1;
    }

    private function ensureOriginalVersion(int $documentId, array $document): void
    {
        $exists = DB::table('customer_document_versions')
            ->where('customer_document_id', $documentId)
            ->exists();

        if ($exists) {
            return;
        }

        DB::table('customer_document_versions')->insert([
            'customer_document_id' => $documentId,
            'version' => 1,
            'file_path' => $document['file_path'],
            'original_name' => $document['original_name'],
            'mime_type' => $document['mime_type'],
            'size' => $document['size'] ?? 0,
            'notes' => $document['notes'] ?? null,
            'uploaded_by' => null,
            'created_at' => $document['created_at'] ?? now(),
            'updated_at' => $document['updated_at'] ?? now(),
        ]);
    }

    private function authorizeDocumentAccess(Request $request, array $document, string $action = 'read'): void
    {
        $this->authorizeCustomerAccess($request, (int) $document['customer_id'], $action);
    }

    private function authorizeCustomerAccess(Request $request, int $customerId, string $action = 'read'): void
    {
        $user = $request->user();
        abort_unless($user, 401);
        abort_if(! DB::table('crm_customers')->where('id', $customerId)->exists(), 404, 'Customer not found.');

        if ($this->canAccessAllDocuments($request)) {
            return;
        }

        if ($user->isFinance()) {
            abort_unless($this->financeCanAccessCustomer($customerId), 403, 'Customer document access denied.');
            return;
        }

        if ($user->isAgent()) {
            abort_unless($this->agentCanAccessCustomer($customerId, (int) $user->id, (string) $user->name), 403, 'Customer document access denied.');
            return;
        }

        abort(403, 'Customer document access denied.');
    }

    private function canAccessAllDocuments(Request $request): bool
    {
        return in_array(RbacService::normalizeRole($request->user()?->role), ['Super Admin', 'Admin', 'Manager', 'Visa Officer'], true);
    }

    private function scopeDocumentsForUser($query, Request $request): void
    {
        $user = $request->user();
        if (! $user) {
            $query->whereRaw('1 = 0');
            return;
        }

        if ($user->isFinance()) {
            $query->whereExists(function ($exists): void {
                $exists->selectRaw('1')
                    ->from('bookings')
                    ->whereColumn('bookings.customer_id', 'customer_documents.customer_id');
            });
            return;
        }

        if ($user->isAgent()) {
            $query->where(function ($owned) use ($user): void {
                $owned->whereExists(function ($exists) use ($user): void {
                    $exists->selectRaw('1')
                        ->from('crm_leads')
                        ->whereColumn('crm_leads.customer_id', 'customer_documents.customer_id')
                        ->where('crm_leads.assigned_agent_id', $user->id);
                })->orWhereExists(function ($exists) use ($user): void {
                    $exists->selectRaw('1')
                        ->from('bookings')
                        ->whereColumn('bookings.customer_id', 'customer_documents.customer_id')
                        ->where(function ($booking) use ($user): void {
                            $booking->where('bookings.agent_name', $user->name);
                            foreach (['agent_id', 'created_by', 'created_by_id', 'user_id'] as $column) {
                                if (Schema::hasColumn('bookings', $column)) {
                                    $booking->orWhere("bookings.{$column}", $user->id);
                                }
                            }
                        });
                });
            });
            return;
        }

        $query->whereRaw('1 = 0');
    }

    private function financeCanAccessCustomer(int $customerId): bool
    {
        return DB::table('bookings')->where('customer_id', $customerId)->exists();
    }

    private function agentCanAccessCustomer(int $customerId, int $userId, string $userName): bool
    {
        if (DB::table('crm_leads')->where('customer_id', $customerId)->where('assigned_agent_id', $userId)->exists()) {
            return true;
        }

        return DB::table('bookings')
            ->where('customer_id', $customerId)
            ->where(function ($query) use ($userId, $userName): void {
                $query->where('agent_name', $userName);
                foreach (['agent_id', 'created_by', 'created_by_id', 'user_id'] as $column) {
                    if (Schema::hasColumn('bookings', $column)) {
                        $query->orWhere($column, $userId);
                    }
                }
            })
            ->exists();
    }

    private function deleteStoredFile(string $path): void
    {
        if ($path === '') {
            return;
        }

        Storage::disk('local')->delete($path);
        Storage::disk('public')->delete($path);
    }

    private function sizeLabel(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1).' MB';
        }

        return max(1, (int) round($bytes / 1024)).' KB';
    }
}
