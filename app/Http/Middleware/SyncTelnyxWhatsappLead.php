<?php

namespace App\Http\Middleware;

use App\Jobs\SyncTelnyxWhatsappInquiryLead;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class SyncTelnyxWhatsappLead
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $response = $next($request);

        /*
         * Never delay or break Telnyx webhook acknowledgement.
         * Lead creation runs through the queue after the message
         * has already been processed and stored.
         */
        try {
            if ($response->getStatusCode() >= 300) {
                return $response;
            }

            $eventType = strtolower(
                trim(
                    (string) data_get(
                        $request->all(),
                        'data.event_type'
                    )
                )
            );

            $channelType = strtoupper(
                trim(
                    (string) data_get(
                        $request->all(),
                        'data.payload.type'
                    )
                )
            );

            $direction = strtolower(
                trim(
                    (string) data_get(
                        $request->all(),
                        'data.payload.direction'
                    )
                )
            );

            $providerMessageId = trim(
                (string) data_get(
                    $request->all(),
                    'data.payload.id'
                )
            );

            if (
                $eventType !== 'message.received'
                || $channelType !== 'WHATSAPP'
                || $direction !== 'inbound'
                || $providerMessageId === ''
            ) {
                return $response;
            }

            SyncTelnyxWhatsappInquiryLead::dispatch(
                $providerMessageId
            )->afterCommit();
        } catch (Throwable $exception) {
            Log::error(
                'Could not queue automatic Telnyx lead sync.',
                [
                    'message' => $exception->getMessage(),

                    'provider_message_id' =>
                        data_get(
                            $request->all(),
                            'data.payload.id'
                        ),

                    'event_type' =>
                        data_get(
                            $request->all(),
                            'data.event_type'
                        ),
                ]
            );
        }

        return $response;
    }
}
