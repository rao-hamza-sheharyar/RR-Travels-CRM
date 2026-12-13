<?php

namespace App\Http\Controllers;

use App\Services\AgentKpiService;
use App\Services\OmnichannelActivityService;
use App\Services\SendGridEmailService;
use App\Services\TwilioMessagingService;
use App\Services\TwilioVoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OmnichannelController extends Controller
{
    public function __construct(
        private OmnichannelActivityService $activities,
        private TwilioMessagingService $messaging,
        private TwilioVoiceService $voice,
        private SendGridEmailService $email,
        private AgentKpiService $kpis,
    ) {}


    public function workspaceLeads(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401);
        abort_if($user->isFinance(), 403, 'Finance cannot view private lead communication workspace.');

        $query = DB::table('crm_leads')
            ->leftJoin('users', 'users.id', '=', 'crm_leads.assigned_agent_id')
            ->when($user->isAgent() && ! $user->isInquiryManager(), fn ($builder) => $builder->where('crm_leads.assigned_agent_id', $user->id))
            ->when($request->filled('search'), function ($builder) use ($request) {
                $search = trim((string) $request->query('search'));
                $digits = preg_replace('/\D+/', '', $search) ?: '';
                $builder->where(function ($nested) use ($search, $digits) {
                    $nested->where('crm_leads.name', 'like', '%'.$search.'%')
                        ->orWhere('crm_leads.email', 'like', '%'.$search.'%')
                        ->orWhere('crm_leads.destination', 'like', '%'.$search.'%')
                        ->orWhere('crm_leads.source', 'like', '%'.$search.'%');
                    if ($digits !== '') {
                        $nested->orWhere('crm_leads.normalized_phone', $digits)
                            ->orWhere('crm_leads.phone', 'like', '%'.$digits.'%');
                    }
                });
            })
            ->orderByRaw('COALESCE(crm_leads.last_message_at, crm_leads.first_inquiry_at, crm_leads.created_at) DESC')
            ->limit(min(100, max(25, (int) $request->query('limit', 75))));

        $leads = $query->get([
            'crm_leads.id',
            'crm_leads.name',
            'crm_leads.phone',
            'crm_leads.normalized_phone',
            'crm_leads.email',
            'crm_leads.destination',
            'crm_leads.source',
            'crm_leads.stage',
            'crm_leads.inquiry_status',
            'crm_leads.assigned_agent_id',
            'crm_leads.first_inquiry_at',
            'crm_leads.assigned_at',
            'crm_leads.follow_up_due_at',
            'crm_leads.last_message_at',
            'crm_leads.created_at',
            'users.name as assigned_agent_name',
        ]);

        $leadIds = $leads->pluck('id')->all();
        $lastActivities = empty($leadIds)
            ? collect()
            : DB::table('lead_communication_activities')
                ->select('lead_id', DB::raw('MAX(occurred_at) as last_activity_at'))
                ->whereIn('lead_id', $leadIds)
                ->groupBy('lead_id')
                ->pluck('last_activity_at', 'lead_id');

        return response()->json([
            'leads' => $leads->map(function ($lead) use ($lastActivities) {
                $lead->received_at = $lead->first_inquiry_at ?: $lead->created_at;
                $lead->last_activity_at = $lastActivities[$lead->id] ?? $lead->last_message_at ?? $lead->received_at;
                $lead->next_follow_up = $lead->follow_up_due_at;
                return $lead;
            })->values(),
        ]);
    }

    public function sendSms(Request $request, int $lead): JsonResponse
    {
        $record = $this->authorizedLead($request, $lead, true);
        $data = $request->validate(['body' => ['required', 'string', 'max:1600']]);

        return response()->json(['activity' => $this->messaging->sendSms($record, $request->user(), $data['body'])], 201);
    }

    public function sendWhatsapp(Request $request, int $lead): JsonResponse
    {
        $record = $this->authorizedLead($request, $lead, true);
        $data = $request->validate(['body' => ['required', 'string', 'max:1600']]);

        return response()->json(['activity' => $this->messaging->sendWhatsapp($record, $request->user(), $data['body'])], 201);
    }

    public function call(Request $request, int $lead): JsonResponse
    {
        $record = $this->authorizedLead($request, $lead, true);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);

        return response()->json(['activity' => $this->voice->call($record, $request->user(), $data['note'] ?? null)], 201);
    }

    public function sendEmail(Request $request, int $lead): JsonResponse
    {
        $record = $this->authorizedLead($request, $lead, true);
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:5000'],
        ]);

        return response()->json(['activity' => $this->email->send($record, $request->user(), $data['subject'], $data['body'])], 201);
    }

    public function timeline(Request $request, int $lead): JsonResponse
    {
        $record = $this->authorizedLead($request, $lead, false);
        $limit = min(200, max(25, (int) $request->query('limit', 100)));

        return response()->json([
            'lead' => $record,
            'timeline' => $this->activities->timeline($record->id, $limit),
        ]);
    }

    public function kpis(Request $request, int $agent): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && ($user->isManager() || (int) $user->id === (int) $agent), 403, 'KPI access denied.');

        return response()->json($this->kpis->summary($agent));
    }

    public function twilioMessagingWebhook(Request $request): JsonResponse
    {
        $this->verifyTwilioSignature($request, '/webhooks/twilio/messaging');
        $payload = $request->all();
        $sid = (string) ($payload['MessageSid'] ?? $payload['SmsSid'] ?? $payload['SmsMessageSid'] ?? '');
        $status = (string) ($payload['MessageStatus'] ?? $payload['SmsStatus'] ?? 'received');
        $eventId = $sid.':'.$status.':'.($payload['ErrorCode'] ?? 'ok');

        if ($sid === '') {
            return response()->json(['received' => false, 'message' => 'Missing Twilio message SID.'], 422);
        }

        $existing = DB::table('twilio_message_events')->where('message_sid', $sid)->where('event_id', $eventId)->first();
        if ($existing) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        $lead = $this->leadByPhone((string) ($payload['From'] ?? $payload['To'] ?? ''));
        $activity = null;
        if ($lead) {
            $activity = $this->activities->record([
                'lead_id' => $lead->id,
                'agent_id' => $lead->assigned_agent_id ?? null,
                'customer_id' => $lead->customer_id ?? null,
                'booking_id' => $lead->booking_id ?? null,
                'channel' => str_starts_with(strtolower((string) ($payload['From'] ?? '')), 'whatsapp:') || str_starts_with(strtolower((string) ($payload['To'] ?? '')), 'whatsapp:') ? 'whatsapp' : 'sms',
                'direction' => filled($payload['Body'] ?? null) ? 'inbound' : 'outbound',
                'provider' => 'twilio',
                'provider_sid' => $sid,
                'external_event_id' => $eventId,
                'status' => $status,
                'sender' => $payload['From'] ?? null,
                'recipient' => $payload['To'] ?? null,
                'body' => (string) ($payload['Body'] ?? ''),
                'metadata' => $payload,
            ]);
        }

        DB::table('twilio_message_events')->insert([
            'activity_id' => $activity?->id,
            'lead_id' => $lead?->id,
            'message_sid' => $sid,
            'event_id' => $eventId,
            'channel' => $activity?->channel ?? 'sms',
            'direction' => $activity?->direction ?? null,
            'status' => $status,
            'from_number' => $payload['From'] ?? null,
            'to_number' => $payload['To'] ?? null,
            'body_preview' => $this->activities->preview((string) ($payload['Body'] ?? '')),
            'payload' => json_encode($payload),
            'occurred_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['received' => true, 'activity_id' => $activity?->id]);
    }

    public function twilioVoiceWebhook(Request $request): JsonResponse
    {
        $this->verifyTwilioSignature($request, '/webhooks/twilio/voice');
        $payload = $request->all();
        $sid = (string) ($payload['CallSid'] ?? '');
        $status = (string) ($payload['CallStatus'] ?? 'received');
        $eventId = $sid.':'.$status;

        if ($sid === '') {
            return response()->json(['received' => false, 'message' => 'Missing Twilio call SID.'], 422);
        }
        if (DB::table('twilio_call_events')->where('call_sid', $sid)->where('event_id', $eventId)->exists()) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        $lead = $this->leadByPhone((string) ($payload['From'] ?? $payload['To'] ?? ''));
        $activity = $lead ? $this->activities->record([
            'lead_id' => $lead->id,
            'agent_id' => $lead->assigned_agent_id ?? null,
            'customer_id' => $lead->customer_id ?? null,
            'booking_id' => $lead->booking_id ?? null,
            'channel' => 'call',
            'direction' => 'inbound',
            'provider' => 'twilio',
            'provider_sid' => $sid,
            'external_event_id' => $eventId,
            'status' => $status,
            'sender' => $payload['From'] ?? null,
            'recipient' => $payload['To'] ?? null,
            'body' => 'Voice call '.$status,
            'metadata' => $payload,
        ]) : null;

        DB::table('twilio_call_events')->insert([
            'activity_id' => $activity?->id,
            'lead_id' => $lead?->id,
            'call_sid' => $sid,
            'event_id' => $eventId,
            'direction' => 'inbound',
            'status' => $status,
            'duration_seconds' => (int) ($payload['CallDuration'] ?? 0),
            'from_number' => $payload['From'] ?? null,
            'to_number' => $payload['To'] ?? null,
            'payload' => json_encode($payload),
            'occurred_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['received' => true, 'activity_id' => $activity?->id]);
    }

    public function sendgridEvents(Request $request): JsonResponse
    {
        $this->verifySendGridSignature($request);
        $events = $request->all();
        $events = array_is_list($events) ? $events : [$events];
        $stored = 0;

        foreach ($events as $event) {
            $messageId = (string) ($event['sg_message_id'] ?? $event['smtp-id'] ?? $event['message_id'] ?? '');
            $eventType = (string) ($event['event'] ?? 'event');
            $eventId = (string) ($event['sg_event_id'] ?? $messageId.':'.$eventType.':'.($event['timestamp'] ?? now()->timestamp));
            if ($messageId === '' || DB::table('sendgrid_email_events')->where('message_id', $messageId)->where('event_id', $eventId)->exists()) {
                continue;
            }
            $lead = $this->leadByEmail((string) ($event['email'] ?? ''));
            $activity = $lead ? $this->activities->record([
                'lead_id' => $lead->id,
                'agent_id' => $lead->assigned_agent_id ?? null,
                'customer_id' => $lead->customer_id ?? null,
                'booking_id' => $lead->booking_id ?? null,
                'channel' => 'email',
                'direction' => 'outbound',
                'provider' => 'sendgrid',
                'provider_sid' => $messageId,
                'external_event_id' => $eventId,
                'status' => $eventType,
                'recipient' => $event['email'] ?? null,
                'body' => 'Email '.$eventType,
                'metadata' => $event,
            ]) : null;

            DB::table('sendgrid_email_events')->insert([
                'activity_id' => $activity?->id,
                'lead_id' => $lead?->id,
                'message_id' => $messageId,
                'event_id' => $eventId,
                'event_type' => $eventType,
                'email' => $event['email'] ?? null,
                'payload' => json_encode($event),
                'occurred_at' => isset($event['timestamp']) ? now()->setTimestamp((int) $event['timestamp']) : now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $stored++;
        }

        return response()->json(['received' => true, 'stored' => $stored]);
    }

    private function verifyTwilioSignature(Request $request, string $path): void
    {
        $authToken = (string) config('twilio_omnichannel.auth_token');
        if ($authToken === '') {
            abort_if(app()->environment('production'), 403, 'Twilio webhook verification is not configured.');
            return;
        }

        $given = (string) $request->header('X-Twilio-Signature');
        abort_if($given === '', 403, 'Missing Twilio webhook signature.');

        $url = rtrim((string) config('app.url'), '/').$path;
        $params = $request->request->all();
        ksort($params);
        $base = $url;
        foreach ($params as $key => $value) {
            if (is_array($value)) {
                $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            $base .= $key.(string) $value;
        }

        $expected = base64_encode(hash_hmac('sha1', $base, $authToken, true));
        abort_unless(hash_equals($expected, $given), 403, 'Invalid Twilio webhook signature.');
    }

    private function verifySendGridSignature(Request $request): void
    {
        $publicKey = trim((string) config('twilio_omnichannel.sendgrid.event_webhook_public_key'));
        if ($publicKey === '') {
            abort_if(app()->environment('production'), 403, 'SendGrid webhook verification is not configured.');
            return;
        }

        $timestamp = (string) $request->header('X-Twilio-Email-Event-Webhook-Timestamp');
        $signature = (string) $request->header('X-Twilio-Email-Event-Webhook-Signature');
        abort_if($timestamp === '' || $signature === '', 403, 'Missing SendGrid webhook signature.');
        abort_unless(function_exists('sodium_crypto_sign_verify_detached'), 403, 'SendGrid webhook verification is unavailable.');

        $decodedKey = base64_decode($publicKey, true);
        $decodedSignature = base64_decode($signature, true);
        abort_if($decodedKey === false || $decodedSignature === false, 403, 'Invalid SendGrid webhook signature encoding.');

        $verified = sodium_crypto_sign_verify_detached($decodedSignature, $timestamp.$request->getContent(), $decodedKey);
        abort_unless($verified, 403, 'Invalid SendGrid webhook signature.');
    }

    private function authorizedLead(Request $request, int $leadId, bool $contactAction): object
    {
        $lead = DB::table('crm_leads')->where('id', $leadId)->first();
        abort_unless($lead, 404, 'Lead not found.');

        $user = $request->user();
        abort_unless($user, 401);
        if ($user->isAgent() && ! $user->isInquiryManager()) {
            abort_unless((int) ($lead->assigned_agent_id ?? 0) === (int) $user->id, 403, 'This lead is assigned to another agent.');
        } elseif ($user->isFinance()) {
            abort_if($contactAction, 403, 'Finance cannot send private customer communications.');
        } else {
            abort_unless($user->isManager(), 403);
        }

        return $lead;
    }

    private function leadByPhone(string $phone): ?object
    {
        $digits = preg_replace('/\D+/', '', $phone) ?: '';
        if ($digits === '') return null;

        return DB::table('crm_leads')
            ->where('normalized_phone', $digits)
            ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), ')', '') = ?", [$digits])
            ->latest('id')
            ->first();
    }

    private function leadByEmail(string $email): ?object
    {
        $email = strtolower(trim($email));
        if ($email === '') return null;

        return DB::table('crm_leads')->whereRaw('LOWER(email) = ?', [$email])->latest('id')->first();
    }
}
