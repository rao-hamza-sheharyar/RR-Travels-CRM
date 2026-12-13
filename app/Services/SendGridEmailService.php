<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class SendGridEmailService
{
    public function __construct(private OmnichannelActivityService $activities) {}

    public function send(object $lead, object $agent, string $subject, string $body): object
    {
        $enabled = (bool) config('twilio_omnichannel.sendgrid.enabled');
        $sid = ($enabled ? 'SG' : 'SIM-EMAIL-').Str::uuid()->toString();
        $status = $enabled ? 'queued' : 'simulated';

        if ($enabled) {
            Http::timeout((int) config('twilio_omnichannel.sendgrid.request_timeout', 5))
                ->withToken((string) config('twilio_omnichannel.sendgrid.api_key'))
                ->post('https://api.sendgrid.com/v3/mail/send', [
                    'personalizations' => [['to' => [['email' => $lead->email]]]],
                    'from' => ['email' => config('twilio_omnichannel.sendgrid.from_email')],
                    'subject' => $subject,
                    'content' => [['type' => 'text/plain', 'value' => $body]],
                ]);
        }

        return $this->activities->record([
            'lead_id' => $lead->id,
            'agent_id' => $agent->id,
            'customer_id' => $lead->customer_id ?? null,
            'booking_id' => $lead->booking_id ?? null,
            'channel' => 'email',
            'direction' => 'outbound',
            'provider' => 'sendgrid',
            'provider_sid' => $sid,
            'status' => $status,
            'subject' => $subject,
            'sender' => config('twilio_omnichannel.sendgrid.from_email'),
            'recipient' => $lead->email,
            'body' => $body,
            'metadata' => ['simulated' => ! $enabled],
        ]);
    }
}
