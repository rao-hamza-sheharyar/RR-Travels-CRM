<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class NormalizeLeadWorkspaceProviderStatus
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->is('api/agent-leads/workspace')
            || ! $response instanceof JsonResponse
            || $response->getStatusCode() >= 400) {
            return $response;
        }

        $payload = $response->getData(true);
        if (! is_array($payload)) {
            return $response;
        }

        $payload['providers'] = $this->providers();
        $response->setData($payload);

        return $response;
    }

    private function providers(): array
    {
        $telnyxEnabled = (bool) config('telnyx.enabled', false);
        $baseConfigured = filled(config('telnyx.api_key'))
            && filled(config('telnyx.phone_number'));

        $smsEnabled = $telnyxEnabled
            && $baseConfigured
            && (bool) config('telnyx.sms_enabled', false)
            && filled(config('telnyx.messaging_profile_id'));

        $whatsappEnabled = $telnyxEnabled
            && $baseConfigured
            && (bool) config('telnyx.whatsapp_enabled', false);

        $callEnabled = $telnyxEnabled
            && $baseConfigured
            && (bool) config('telnyx.voice_enabled', false)
            && filled(config('telnyx.voice_connection_id'));

        return [
            'provider' => 'telnyx',
            'telnyx_enabled' => $telnyxEnabled,
            'twilio_enabled' => false,
            'configured' => $baseConfigured,
            'phone_number' => config('telnyx.phone_number'),
            'sendgrid_enabled' => (bool) config('twilio_omnichannel.sendgrid.enabled', false),
            'sms_enabled' => $smsEnabled,
            'whatsapp_enabled' => $whatsappEnabled,
            'call_enabled' => $callEnabled,
            'email_enabled' => (bool) config('twilio_omnichannel.sendgrid.enabled', false),
            'simulation_notice' => $this->notice(
                $telnyxEnabled,
                $baseConfigured,
                $smsEnabled,
                $whatsappEnabled,
                $callEnabled,
            ),
        ];
    }

    private function notice(
        bool $telnyxEnabled,
        bool $baseConfigured,
        bool $smsEnabled,
        bool $whatsappEnabled,
        bool $callEnabled,
    ): ?string {
        if (! $telnyxEnabled || ! $baseConfigured) {
            return 'Telnyx is not connected. SMS, WhatsApp and call actions are disabled.';
        }

        $enabled = array_keys(array_filter([
            'SMS' => $smsEnabled,
            'WhatsApp' => $whatsappEnabled,
            'voice calling' => $callEnabled,
        ]));
        $disabled = array_keys(array_filter([
            'SMS' => ! $smsEnabled,
            'WhatsApp' => ! $whatsappEnabled,
            'voice calling' => ! $callEnabled,
        ]));

        if ($enabled === []) {
            return 'Telnyx is configured, but SMS, WhatsApp and call actions are disabled.';
        }

        if ($disabled === []) {
            return null;
        }

        return 'Telnyx is connected for '.$this->joinChannels($enabled).'. '
            .$this->joinChannels($disabled).' '.(count($disabled) === 1 ? 'is' : 'are').' disabled.';
    }

    private function joinChannels(array $channels): string
    {
        if (count($channels) <= 1) {
            return (string) ($channels[0] ?? '');
        }

        $last = array_pop($channels);

        return implode(', ', $channels).' and '.$last;
    }
}
