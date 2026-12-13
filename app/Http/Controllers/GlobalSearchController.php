<?php

namespace App\Http\Controllers;

use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GlobalSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));

        if (mb_strlen($query) < 2) {
            return response()->json([
                'query' => $query,
                'results' => [],
                'groups' => [],
            ]);
        }

        $like = '%'.$query.'%';
        $role = $request->user()?->role;
        $groups = [];

        if (RbacService::can($role, 'leads')) {
            $groups['leads'] = $this->leads($like);
        }

        if (RbacService::can($role, 'customers')) {
            $groups['customers'] = $this->customers($like);
        }

        if (RbacService::can($role, 'bookings')) {
            $groups['bookings'] = $this->bookings($like);
        }
if (RbacService::can($role, 'visa-cases')) {
            $groups['visa_cases'] = $this->visaCases($like);
        }

        if (RbacService::can($role, 'payments')) {
            $groups['payments'] = $this->payments($like);
        }

        return response()->json([
            'query' => $query,
            'groups' => $groups,
            'results' => collect($groups)->flatten(1)->values(),
        ]);
    }

    private function leads(string $like): array
    {
        return DB::table('crm_leads')
            ->where(function ($query) use ($like): void {
                $query->where('name', 'like', $like)
                    ->orWhere('company', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('destination', 'like', $like)
                    ->orWhere('owner', 'like', $like);
            })
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'type' => 'Lead',
                'module' => 'leads',
                'title' => $row->name,
                'subtitle' => trim(($row->destination ?? '').' / '.($row->stage ?? '')),
                'meta' => trim(($row->phone ?? '').' '.$row->email),
                'updated_at' => $row->updated_at,
            ])
            ->all();
    }

    private function customers(string $like): array
    {
        return DB::table('crm_customers')
            ->where(function ($query) use ($like): void {
                $query->where('name', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('city', 'like', $like)
                    ->orWhere('passport_no', 'like', $like);
            })
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'type' => 'Customer',
                'module' => 'customers',
                'title' => $row->name,
                'subtitle' => trim(($row->customer_type ?? '').' / '.($row->city ?? '')),
                'meta' => trim(($row->phone ?? '').' '.$row->email),
                'updated_at' => $row->updated_at,
            ])
            ->all();
    }

    private function bookings(string $like): array
    {
        return DB::table('bookings')
            ->where(function ($query) use ($like): void {
                $query->where('booking_no', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('package_title', 'like', $like)
                    ->orWhere('destination', 'like', $like)
                    ->orWhere('status', 'like', $like);
            })
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'type' => 'Booking',
                'module' => 'bookings',
                'title' => $row->booking_no,
                'subtitle' => trim(($row->customer_name ?? '').' / '.($row->destination ?? '')),
                'meta' => trim(($row->status ?? '').' / '.($row->departure_date ?? '')),
                'updated_at' => $row->updated_at,
            ])
            ->all();
    }

    private function payments(string $like): array
    {
        return DB::table('payments')
            ->where(function ($query) use ($like): void {
                $query->where('invoice_no', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('booking_no', 'like', $like)
                    ->orWhere('status', 'like', $like)
                    ->orWhere('method', 'like', $like);
            })
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'type' => 'Payment',
                'module' => 'payments',
                'title' => $row->invoice_no,
                'subtitle' => trim(($row->customer_name ?? '').' / GBP '.number_format((float) ($row->amount ?? 0), 0)),
                'meta' => trim(($row->status ?? '').' / '.($row->payment_date ?? '')),
                'updated_at' => $row->updated_at,
            ])
            ->all();
    }

    private function visaCases(string $like): array
    {
        return DB::table('visa_cases')
            ->where(function ($query) use ($like): void {
                $query->where('customer_name', 'like', $like)
                    ->orWhere('documents', 'like', $like)
                    ->orWhere('status', 'like', $like)
                    ->orWhere('notes', 'like', $like);
            })
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'type' => 'Visa Case',
                'module' => 'visa-cases',
                'title' => $row->customer_name ?: 'Visa case',
                'subtitle' => $row->status,
                'meta' => $row->interview_date ?: 'No interview date',
                'updated_at' => $row->updated_at,
            ])
            ->all();
    }
}
