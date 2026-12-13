<?php

namespace App\Http\Middleware;

use App\Services\BookingDocumentService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RefreshBookingDocumentsAfterUpdate
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $this->shouldRefresh($request, $response)) {
            return $response;
        }

        $bookingId = (int) $request->route('id');

        try {
            $documents = app(BookingDocumentService::class)->ensureForBooking($bookingId);

            return $this->appendJson($response, [
                'documents_synced' => true,
                'receipt_id' => $documents['pending_receipt_id'] ?? null,
                'receipt_no' => $documents['receipt_no'] ?? null,
                'invoice_payment_id' => $documents['invoice_payment_id'] ?? null,
                'invoice_no' => $documents['invoice_no'] ?? null,
            ]);
        } catch (Throwable $exception) {
            Log::error('Booking receipt and invoice refresh failed after booking update.', [
                'booking_id' => $bookingId,
                'user_id' => $request->user()?->id,
                'message' => $exception->getMessage(),
            ]);

            return $this->appendJson($response, [
                'documents_synced' => false,
                'document_warning' => 'Booking was updated, but its receipt/invoice could not be refreshed automatically. A Super Admin can repair the booking documents.',
            ]);
        }
    }

    private function shouldRefresh(Request $request, Response $response): bool
    {
        return in_array($request->method(), ['PATCH', 'PUT'], true)
            && (string) $request->route('resource') === 'bookings'
            && (int) $request->route('id') > 0
            && $response->getStatusCode() >= 200
            && $response->getStatusCode() < 300;
    }

    private function appendJson(Response $response, array $values): Response
    {
        if (! $response instanceof JsonResponse) {
            return $response;
        }

        $payload = $response->getData(true);
        $response->setData([
            ...(is_array($payload) ? $payload : []),
            ...$values,
        ]);

        return $response;
    }
}
