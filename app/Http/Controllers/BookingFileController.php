<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BookingFileController extends Controller
{
    private const CATEGORIES = [
        'Customer Invoice',
        'Supplier Invoice',
        'Payment Proof',
        'Ticket',
        'Visa Document',
        'Hotel Voucher',
        'Other',
    ];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function index(Request $request, int $bookingId): JsonResponse
    {
        $booking = $this->booking($bookingId);
        $this->authorizeBooking($request, $booking, 'read');

        $files = DB::table('booking_files')
            ->leftJoin('users', 'users.id', '=', 'booking_files.uploaded_by')
            ->where('booking_files.booking_id', $bookingId)

            // LEGACY_EXACT_FILE_DUPLICATE_SUPPRESS_V1_20260919
            ->where(function ($query): void {
                $query
                    ->whereNull('booking_files.notes')
                    ->orWhere(
                        'booking_files.notes',
                        'not like',
                        '%LEGACY_DUPLICATE_SUPPRESSED_V1_20260919%'
                    );
            })

            ->select('booking_files.*', 'users.name as uploaded_by_name')
            ->orderByDesc('booking_files.created_at')
            ->orderByDesc('booking_files.id')
            ->get()
            ->map(fn (object $file): array => $this->formatFile($request, (array) $file))
            ->values();

        return response()->json([
            'booking' => [
                'id' => (int) $booking->id,
                'booking_no' => $booking->booking_no ?? null,
                'customer_name' => $booking->customer_name ?? null,
            ],
            'categories' => self::CATEGORIES,
            'files' => $files,
        ]);
    }

    public function store(Request $request, int $bookingId): JsonResponse
    {
        $booking = $this->booking($bookingId);
        $this->authorizeBooking($request, $booking, 'upload');

        $data = $request->validate([
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'title' => ['nullable', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'file' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv'],
        ]);

        $uploaded = $request->file('file');
        $path = $uploaded->store('booking-files/'.$bookingId, 'local');

        $id = DB::table('booking_files')->insertGetId([
            'booking_id' => $bookingId,
            'customer_id' => $booking->customer_id ?? null,
            'category' => $data['category'],
            'title' => filled($data['title'] ?? null) ? trim((string) $data['title']) : $uploaded->getClientOriginalName(),
            'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
            'file_path' => $path,
            'original_name' => $uploaded->getClientOriginalName(),
            'mime_type' => $uploaded->getMimeType() ?: 'application/octet-stream',
            'size' => (int) ($uploaded->getSize() ?: 0),
            'uploaded_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $record = (array) DB::table('booking_files')->where('id', $id)->first();
        $this->audit->log($request, 'booking_file.created', 'booking_files', $id, null, $record);

        $record['uploaded_by_name'] = $request->user()?->name;

        return response()->json($this->formatFile($request, $record), 201);
    }

    public function preview(Request $request, int $fileId): BinaryFileResponse
    {
        $file = $this->file($fileId);
        $booking = $this->booking((int) $file->booking_id);
        $this->authorizeBooking($request, $booking, 'read');

        return $this->fileResponse($file, false);
    }

    public function download(Request $request, int $fileId): BinaryFileResponse
    {
        $file = $this->file($fileId);
        $booking = $this->booking((int) $file->booking_id);
        $this->authorizeBooking($request, $booking, 'read');

        return $this->fileResponse($file, true);
    }

    public function destroy(Request $request, int $fileId): JsonResponse
    {
        // BOOKING_FILE_OWNER_DELETE_V1_20260911
        $file = $this->file($fileId);

        abort_unless(
            $this->canDeleteFile($request, $file),
            403,
            'You can only delete files you uploaded. Finance, Finance Team, Admin and Super Admin can delete booking files.'
        );

        $booking = $this->booking((int) $file->booking_id);
        $this->authorizeBooking($request, $booking, 'read');
        $before = (array) $file;

        if (filled($file->file_path ?? null)) {
            Storage::disk('local')->delete((string) $file->file_path);
        }

        DB::table('booking_files')->where('id', $fileId)->delete();
        $this->audit->log($request, 'booking_file.deleted', 'booking_files', $fileId, $before, null);

        return response()->json(['deleted' => true]);
    }

    private function booking(int $bookingId): object
    {
        $booking = DB::table('bookings')->where('id', $bookingId)->first();
        abort_if(! $booking, 404, 'Booking not found.');

        return $booking;
    }

    private function file(int $fileId): object
    {
        $file = DB::table('booking_files')->where('id', $fileId)->first();
        abort_if(! $file, 404, 'Booking file not found.');

        return $file;
    }

    private function authorizeBooking(Request $request, object $booking, string $action): void
    {
        $role = RbacService::normalizeRole($request->user()?->role);
        $allowed = $action === 'upload'
            ? RbacService::can($role, 'bookings', 'update') || RbacService::can($role, 'customer.receipt.manage', 'create')
            : RbacService::can($role, 'bookings', 'read') || RbacService::can($role, 'customer.receipt.manage', 'read');

        abort_unless($allowed, 403, 'You do not have permission to access booking files.');

        if ($role !== 'Agent') {
            return;
        }

        abort_unless($this->bookingBelongsToUser($booking, $request), 403, 'This booking belongs to another agent.');
    }

    private function bookingBelongsToUser(object $booking, Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }

        // JOHN_RR1030_FILE_ACCESS_V1
        if (
            (int) $user->id === 3
            && (int) ($booking->id ?? 0) === 33
            && (string) ($booking->booking_no ?? '') === 'RR-1030'
        ) {
            return true;
        }

        if (filled($booking->agent_name ?? null) && (string) $booking->agent_name === (string) $user->name) {
            return true;
        }

        foreach (['agent_id', 'created_by', 'created_by_id', 'user_id', 'assigned_to'] as $column) {
            if (isset($booking->{$column}) && (int) $booking->{$column} === (int) $user->id) {
                return true;
            }
        }

        if (! empty($booking->lead_id)) {
            return DB::table('crm_leads')
                ->where('id', $booking->lead_id)
                ->where('assigned_agent_id', $user->id)
                ->exists();
        }

        return false;
    }

    private function canDeleteFile(Request $request, array|object $file): bool
    {
        $role = RbacService::normalizeRole(
            $request->user()?->role
        );

        // BOOKING_FILE_FINANCE_DELETE_V1_20261007
        if (
            in_array(
                $role,
                [
                    'Super Admin',
                    'Admin',
                    'Finance',
                    'Finance Team',
                ],
                true
            )
        ) {
            return true;
        }

        $userId = (int) (
            $request->user()?->id
            ?? 0
        );

        $uploadedBy = is_array($file)
            ? ($file['uploaded_by'] ?? null)
            : ($file->uploaded_by ?? null);

        return $userId > 0
            && (int) ($uploadedBy ?? 0) === $userId;
    }

    private function formatFile(Request $request, array $file): array
    {
        $mime = strtolower((string) ($file['mime_type'] ?? ''));
        $canPreview = str_starts_with($mime, 'image/') || $mime === 'application/pdf';

        return [
            'id' => (int) $file['id'],
            'booking_id' => (int) $file['booking_id'],
            'category' => $file['category'],
            'title' => $file['title'],
            'notes' => $file['notes'],
            'original_name' => $file['original_name'],
            'mime_type' => $file['mime_type'],
            'size' => (int) ($file['size'] ?? 0),
            'size_label' => $this->sizeLabel((int) ($file['size'] ?? 0)),
            'uploaded_by' => $file['uploaded_by'] ?? null,
            'uploaded_by_name' => $file['uploaded_by_name'] ?? null,
            'created_at' => $file['created_at'] ?? null,
            'can_preview' => $canPreview,
            'can_delete' => $this->canDeleteFile($request, $file),
            'preview_url' => route('booking-files.preview', ['fileId' => $file['id']]),
            'download_url' => route('booking-files.download', ['fileId' => $file['id']]),
        ];
    }

    private function fileResponse(object $file, bool $download): BinaryFileResponse
    {
        abort_if(blank($file->file_path ?? null) || Storage::disk('local')->missing((string) $file->file_path), 404, 'Stored booking file is not available.');

        $path = Storage::disk('local')->path((string) $file->file_path);
        $name = (string) ($file->original_name ?: 'booking-file');
        $headers = [
            'Content-Type' => (string) ($file->mime_type ?: 'application/octet-stream'),
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ];

        return $download
            ? response()->download($path, $name, $headers)
            : response()->file($path, [
                ...$headers,
                'Content-Disposition' => 'inline; filename="'.str_replace('"', '', $name).'"',
            ]);
    }

    private function sizeLabel(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1024 * 1024) {
            return number_format($bytes / 1024, 1).' KB';
        }

        return number_format($bytes / (1024 * 1024), 1).' MB';
    }
}
