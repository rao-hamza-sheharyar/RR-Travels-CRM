<?php

namespace App\Http\Middleware;

use App\Models\PersonalDataAccessLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class PersonalDataAuditMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->user() || $response->getStatusCode() >= 400 || ! $this->shouldLog($request)) {
            return $response;
        }

        try {
            if (Schema::hasTable('personal_data_access_logs')) {
                PersonalDataAccessLog::create([
                    'employee_id' => $request->user()->id,
                    'action' => $this->action($request),
                    'subject_type' => $this->subjectType($request),
                    'subject_id' => $this->subjectId($request),
                    'route' => mb_substr((string) ($request->route()?->uri() ?? $request->path()), 0, 255),
                    'method' => $request->method(),
                    'ip_address' => $request->ip(),
                    'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                    'metadata' => ['response_status' => $response->getStatusCode()],
                    'occurred_at' => now(),
                ]);
            }
        } catch (Throwable $exception) {
            Log::warning('Personal data access audit could not be recorded.', [
                'employee_id' => $request->user()->id,
                'route' => $request->route()?->uri(),
                'error_class' => $exception::class,
            ]);
        }

        return $response;
    }

    private function shouldLog(Request $request): bool
    {
        $path = $request->path();
        foreach ([
            'api/crm/customers',
            'api/crm/bookings',
            'api/crm/payments',
            'api/bookings',
            'api/finance/bookings',
            'api/customers/',
            'api/documents',
            'api/booking-receipts',
            'api/esign',
            'api/payment-link-requests',
            'api/inquiries',
            'api/leads/',
            'api/gdpr/',
        ] as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function action(Request $request): string
    {
        $path = strtolower($request->path());
        if (str_contains($path, 'export') || str_contains($path, 'download')) {
            return 'export';
        }

        return in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true) ? 'view' : 'edit';
    }

    private function subjectType(Request $request): ?string
    {
        $path = $request->path();

        return match (true) {
            str_contains($path, 'customers') => 'customer',
            str_contains($path, 'bookings') || str_contains($path, 'booking-receipts') => 'booking',
            str_contains($path, 'payments') => 'payment',
            str_contains($path, 'esign') => 'esign_document',
            str_contains($path, 'documents') => 'customer_document',
            str_contains($path, 'inquiries') || str_contains($path, 'leads') => 'lead',
            default => null,
        };
    }

    private function subjectId(Request $request): ?int
    {
        if ($request->isMethod('DELETE') && str_starts_with($request->path(), 'api/gdpr/customers/')) {
            return null;
        }

        foreach (['customer', 'customerId', 'document', 'receipt', 'id', 'lead'] as $key) {
            $value = $request->route($key);
            $value = is_object($value) ? ($value->id ?? null) : $value;
            if (is_numeric($value)) {
                return (int) $value;
            }
        }

        foreach (['customer_id', 'booking_id', 'payment_id'] as $key) {
            if ($request->filled($key) && is_numeric($request->input($key))) {
                return (int) $request->input($key);
            }
        }

        return null;
    }
}
