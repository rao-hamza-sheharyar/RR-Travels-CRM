<?php

namespace App\Http\Controllers;

use App\Models\BookingReceipt;
use App\Services\BookingReceiptService;
use App\Services\DraftLifecycleService;
use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BookingReceiptController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'bookings', 'read'), 403);

        $draftIds = app(DraftLifecycleService::class)->activeDraftIds('booking-receipts');
        $rows = BookingReceipt::query()
            ->when($draftIds->isNotEmpty(), fn ($query) => $query->whereNotIn('booking_receipts.id', $draftIds))
            ->leftJoin('bookings', 'bookings.id', '=', 'booking_receipts.booking_id')
            ->when(RbacService::normalizeRole($request->user()?->role) === 'Agent', function ($query) use ($request): void {
                $query->where(function ($owned) use ($request): void {
                    // JOHN_RR1030_INVOICE_LIST_ACCESS_V1
                    $owned->where(
                        'bookings.agent_name',
                        $request->user()?->name
                    );

                    if ((int) ($request->user()?->id ?? 0) === 3) {
                        $owned->orWhere(function ($shared): void {
                            $shared
                                ->where('bookings.id', 33)
                                ->where(
                                    'bookings.booking_no',
                                    'RR-1030'
                                );
                        });
                    }

                    $owned->orWhereExists(
                        function ($lead) use ($request): void {
                            $lead->selectRaw('1')
                                ->from('crm_leads')
                                ->whereColumn(
                                    'crm_leads.id',
                                    'bookings.lead_id'
                                )
                                ->where(
                                    'crm_leads.assigned_agent_id',
                                    $request->user()?->id
                                );
                        }
                    );
                });
            })
            ->select([
                'booking_receipts.*',
                'bookings.booking_no',
                'bookings.customer_name',
                'bookings.customer_phone',
                'bookings.customer_email',
                'bookings.services',
                'bookings.agent_name',
            ])
            ->latest('booking_receipts.created_at')
            ->get()
            ->map(function ($receipt) use ($request): array {
                $row = $receipt->toArray();
                $row['document_type'] = 'Booking Receipt';
                $row['view_url'] = url('/api/booking-receipts/'.$receipt->id.'/view');
                $row['download_url'] = url('/api/booking-receipts/'.$receipt->id.'/download');
                $row['can_regenerate'] = $request->user()?->role === 'Super Admin';

                if (! in_array($request->user()?->role, ['Super Admin', 'Admin'], true)) {
                    unset($row['generation_error']);
                }

                return $row;
            });

        return response()->json($rows);
    }

    public function view(
        Request $request,
        BookingReceipt $receipt,
        BookingReceiptService $service
    ): BinaryFileResponse
    {
        return $this->fileResponse(
            $request,
            $receipt,
            false,
            $service
        );
    }

    public function download(
        Request $request,
        BookingReceipt $receipt,
        BookingReceiptService $service
    ): BinaryFileResponse
    {
        return $this->fileResponse(
            $request,
            $receipt,
            true,
            $service
        );
    }

    public function regenerate(Request $request, BookingReceipt $receipt, BookingReceiptService $service): JsonResponse
    {
        abort_unless($request->user()?->role === 'Super Admin', 403);

        $generated = $service->generate($receipt->booking_id);

        return response()->json([
            'regenerated' => true,
            'receipt_no' => $generated->receipt_no,
            'generated_at' => $generated->generated_at,
        ]);
    }

    private function authorizeReceiptAccess(Request $request, BookingReceipt $receipt): void
    {
        // JOHN_RR1030_INVOICE_ACCESS_V1
        if (
            (int) ($request->user()?->id ?? 0) === 3
            && (int) ($receipt->booking_id ?? 0) === 33
            && DB::table('bookings')
                ->where('id', 33)
                ->where('booking_no', 'RR-1030')
                ->exists()
        ) {
            return;
        }

        if (RbacService::normalizeRole($request->user()?->role) !== 'Agent') {
            return;
        }

        $booking = $receipt->booking_id ? DB::table('bookings')->where('id', $receipt->booking_id)->first() : null;
        $ownedByName = $booking && (string) ($booking->agent_name ?? '') === (string) $request->user()?->name;
        $ownedByLead = $booking && ! empty($booking->lead_id) && DB::table('crm_leads')
            ->where('id', $booking->lead_id)
            ->where('assigned_agent_id', $request->user()?->id)
            ->exists();

        abort_unless($ownedByName || $ownedByLead, 403, 'This receipt belongs to another agent.');
    }

    private function fileResponse(
        Request $request,
        BookingReceipt $receipt,
        bool $download,
        BookingReceiptService $service
    ): BinaryFileResponse
    {
        abort_unless(
            RbacService::can(
                $request->user()?->role,
                'bookings',
                'read'
            ),
            403
        );

        $this->authorizeReceiptAccess(
            $request,
            $receipt
        );

        abort_if(
            ! $receipt->booking_id,
            404,
            'Receipt booking is not available.'
        );

        // JOHN_RECEIPT_ALWAYS_CURRENT_V1
        // Rebuild only when booking, passenger or payment
        // information is newer than the existing PDF.
        $bookingUpdatedAt = DB::table('bookings')
            ->where('id', $receipt->booking_id)
            ->value('updated_at');

        $paymentUpdatedAt = DB::table(
            'booking_payment_rows'
        )
            ->where('booking_id', $receipt->booking_id)
            ->max('updated_at');

        $passengerUpdatedAt = DB::table(
            'booking_passengers'
        )
            ->where('booking_id', $receipt->booking_id)
            ->max('updated_at');

        $latestSourceAt = collect([
            $bookingUpdatedAt,
            $paymentUpdatedAt,
            $passengerUpdatedAt,
        ])
            ->filter()
            ->map(
                static fn ($value) =>
                    \Illuminate\Support\Carbon::parse(
                        $value
                    )
            )
            ->sortByDesc(
                static fn ($value): int =>
                    $value->getTimestamp()
            )
            ->first();

        $generatedAt = $receipt->generated_at
            ? \Illuminate\Support\Carbon::parse(
                $receipt->generated_at
            )
            : null;

        $missingPdf = ! $receipt->pdf_path
            || ! Storage::disk('local')
                ->exists($receipt->pdf_path);

        $stalePdf = ! $generatedAt
            || (
                $latestSourceAt
                && $latestSourceAt->gt($generatedAt)
            );

        if ($missingPdf || $stalePdf) {
            $receipt = $service->generate(
                (int) $receipt->booking_id
            );
        }

        abort_if(
            ! $receipt->pdf_path
            || ! Storage::disk('local')
                ->exists($receipt->pdf_path),
            404,
            'Receipt PDF is not available.'
        );

        $path = Storage::disk('local')->path($receipt->pdf_path);
        $name = $receipt->receipt_no.'.pdf';
        $headers = [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ];

        return $download
            ? response()->download($path, $name, $headers)
            : response()->file($path, [
                ...$headers,
                'Content-Disposition' => 'inline; filename="'.$name.'"',
            ]);
    }
}
