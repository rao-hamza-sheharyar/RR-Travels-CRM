<?php

namespace App\Jobs;

use App\Services\TelnyxAdvancedContactCenterService;
use App\Services\TelnyxCallRecordingService;
use App\Services\TelnyxContactCenterService;
use App\Services\TelnyxWebhookProcessor;
use App\Services\TelnyxWhatsappAutoAssignmentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class ProcessTelnyxWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;
    public array $backoff = [10, 30, 60, 180, 300];

    public function __construct(public int $eventRowId) {}

    public function handle(
        TelnyxWebhookProcessor $processor,
        TelnyxCallRecordingService $recordings,
        TelnyxContactCenterService $contactCenter,
        TelnyxAdvancedContactCenterService $advancedContactCenter,
        TelnyxWhatsappAutoAssignmentService $whatsappAssignment,
    ): void {
        $processor->process($this->eventRowId);

        $event = DB::table('telnyx_webhook_events')->where('id', $this->eventRowId)->first();
        if (! $event) {
            return;
        }

        $envelope = json_decode((string) $event->payload, true);
        if (! is_array($envelope)) {
            return;
        }

        $data = (array) ($envelope['data'] ?? []);
        $payload = (array) ($data['payload'] ?? []);
        $lead = $event->lead_id
            ? DB::table('crm_leads')->where('id', $event->lead_id)->first()
            : null;

        if ($event->channel !== 'voice') {
            $whatsappAssignment->handle($data, $payload, $lead);
            return;
        }

        $activity = $event->activity_id
            ? DB::table('lead_communication_activities')->where('id', $event->activity_id)->first()
            : null;
        $eventType = (string) ($data['event_type'] ?? $event->event_type);

        $recordings->handleVoiceEvent($eventType, $data, $payload, $lead, $activity);

        if (! $advancedContactCenter->handleVoiceEvent($eventType, $data, $payload, $lead, $activity)) {
            $contactCenter->handleVoiceEvent($eventType, $data, $payload, $lead, $activity);
        }
    }
}
