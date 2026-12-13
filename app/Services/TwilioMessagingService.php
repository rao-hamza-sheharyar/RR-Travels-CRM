<?php

namespace App\Services;

/**
 * @deprecated Runtime compatibility wrapper. New communication is sent by Telnyx.
 */
class TwilioMessagingService
{
    public function __construct(private TelnyxMessagingService $telnyx) {}

    public function sendSms(object $lead, object $agent, string $body): object
    {
        return $this->telnyx->sendSms($lead, $agent, $body);
    }

    public function sendWhatsapp(object $lead, object $agent, string $body): object
    {
        return $this->telnyx->sendWhatsapp($lead, $agent, $body);
    }
}
