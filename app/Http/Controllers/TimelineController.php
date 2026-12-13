<?php

namespace App\Http\Controllers;

use App\Models\CustomerTimelineEvent;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TimelineController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $query = CustomerTimelineEvent::query()->orderByDesc('created_at');

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->integer('customer_id'));
        }

        if ($request->filled('lead_id')) {
            $query->where('lead_id', $request->integer('lead_id'));
        }

        return response()->json($query->limit(100)->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['nullable', 'integer', 'exists:crm_customers,id'],
            'lead_id' => ['nullable', 'integer', 'exists:crm_leads,id'],
            'event_type' => ['required', 'string', 'max:80'],
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string'],
            'metadata' => ['nullable', 'array'],
        ]);

        $event = CustomerTimelineEvent::create([
            ...$data,
            'user_id' => $request->user()?->id,
        ]);

        $this->audit->log($request, 'timeline.created', CustomerTimelineEvent::class, $event->id, null, $event->toArray());

        return response()->json($event, 201);
    }

    public function journey(int $customerId): JsonResponse
    {
        $customer = DB::table('crm_customers')->find($customerId);

        abort_if(! $customer, 404, 'Customer not found.');

        $name = (string) $customer->name;
        $phone = preg_replace('/\D+/', '', (string) $customer->phone) ?? '';
        $email = strtolower((string) $customer->email);
        $events = collect();

        $append = function (string $type, string $title, ?string $description, mixed $date, array $meta = []) use ($events): void {
            $events->push([
                'type' => $type,
                'title' => $title,
                'description' => $description,
                'date' => $this->timelineDate($date),
                'meta' => $meta,
            ]);
        };

        foreach ($this->matchingLeads($name, $phone, $email) as $lead) {
            $append('lead_created', 'Lead Created', trim(($lead->destination ?? '').' / '.($lead->stage ?? '')), $lead->created_at, ['id' => $lead->id]);

            if (in_array($lead->stage, ['Quoted', 'Negotiation', 'Payment Pending', 'Ticket Issued', 'Completed'], true)) {
                $append('quote_sent', 'Quote Sent', trim(($lead->destination ?? '').' / '.number_format((float) ($lead->value ?? 0), 0)), $lead->updated_at, ['id' => $lead->id]);
            }
        }

        $conversations = $this->matchingWhatsappConversations($customerId, $name, $phone);
        $conversationIds = $conversations->pluck('id')->all();

        if ($conversationIds !== []) {
            foreach (DB::table('whatsapp_messages')->whereIn('conversation_id', $conversationIds)->orderBy('created_at')->limit(100)->get() as $message) {
                $append('whatsapp_message', 'WhatsApp Message', $message->body, $message->created_at, ['conversation_id' => $message->conversation_id, 'direction' => $message->direction]);
            }
        }

        foreach ($this->matchingAirlineQuotes($name) as $quote) {
            $append('quote_sent', 'Quote Sent', "{$quote->airline} / {$quote->route} / £".number_format((float) $quote->price, 0), $quote->quote_date, ['id' => $quote->id]);
        }

        foreach ($this->matchingPayments($customerId, $name, $phone, $email) as $payment) {
            if ($payment->status === 'Paid') {
                $append('payment_received', 'Payment Received', "{$payment->invoice_no} / £".number_format((float) $payment->amount, 0), $payment->payment_date, ['id' => $payment->id]);
            }
        }

        foreach ($this->matchingBookings($customerId, $name) as $booking) {
            if (in_array($booking->status, ['Ticketed', 'Completed'], true)) {
                $append('ticket_issued', 'Ticket Issued', "{$booking->booking_no} / {$booking->destination}", $booking->updated_at, ['id' => $booking->id]);
            }
        }

        foreach ($this->matchingVisaCases($customerId, $name) as $visaCase) {
            $append('visa_applied', 'Visa Applied', $visaCase->documents ?: $visaCase->notes, $visaCase->created_at, ['id' => $visaCase->id, 'status' => $visaCase->status]);

            if ($visaCase->status === 'Approved') {
                $append('visa_approved', 'Visa Approved', $visaCase->notes, $visaCase->updated_at, ['id' => $visaCase->id]);
            }
        }

        foreach (CustomerTimelineEvent::query()->where('customer_id', $customerId)->get() as $event) {
            $append($event->event_type, $event->title, $event->description, $event->created_at, ['id' => $event->id]);
        }

        return response()->json($events
            ->sortBy(fn ($event) => $event['date'] ?? now()->toIso8601String())
            ->values()
            ->all());
    }

    private function matchingLeads(string $name, string $phone, string $email)
    {
        return DB::table('crm_leads')
            ->where(function ($query) use ($name, $phone, $email): void {
                $query->where('name', $name);

                if ($email !== '') {
                    $query->orWhere('email', $email);
                }

                if ($phone !== '') {
                    $query->orWhere('phone', 'like', '%'.substr($phone, -8).'%');
                }
            })
            ->get();
    }

    private function matchingWhatsappConversations(int $customerId, string $name, string $phone)
    {
        return DB::table('whatsapp_conversations')
            ->where(function ($query) use ($customerId, $name, $phone): void {
                $query->where('customer_id', $customerId)->orWhere('customer_name', $name);

                if ($phone !== '') {
                    $query->orWhere('phone', 'like', '%'.substr($phone, -8).'%');
                }
            })
            ->get();
    }

    private function matchingAirlineQuotes(string $name)
    {
        $destinations = DB::table('crm_leads')->where('name', $name)->pluck('destination')
            ->merge(DB::table('bookings')->where('customer_name', $name)->pluck('destination'))
            ->filter()
            ->unique()
            ->values();

        if ($destinations->isEmpty()) {
            return collect();
        }

        return DB::table('airline_quotes')
            ->where(function ($query) use ($destinations): void {
                $query->where(function ($nested) use ($destinations): void {
                    foreach ($destinations as $destination) {
                        $nested->orWhere('route', 'like', '%'.$destination.'%');
                    }
                });
            })
            ->get();
    }

    private function matchingPayments(int $customerId, string $name, string $phone, string $email)
    {
        return DB::table('payments')
            ->where(function ($query) use ($customerId, $name, $phone, $email): void {
                Schema::hasColumn('payments', 'customer_id')
                    ? $query->where('customer_id', $customerId)->orWhere('customer_name', $name)
                    : $query->where('customer_name', $name);

                if ($email !== '' && Schema::hasColumn('payments', 'customer_email')) {
                    $query->orWhere('customer_email', $email);
                }

                if ($phone !== '' && Schema::hasColumn('payments', 'customer_phone')) {
                    $query->orWhere('customer_phone', 'like', '%'.substr($phone, -8).'%');
                }
            })
            ->get();
    }

    private function matchingBookings(int $customerId, string $name)
    {
        return DB::table('bookings')
            ->where(function ($query) use ($customerId, $name): void {
                Schema::hasColumn('bookings', 'customer_id')
                    ? $query->where('customer_id', $customerId)->orWhere('customer_name', $name)
                    : $query->where('customer_name', $name);
            })
            ->get();
    }

    private function matchingVisaCases(int $customerId, string $name)
    {
        return DB::table('visa_cases')
            ->where(function ($query) use ($customerId, $name): void {
                Schema::hasColumn('visa_cases', 'customer_id')
                    ? $query->where('customer_id', $customerId)->orWhere('customer_name', $name)
                    : $query->where('customer_name', $name);
            })
            ->get();
    }

    private function timelineDate(mixed $date): ?string
    {
        return $date ? Carbon::parse($date)->toIso8601String() : null;
    }
}
