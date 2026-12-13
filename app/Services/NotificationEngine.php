<?php

namespace App\Services;

use App\Models\RealtimeNotification;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Throwable;

class NotificationEngine
{
    public function __construct(private SocketIoBroadcaster $broadcaster) {}

    public function leadAssigned(array|object $lead): void
    {
        $lead = (array) $lead;
        $owner = (string) ($lead['owner'] ?? '');
        $user = $owner !== '' ? User::query()->where('name', $owner)->orWhere('email', $owner)->first() : null;

        $this->notify([
            'event_key' => 'lead_assigned',
            'type' => 'lead',
            'title' => 'Lead assigned',
            'body' => trim(($lead['name'] ?? 'New lead').' / '.($lead['destination'] ?? '')),
            'link' => 'leads',
            'user_id' => $user?->id,
            'role' => $user ? null : 'Manager',
            'email_recipients' => $this->recipients($user, ['Super Admin', 'Admin', 'Manager']),
        ]);
    }

    public function quoteSent(array|object $record): void
    {
        $record = (array) $record;

        $this->notify([
            'event_key' => 'quote_sent',
            'type' => 'lead',
            'title' => 'Quote sent',
            'body' => trim(($record['name'] ?? $record['airline'] ?? 'Quote').' / '.($record['destination'] ?? $record['route'] ?? '')),
            'link' => isset($record['route']) ? 'airline-quotes' : 'leads',
            'role' => 'Manager',
            'email_recipients' => $this->recipients(null, ['Super Admin', 'Admin', 'Manager']),
        ]);
    }

    public function paymentReceived(array|object $payment): void
    {
        $payment = (array) $payment;

        $this->notify([
            'event_key' => 'payment_received',
            'type' => 'payment',
            'title' => 'Payment received',
            'body' => trim(($payment['invoice_no'] ?? 'Invoice').' / '.($payment['customer_name'] ?? '').' / GBP '.number_format((float) ($payment['amount'] ?? 0), 0)),
            'link' => 'payments',
            'role' => 'Manager',
            'email_recipients' => $this->recipients(null, ['Super Admin', 'Admin', 'Manager', 'Finance']),
        ]);
    }

    public function visaUpdated(array|object $visaCase): void
    {
        $visaCase = (array) $visaCase;

        $this->notify([
            'event_key' => 'visa_updated',
            'type' => 'visa',
            'title' => 'Visa case updated',
            'body' => trim(($visaCase['customer_name'] ?? 'Customer').' / '.($visaCase['status'] ?? 'Updated')),
            'link' => 'visa-cases',
            'role' => 'Manager',
            'email_recipients' => $this->recipients(null, ['Super Admin', 'Admin', 'Manager', 'Visa Officer']),
        ]);
    }

    public function bookingCreated(array|object $booking): void
    {
        $booking = (array) $booking;

        $this->notify([
            'event_key' => 'booking_created',
            'type' => 'booking',
            'title' => 'Booking created',
            'body' => trim(($booking['booking_no'] ?? 'Booking').' / '.($booking['customer_name'] ?? '').' / '.($booking['destination'] ?? '')),
            'link' => 'bookings',
            'role' => 'Manager',
            'email_recipients' => $this->recipients(null, ['Super Admin', 'Admin', 'Manager']),
        ]);
    }

    public function notify(array $payload): RealtimeNotification
    {
        $emailRecipients = collect($payload['email_recipients'] ?? [])
            ->filter()
            ->unique()
            ->values();

        unset($payload['email_recipients']);

        $notification = RealtimeNotification::create([
            'user_id' => $payload['user_id'] ?? null,
            'role' => $payload['role'] ?? null,
            'event_key' => $payload['event_key'] ?? null,
            'type' => $payload['type'] ?? 'system',
            'title' => $payload['title'],
            'body' => $payload['body'] ?? null,
            'link' => $payload['link'] ?? null,
            'email_to' => $emailRecipients->implode(','),
        ]);

        $this->broadcast($notification);
        $this->sendEmail($notification, $emailRecipients);

        return $notification->fresh();
    }

    private function broadcast(RealtimeNotification $notification): void
    {
        if ($notification->user_id) {
            $this->broadcaster->broadcast('notification', $notification->toArray(), 'user:'.$notification->user_id);
        }

        if ($notification->role) {
            $this->broadcaster->broadcast('notification', $notification->toArray(), 'role:'.$notification->role);
        }

        if (! $notification->user_id && ! $notification->role) {
            $this->broadcaster->broadcast('notification', $notification->toArray());
        }
    }

    private function sendEmail(RealtimeNotification $notification, Collection $recipients): void
    {
        if ($recipients->isEmpty()) {
            return;
        }

        try {
            Mail::raw($this->emailBody($notification), function ($message) use ($notification, $recipients): void {
                $message->to($recipients->all())->subject('RR Travels CRM: '.$notification->title);
            });

            $notification->forceFill(['email_sent_at' => now(), 'email_error' => null])->save();
        } catch (Throwable $exception) {
            $notification->forceFill(['email_error' => substr($exception->getMessage(), 0, 255)])->save();
        }
    }

    private function recipients(?User $primaryUser, array $roles): Collection
    {
        $query = User::query()
            ->where('subscription', 'active')
            ->where('status', 'Active')
            ->whereIn('role', $roles);

        $emails = $query->pluck('email');

        if ($primaryUser && $primaryUser->subscription === 'active' && ($primaryUser->status ?? 'Active') === 'Active') {
            $emails->push($primaryUser->email);
        }

        return $emails->filter()->unique()->values();
    }

    private function emailBody(RealtimeNotification $notification): string
    {
        return implode("\n\n", array_filter([
            $notification->title,
            $notification->body,
            $notification->link ? 'Open CRM section: '.$notification->link : null,
            'Time: '.now()->toDateTimeString(),
        ]));
    }
}
