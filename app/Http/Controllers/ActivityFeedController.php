<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ActivityFeedController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // AIRLINE_QUOTES_ACTIVITY_RETIRED_V4
        $rows = DB::table('audit_logs')
            ->where(
                'audit_logs.action',
                'not like',
                'airline-quotes.%'
            )
            ->leftJoin('users', 'users.id', '=', 'audit_logs.user_id')
            ->select([
                'audit_logs.id',
                'audit_logs.action',
                'audit_logs.auditable_type',
                'audit_logs.auditable_id',
                'audit_logs.old_values',
                'audit_logs.new_values',
                'audit_logs.created_at',
                'users.name as user_name',
                'users.role as user_role',
            ])
            ->orderByDesc('audit_logs.created_at')
            ->limit(300)
            ->get()
            ->map(fn ($row) => $this->format($row))
            ->filter(fn ($row) => $this->visibleTo($request, $row))
            ->values()
            ->take(150);

        return response()->json($rows);
    }

    private function format(object $row): array
    {
        $old = $this->decode($row->old_values);
        $new = $this->decode($row->new_values);
        $actor = $row->user_name ?: 'System';
        $action = (string) $row->action;
        $module = str($action)->before('.')->replace('-', ' ')->title()->toString();
        $event = str($action)->after('.')->replace('_', ' ')->title()->toString();
        $title = "{$actor} {$event}";
        $body = $this->recordName($new ?: $old) ?: $row->auditable_type;
        $type = 'system';
        $link = null;

        if ($action === 'leads.created') {
            $title = "{$actor} created lead";
            $body = $this->recordName($new).' / '.($new['destination'] ?? 'No destination');
            $type = 'lead';
            $link = 'leads';
        } elseif ($action === 'leads.updated' && ($old['owner'] ?? null) !== ($new['owner'] ?? null) && filled($new['owner'] ?? null)) {
            $title = "{$actor} assigned lead";
            $body = $this->recordName($new).' to '.$new['owner'];
            $type = 'lead';
            $link = 'leads';
        } elseif ($action === 'leads.updated' && in_array(($new['stage'] ?? null), ['Quoted', 'Negotiation', 'Payment Pending'], true) && ($old['stage'] ?? null) !== ($new['stage'] ?? null)) {
            $title = "{$actor} sent quote";
            $body = $this->recordName($new).' / '.$new['stage'];
            $type = 'quote';
            $link = 'leads';
        } elseif ($action === 'bookings.created') {
            $title = "{$actor} created booking";
            $body = ($new['booking_no'] ?? 'Booking').' / '.($new['customer_name'] ?? 'Customer');
            $type = 'booking';
            $link = 'bookings';
        } elseif ($action === 'bookings.updated' && ($old['status'] ?? null) !== ($new['status'] ?? null) && in_array(($new['status'] ?? null), ['Confirmed', 'Ticketed', 'Completed'], true)) {
            $title = "{$actor} approved booking";
            $body = ($new['booking_no'] ?? 'Booking').' / '.$new['status'];
            $type = 'booking';
            $link = 'bookings';
        } elseif ($action === 'visa-cases.updated' && ($old['status'] ?? null) !== ($new['status'] ?? null)) {
            $title = "{$actor} changed visa status";
            $body = ($new['customer_name'] ?? 'Customer').' / '.$new['status'];
            $type = 'visa';
            $link = 'visa-cases';
        } elseif (str_starts_with($action, 'payments.') && ($new['status'] ?? null) === 'Paid') {
            $title = "{$actor} received payment";
            $body = ($new['invoice_no'] ?? 'Invoice').' / '.($new['customer_name'] ?? 'Customer').' / GBP '.number_format((float) ($new['amount'] ?? 0), 0);
            $type = 'payment';
            $link = 'payments';
        }

        return [
            'id' => $row->id,
            'title' => $title,
            'body' => $body,
            'type' => $type,
            'module' => $module,
            'event' => $event,
            'link' => $link,
            'actor' => $actor,
            'actor_role' => $row->user_role,
            'action' => $action,
            'created_at' => $row->created_at,
        ];
    }

    private function visibleTo(Request $request, array $row): bool
    {
        if ($request->user()?->role !== 'Agent') {
            return true;
        }

        return ! in_array($row['type'], ['payment'], true)
            && ! str_starts_with($row['action'], 'auth.')
            && ! str_starts_with($row['action'], 'error.')
            && ! str_starts_with($row['action'], 'team.');
    }

    private function decode(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || $value === '') {
            return [];
        }

        return json_decode($value, true) ?: [];
    }

    private function recordName(array $values): ?string
    {
        foreach (['name', 'customer_name', 'booking_no', 'invoice_no', 'title', 'airline'] as $key) {
            if (filled($values[$key] ?? null)) {
                return (string) $values[$key];
            }
        }

        return null;
    }
}
