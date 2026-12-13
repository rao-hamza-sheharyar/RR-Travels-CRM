<?php

namespace App\Services;

/**
 * @deprecated Runtime compatibility wrapper. New calls are initiated by Telnyx.
 */
class TwilioVoiceService
{
    public function __construct(private TelnyxVoiceService $telnyx) {}

    public function call(object $lead, object $agent, ?string $note = null): object
    {
        return $this->telnyx->call($lead, $agent, $note);
    }
}
