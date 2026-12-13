<?php

namespace App\Http\Middleware;

use App\Services\PersonalDataCipher;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class EncryptPersonalDataAtRest
{
    public function __construct(private readonly PersonalDataCipher $cipher)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isRelevant($request)) {
            return $next($request);
        }

        $bookingIds = $this->bookingIds($request);
        $customerIds = $this->customerIds($request);
        $paymentIds = $this->paymentIds($request);
        $submittedPassengers = array_values((array) $request->input('passengers', []));
        $transactional = $this->needsPlaintextTransaction($request);

        if (! $transactional) {
            return $this->decryptJsonResponse($next($request));
        }

        DB::beginTransaction();

        try {
            foreach ($bookingIds as $bookingId) {
                $this->cipher->openBooking($bookingId);
            }
            foreach ($customerIds as $customerId) {
                $this->cipher->openCustomer($customerId);
            }
            foreach ($paymentIds as $paymentId) {
                $this->cipher->openPayment($paymentId);
            }

            $response = $next($request);

            if ($response->getStatusCode() >= 400) {
                DB::rollBack();

                return $this->decryptJsonResponse($response);
            }

            [$responseBookingIds, $responseCustomerIds, $responsePaymentIds] = $this->idsFromResponse($request, $response);
            $bookingIds = array_values(array_unique([...$bookingIds, ...$responseBookingIds]));
            $customerIds = array_values(array_unique([...$customerIds, ...$responseCustomerIds]));
            $paymentIds = array_values(array_unique([...$paymentIds, ...$responsePaymentIds]));

            foreach ($bookingIds as $bookingId) {
                $this->cipher->sealBooking($bookingId, $submittedPassengers);
            }
            foreach ($customerIds as $customerId) {
                $this->cipher->sealCustomer($customerId);
            }
            foreach ($paymentIds as $paymentId) {
                $this->cipher->sealPayment($paymentId);
            }

            DB::commit();

            return $this->decryptJsonResponse($response);
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            throw $exception;
        }
    }

    private function isRelevant(Request $request): bool
    {
        if (! $request->user()) {
            return false;
        }

        $path = $request->path();

        return str_starts_with($path, 'api/crm/bookings')
            || str_starts_with($path, 'api/crm/customers')
            || str_starts_with($path, 'api/crm/payments')
            || str_starts_with($path, 'api/bookings')
            || str_starts_with($path, 'api/finance/bookings')
            || str_starts_with($path, 'api/booking-receipts')
            || str_starts_with($path, 'api/esign')
            || str_starts_with($path, 'api/customers/')
            || str_starts_with($path, 'api/gdpr/');
    }

    private function needsPlaintextTransaction(Request $request): bool
    {
        if (! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }

        return (bool) preg_match('/(?:view|download|preview|source|regenerate)(?:\/|$)/i', $request->path());
    }

    private function bookingIds(Request $request): array
    {
        $ids = [];
        $resource = (string) $request->route('resource');
        if ($resource === 'bookings' && is_numeric($request->route('id'))) {
            $ids[] = (int) $request->route('id');
        }

        foreach (['booking_id', 'id'] as $key) {
            if ($request->filled($key) && is_numeric($request->input($key))) {
                $ids[] = (int) $request->input($key);
            }
        }

        $bookingNo = trim((string) $request->input('booking_no', ''));
        if ($bookingNo !== '') {
            $id = $this->cipher->bookingIdByNumber($bookingNo);
            if ($id) {
                $ids[] = $id;
            }
        }

        $receiptRoute = $request->route('receipt');
        $receiptId = is_object($receiptRoute) ? ($receiptRoute->id ?? null) : $receiptRoute;
        if ($receiptId && Schema::hasTable('booking_receipts')) {
            $bookingId = DB::table('booking_receipts')->where('id', $receiptId)->value('booking_id');
            if ($bookingId) {
                $ids[] = (int) $bookingId;
            }
        }

        $documentRoute = $request->route('document');
        $documentId = is_object($documentRoute) ? ($documentRoute->id ?? null) : $documentRoute;
        if ($documentId && Schema::hasTable('esign_documents')) {
            $bookingId = DB::table('esign_documents')->where('id', $documentId)->value('booking_id');
            if ($bookingId) {
                $ids[] = (int) $bookingId;
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    private function customerIds(Request $request): array
    {
        $ids = [];
        foreach (['id', 'customerId', 'customer_id'] as $key) {
            $value = $request->route($key);
            if (is_object($value)) {
                $value = $value->id ?? null;
            }
            if (is_numeric($value) && str_contains($request->path(), 'customers')) {
                $ids[] = (int) $value;
            }
        }

        if ($request->filled('customer_id') && is_numeric($request->input('customer_id'))) {
            $ids[] = (int) $request->input('customer_id');
        }

        return array_values(array_unique(array_filter($ids)));
    }

    private function paymentIds(Request $request): array
    {
        $ids = [];
        $resource = (string) $request->route('resource');
        if ($resource === 'payments' && is_numeric($request->route('id'))) {
            $ids[] = (int) $request->route('id');
        }
        if ($request->filled('payment_id') && is_numeric($request->input('payment_id'))) {
            $ids[] = (int) $request->input('payment_id');
        }

        return array_values(array_unique(array_filter($ids)));
    }

    private function idsFromResponse(Request $request, Response $response): array
    {
        if (! $response instanceof JsonResponse) {
            return [[], [], []];
        }

        $payload = $response->getData(true);
        if (! is_array($payload)) {
            return [[], [], []];
        }

        $bookingIds = [];
        $customerIds = [];
        $paymentIds = [];
        $resource = (string) $request->route('resource');
        $id = $payload['id'] ?? $payload['data']['id'] ?? null;

        if ($id && $resource === 'bookings') {
            $bookingIds[] = (int) $id;
        }
        if ($id && $resource === 'customers') {
            $customerIds[] = (int) $id;
        }
        if ($id && $resource === 'payments') {
            $paymentIds[] = (int) $id;
        }

        foreach ([$payload, $payload['data'] ?? []] as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (! empty($row['booking_id'])) {
                $bookingIds[] = (int) $row['booking_id'];
            }
            if (! empty($row['customer_id'])) {
                $customerIds[] = (int) $row['customer_id'];
            }
        }

        return [
            array_values(array_unique(array_filter($bookingIds))),
            array_values(array_unique(array_filter($customerIds))),
            array_values(array_unique(array_filter($paymentIds))),
        ];
    }

    private function decryptJsonResponse(Response $response): Response
    {
        if ($response instanceof JsonResponse) {
            $response->setData($this->cipher->decryptRecursive($response->getData(true)));
        }

        return $response;
    }
}
