<?php

namespace App\Http\Controllers;

use App\Jobs\Process360DialogWebhook;
use App\Jobs\CacheWhatsappMedia;
use App\Models\ConversationSummary;
use App\Models\CustomerTimelineEvent;
use App\Models\RealtimeNotification;
use App\Models\WhatsappAccount;
use App\Models\WhatsappConnection;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappMessageReaction;
use App\Models\WhatsappWebhookEvent;
use App\Services\AiTravelAssistant;
use App\Services\AuditLogger;
use App\Services\CrmContactBookService;
use App\Services\RbacService;
use App\Services\SmbMessageEchoProcessor;
use App\Services\SocketIoBroadcaster;
use App\Services\WhatsappCloudApi;
use App\Services\WhatsappContactNameSyncer;
use App\Services\WhatsappConversationNameResolver;
use App\Services\WhatsappConversationResolver;
use App\Services\WhatsappCustomerMatcher;
use App\Services\WhatsappHistoryProcessor;
use App\Services\WhatsappMessageTextResolver;
use App\Services\WhatsappMessageOrdering;
use App\Services\WhatsappReferralPreviewResolver;
use App\Services\WhatsappReadStateService;
use App\Services\LeadInquiryService;
use App\Services\WhatsappInquiryLeadSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Support\Carbon;
use Throwable;

class WhatsappController extends Controller
{
    public function __construct(
        private AuditLogger $audit,
        private WhatsappCloudApi $whatsapp,
        private SocketIoBroadcaster $broadcaster,
        private WhatsappCustomerMatcher $matcher,
        private WhatsappConversationNameResolver $nameResolver,
        private WhatsappConversationResolver $conversationResolver,
        private WhatsappContactNameSyncer $contactNameSyncer,
        private CrmContactBookService $contactBook,
        private AiTravelAssistant $assistant,
        private SmbMessageEchoProcessor $smbEchoProcessor,
        private WhatsappHistoryProcessor $historyProcessor,
        private LeadInquiryService $leadInquiries,
        private WhatsappInquiryLeadSyncService $whatsappInquirySync,
        private WhatsappMessageTextResolver $messageTextResolver,
        private WhatsappReferralPreviewResolver $referralPreviewResolver,
        private WhatsappReadStateService $readStates,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $account = WhatsappAccount::query()->first();
        $activeConnection = WhatsappConnection::query()->where('is_active', true)->latest()->first();

        return response()->json([
            'configured' => $this->whatsapp->isConfigured(),
            'send_enabled' => (bool) config('services.whatsapp.send_enabled', true),
            'can_send' => RbacService::can($request->user()?->role, 'whatsapp.send_message', 'create') && $this->whatsapp->canSend(),
            'account' => $account,
            'active_connection' => $activeConnection,
            'webhook_url' => url('/webhooks/whatsapp'),
            'crm_timezone' => config('app.timezone'),
            'mode' => 'monitoring-with-admin-send',
        ]);
    }

    public function dashboardStats(): JsonResponse
    {
        return response()->json([
            ...$this->readStates->dashboardStats(0),
            'fetched_at' => now()->toDateTimeString(),
        ]);
    }

    public function connectionDiagnostics(): JsonResponse
    {
        $account = WhatsappAccount::query()->first();
        $latestWebhook = WhatsappWebhookEvent::query()->latest()->first();
        $latestMessageWebhook = WhatsappWebhookEvent::query()
            ->whereIn('event_type', ['message_inbound', 'message_outbound_app'])
            ->latest()
            ->first();
        $latestAccountUpdate = WhatsappWebhookEvent::query()
            ->where('event_type', 'account_update')
            ->latest()
            ->first();
        $latestSmbEcho = WhatsappWebhookEvent::query()
            ->where('event_type', 'webhook_post')
            ->where('payload', 'like', '%smb_message_echoes%')
            ->latest()
            ->first();
        $latestParsedOutboundApp = WhatsappWebhookEvent::query()
            ->where('event_type', 'message_outbound_app')
            ->where('raw_event_type', 'smb_message_echoes')
            ->latest()
            ->first();
        $latestWebhookParseError = WhatsappWebhookEvent::query()
            ->where(function ($query): void {
                $query->where('event_type', 'webhook_parse_error')
                    ->orWhereNotNull('processing_error');
            })
            ->latest()
            ->first();
        $historyEventsReceived = WhatsappWebhookEvent::query()->where('event_type', 'history')->count();
        $historyMessagesImported = WhatsappWebhookEvent::query()->where('event_type', 'history_message_imported')->count();
        $historyImportErrors = WhatsappWebhookEvent::query()->where('event_type', 'history_import_error')->count();
        $latest360DialogWebhook = WhatsappWebhookEvent::query()
            ->where('provider', '360dialog')
            ->where('event_type', '360dialog_webhook_post')
            ->latest()
            ->first();
        $latest360DialogError = WhatsappWebhookEvent::query()
            ->where('provider', '360dialog')
            ->whereNotNull('processing_error')
            ->latest('processed_at')
            ->first();

        return response()->json([
            'env_config' => [
                'provider' => config('services.whatsapp.provider', 'meta_direct'),
                'waba_id' => config('services.whatsapp.business_account_id'),
                'phone_number_id' => config('services.whatsapp.phone_number_id'),
                'phone' => $account?->phone_number,
                'graph_version' => config('services.whatsapp.graph_version'),
                'send_enabled' => (bool) config('services.whatsapp.send_enabled', true),
                'access_token_configured' => filled(config('services.whatsapp.access_token')),
            ],
            'meta_checks' => [
                'phone_number' => $this->readMetaPhoneDiagnostics(),
                'subscribed_apps' => $this->readMetaSubscribedAppsDiagnostics(),
            ],
            'active_connection' => WhatsappConnection::query()->where('is_active', true)->latest()->first(),
            'latest_connections' => WhatsappConnection::query()->latest()->limit(10)->get(),
            'webhook' => [
                'last_webhook_at' => $latestWebhook?->created_at,
                'last_webhook_event_type' => $latestWebhook?->event_type,
                'last_message_webhook_at' => $latestMessageWebhook?->created_at,
                'last_message_event_type' => $latestMessageWebhook?->event_type,
                'last_account_update_webhook_at' => $latestAccountUpdate?->created_at,
                'last_smb_message_echoes_at' => $latestSmbEcho?->created_at,
                'smb_message_echoes_count' => WhatsappWebhookEvent::query()
                    ->where('event_type', 'webhook_post')
                    ->where('payload', 'like', '%smb_message_echoes%')
                    ->count(),
                'last_parsed_outbound_app_at' => $latestParsedOutboundApp?->created_at,
                'last_webhook_parse_error' => $latestWebhookParseError?->processing_error,
                'history_events_received' => $historyEventsReceived,
                'history_messages_imported' => $historyMessagesImported,
                'history_import_errors' => $historyImportErrors,
            ],
            'three_sixty_dialog' => [
                'provider_active' => config('services.whatsapp.provider', 'meta_direct') === '360dialog',
                'webhook_url' => url('/webhooks/whatsapp/360dialog'),
                'base_url' => config('services.360dialog.base_url'),
                'api_key_configured' => filled(config('services.360dialog.api_key')),
                'phone_number_id' => config('services.360dialog.phone_number_id'),
                'waba_id' => config('services.360dialog.waba_id'),
                'last_webhook_received_at' => $latest360DialogWebhook?->created_at,
                'last_raw_event_type' => $latest360DialogWebhook?->raw_event_type ?: $latest360DialogWebhook?->event_type,
                'last_processing_error' => $latest360DialogError?->processing_error,
                'smb_message_echoes_count' => WhatsappWebhookEvent::query()->where('provider', '360dialog')->where('event_type', 'message_outbound_app')->count(),
                'inbound_messages_count' => WhatsappWebhookEvent::query()->where('provider', '360dialog')->where('event_type', 'message_inbound')->count(),
            ],
        ]);
    }

    public function storeConnectionDiagnostic(Request $request): JsonResponse
    {
        $data = $request->validate([
            'connection_type' => ['nullable', Rule::in(['business_app_coexistence'])],
            'status' => ['nullable', Rule::in(['pending', 'failed', 'needs_verification'])],
            'waba_id' => ['nullable', 'string', 'max:120'],
            'phone_number_id' => ['nullable', 'string', 'max:120'],
            'business_id' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:60'],
            'platform_type' => ['nullable', 'string', 'max:80'],
            'phone_status' => ['nullable', 'string', 'max:80'],
            'name_status' => ['nullable', 'string', 'max:80'],
            'quality_rating' => ['nullable', 'string', 'max:80'],
            'coexistence_enabled' => ['nullable', 'boolean'],
            'message_sync_enabled' => ['nullable', 'boolean'],
            'subscribed_apps_status' => ['nullable', 'string', 'max:120'],
            'access_token_reference' => ['nullable', 'string', 'max:255'],
            'last_error' => ['nullable', 'string'],
            'raw_meta_response' => ['nullable', 'array'],
        ]);

        $connection = WhatsappConnection::create([
            ...$data,
            'connection_type' => $data['connection_type'] ?? 'business_app_coexistence',
            'status' => $data['status'] ?? 'pending',
            'is_active' => false,
            'created_by' => $request->user()?->id,
        ]);

        $this->audit->log($request, 'whatsapp.connection.diagnostic_saved', WhatsappConnection::class, $connection->id, null, $connection->toArray());

        return response()->json($connection, 201);
    }

    public function embeddedSignupConfig(): JsonResponse
    {
        $account = WhatsappAccount::query()->first();
        $graphVersion = trim((string) config('services.whatsapp.graph_version', 'v25.0'), '/');

        return response()->json([
            'app_id' => config('services.whatsapp.meta_app_id'),
            'config_id' => config('services.whatsapp.embedded_signup_config_id'),
            'feature' => config('services.whatsapp.embedded_signup_feature', 'app_only_install'),
            'feature_type' => config('services.whatsapp.embedded_signup_feature_type', 'whatsapp_business_app_onboarding'),
            'session_info_version' => (int) config('services.whatsapp.embedded_signup_session_info_version', 3),
            'graph_version' => $graphVersion,
            'callback_url' => config('services.whatsapp.embedded_signup_callback_url') ?: url('/api/whatsapp/embedded-signup/callback'),
            'existing_expected_phone' => config('services.whatsapp.expected_phone', '+44 20 7078 8885'),
            'expected_business_name' => config('services.whatsapp.expected_business_name', 'Rao Rashid Hameed'),
            'expected_waba_name' => config('services.whatsapp.expected_waba_name', 'R R Travels Limited'),
            'existing_waba_id' => config('services.whatsapp.business_account_id'),
            'existing_phone_number_id' => config('services.whatsapp.phone_number_id'),
            'existing_phone' => $account?->phone_number,
            'ready' => filled(config('services.whatsapp.meta_app_id')) && filled(config('services.whatsapp.embedded_signup_config_id')),
        ]);
    }

    public function embeddedSignupCallback(Request $request): JsonResponse
    {
        $payload = $request->all();
        $ids = $this->extractEmbeddedSignupIds($payload);
        $expectedPhone = (string) config('services.whatsapp.expected_phone', '+44 20 7078 8885');
        $expectedBusinessName = (string) config('services.whatsapp.expected_business_name', 'Rao Rashid Hameed');
        $expectedWabaName = (string) config('services.whatsapp.expected_waba_name', 'R R Travels Limited');
        $lastError = $this->detectEmbeddedSignupError($payload, $ids, $expectedPhone, $expectedBusinessName, $expectedWabaName);
        $status = $lastError ? 'failed' : 'pending';

        $connection = WhatsappConnection::create([
            'connection_type' => 'business_app_coexistence',
            'status' => $status,
            'is_active' => false,
            'waba_id' => $ids['waba_id'],
            'phone_number_id' => $ids['phone_number_id'],
            'business_id' => $ids['business_id'],
            'phone' => $ids['phone'],
            'coexistence_enabled' => $this->payloadHasAny($payload, ['coexistence', 'co-existence']),
            'message_sync_enabled' => $this->payloadHasAny($payload, ['message_sync', 'message sync', 'sync enabled']),
            'access_token_reference' => $this->tokenReferenceFromPayload($payload),
            'last_error' => $lastError,
            'raw_meta_response' => $payload,
            'created_by' => $request->user()?->id,
        ]);

        if ($connection->phone_number_id) {
            $phoneDiagnostics = $this->readMetaPhoneDiagnostics($connection->phone_number_id);
            if (! ($phoneDiagnostics['ok'] ?? false)) {
                $connection->last_error = trim(($connection->last_error ? $connection->last_error.' ' : '').$this->metaErrorMessage($phoneDiagnostics));
            }

            $phoneData = $phoneDiagnostics['data'] ?? [];
            $connection->platform_type = $phoneData['platform_type'] ?? $connection->platform_type;
            $connection->phone_status = $phoneData['status'] ?? $connection->phone_status;
            $connection->name_status = $phoneData['name_status'] ?? $connection->name_status;
            $connection->quality_rating = $phoneData['quality_rating'] ?? $connection->quality_rating;
            $connection->phone = $connection->phone ?: ($phoneData['display_phone_number'] ?? null);
            if (($phoneData['display_phone_number'] ?? null) && $this->normalizePhone($phoneData['display_phone_number']) !== $this->normalizePhone($expectedPhone)) {
                $connection->last_error = trim(($connection->last_error ? $connection->last_error.' ' : '').'Graph API phone number does not match the expected RR Travels number.');
            }
        }

        if ($connection->waba_id) {
            $appsDiagnostics = $this->readMetaSubscribedAppsDiagnostics($connection->waba_id);
            $connection->subscribed_apps_status = ($appsDiagnostics['ok'] ?? false)
                ? 'checked'
                : 'check_failed';
            if (! ($appsDiagnostics['ok'] ?? false)) {
                $connection->last_error = trim(($connection->last_error ? $connection->last_error.' ' : '').$this->metaErrorMessage($appsDiagnostics));
            }
        }

        if ($connection->last_error && $connection->status !== 'failed') {
            $connection->status = 'needs_verification';
        }

        $connection->is_active = false;
        $connection->save();

        $this->audit->log($request, 'whatsapp.embedded_signup.callback_saved', WhatsappConnection::class, $connection->id, null, $connection->toArray());

        return response()->json([
            'connection' => $connection,
            'active_changed' => false,
            'message' => $connection->status === 'failed'
                ? 'Meta Embedded Signup attempt saved as failed diagnostics. Existing WhatsApp setup was not changed.'
                : 'Meta Embedded Signup attempt saved for review. Existing WhatsApp setup was not changed.',
        ], $connection->status === 'failed' ? 422 : 201);
    }

    private function readMetaPhoneDiagnostics(?string $phoneNumberId = null): array
    {
        if (app()->environment('testing')) {
            return ['ok' => true, 'data' => []];
        }

        $phoneNumberId = (string) ($phoneNumberId ?: config('services.whatsapp.phone_number_id'));
        $token = (string) config('services.whatsapp.access_token');

        if ($token === '' || $phoneNumberId === '') {
            return ['ok' => false, 'error' => 'WhatsApp access token or phone number ID is not configured.'];
        }

        try {
            $graphVersion = trim((string) config('services.whatsapp.graph_version', 'v25.0'), '/');
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(10)
                ->get("https://graph.facebook.com/{$graphVersion}/{$phoneNumberId}", [
                    'fields' => 'id,display_phone_number,verified_name,quality_rating,platform_type,status,name_status',
                ]);

            return [
                'ok' => $response->successful(),
                'status' => $response->status(),
                'data' => $response->json(),
            ];
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => $exception->getMessage()];
        }
    }

    private function readMetaSubscribedAppsDiagnostics(?string $wabaId = null): array
    {
        if (app()->environment('testing')) {
            return ['ok' => true, 'data' => ['data' => []]];
        }

        $wabaId = (string) ($wabaId ?: config('services.whatsapp.business_account_id'));
        $token = (string) config('services.whatsapp.access_token');

        if ($token === '' || $wabaId === '') {
            return ['ok' => false, 'error' => 'WhatsApp access token or WABA ID is not configured.'];
        }

        try {
            $graphVersion = trim((string) config('services.whatsapp.graph_version', 'v25.0'), '/');
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(10)
                ->get("https://graph.facebook.com/{$graphVersion}/{$wabaId}/subscribed_apps");

            return [
                'ok' => $response->successful(),
                'status' => $response->status(),
                'data' => $response->json(),
            ];
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => $exception->getMessage()];
        }
    }

    private function extractEmbeddedSignupIds(array $payload): array
    {
        $data = $payload['data'] ?? $payload;
        $phone = $data['phone'] ?? $data['phone_number'] ?? $data['display_phone_number'] ?? data_get($payload, 'phone.display_phone_number');

        return [
            'waba_id' => $data['waba_id'] ?? $data['whatsapp_business_account_id'] ?? $data['business_account_id'] ?? data_get($payload, 'waba.id'),
            'phone_number_id' => $data['phone_number_id'] ?? data_get($payload, 'phone_number.id') ?? data_get($payload, 'phone.id'),
            'business_id' => $data['business_id'] ?? $data['business_manager_id'] ?? data_get($payload, 'business.id'),
            'business_name' => $data['business_name'] ?? $data['business_portfolio_name'] ?? data_get($payload, 'business.name'),
            'waba_name' => $data['waba_name'] ?? $data['whatsapp_business_account_name'] ?? data_get($payload, 'waba.name'),
            'phone' => $phone,
        ];
    }

    private function detectEmbeddedSignupError(array $payload, array $ids, string $expectedPhone, string $expectedBusinessName, string $expectedWabaName): ?string
    {
        $payloadText = strtolower(json_encode($payload));

        foreach (['delete', 'remove', 'migrate', 'migration', 'replace', 'disconnect', 'deactivate', 'create whatsapp business account', 'create a whatsapp business account', 'new whatsapp business account'] as $unsafeWord) {
            if (str_contains($payloadText, $unsafeWord)) {
                return 'Unsafe Meta response detected. It appears to mention '.$unsafeWord.'. Existing WhatsApp Business App was not changed.';
            }
        }

        foreach (['cancel', 'cancelled', 'denied', 'failed'] as $failureWord) {
            if (str_contains($payloadText, $failureWord)) {
                return 'Meta Embedded Signup did not complete successfully. Existing WhatsApp Business App was not changed.';
            }
        }

        $error = data_get($payload, 'error.message') ?? data_get($payload, 'error_description') ?? data_get($payload, 'message');
        if ($error && $this->payloadHasAny(['error' => $error], ['error', 'failed', 'denied', 'cancel'])) {
            return (string) $error;
        }

        if (! $ids['waba_id'] || ! $ids['phone_number_id']) {
            return 'Meta did not return the required WABA ID and Phone Number ID.';
        }

        if ($ids['waba_id'] !== (string) config('services.whatsapp.business_account_id')) {
            return 'Returned WABA ID does not match the existing R R Travels Limited WhatsApp Business Account. Existing setup was not changed.';
        }

        if ($ids['phone'] && $this->normalizePhone($ids['phone']) !== $this->normalizePhone($expectedPhone)) {
            return 'Returned phone number does not match the expected RR Travels number.';
        }

        if ($ids['business_name'] && $this->normalizeName($ids['business_name']) !== $this->normalizeName($expectedBusinessName)) {
            return 'Returned business portfolio does not match '.$expectedBusinessName.'. Existing setup was not changed.';
        }

        if ($ids['waba_name'] && $this->normalizeName($ids['waba_name']) !== $this->normalizeName($expectedWabaName)) {
            return 'Returned WhatsApp Business Account does not match '.$expectedWabaName.'. Existing setup was not changed.';
        }

        return null;
    }

    private function payloadHasAny(array $payload, array $needles): bool
    {
        $payloadText = strtolower(json_encode($payload));

        foreach ($needles as $needle) {
            if (str_contains($payloadText, strtolower($needle))) {
                return true;
            }
        }

        return false;
    }

    private function normalizePhone(?string $phone): string
    {
        return preg_replace('/\D+/', '', (string) $phone) ?: '';
    }

    private function normalizeName(?string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', strtolower((string) $name)));
    }

    private function tokenReferenceFromPayload(array $payload): ?string
    {
        if (data_get($payload, 'access_token')) {
            return 'embedded_signup_payload_access_token';
        }

        if (data_get($payload, 'code')) {
            return 'embedded_signup_code';
        }

        return null;
    }

    private function metaErrorMessage(array $diagnostics): string
    {
        return (string) ($diagnostics['error'] ?? data_get($diagnostics, 'data.error.message') ?? 'Meta diagnostics check failed.');
    }

    public function verifyWebhook(Request $request)
    {
        $mode = $request->query('hub_mode') ?? $request->query('hub.mode');
        $token = $request->query('hub_verify_token') ?? $request->query('hub.verify_token');
        $challenge = $request->query('hub_challenge') ?? $request->query('hub.challenge');

        if ($mode === 'subscribe' && hash_equals((string) config('services.whatsapp.verify_token'), (string) $token)) {
            return response((string) $challenge, 200);
        }

        abort(403, 'Webhook verification failed.');
    }

    public function receiveWebhook(Request $request): JsonResponse
    {
        abort_unless($this->hasValidWebhookSignature($request), 403, 'Invalid WhatsApp webhook signature.');

        $storedMessages = [];
        $payload = $request->all();

        $rawEvent = $this->storeWebhookEvent(
            'webhook_post',
            $payload,
            null,
            null,
            'received',
            'meta_direct',
            $this->detect360DialogRawEventType($payload),
        );

        foreach (($payload['entry'] ?? []) as $entry) {
            foreach (($entry['changes'] ?? []) as $change) {
                $value = $change['value'] ?? [];
                $field = strtolower((string) ($change['field'] ?? ''));
                $isSmbEchoChange = in_array($field, ['smb_message_echoes', 'message_echoes'], true)
                    || ! empty($value['smb_message_echoes'])
                    || ! empty($value['message_echoes']);

                if (! $isSmbEchoChange) {
                    foreach (($value['messages'] ?? []) as $incoming) {
                        if ($this->isMetaDashboardTestMessage($incoming, $value)) {
                            $this->storeWebhookEvent('meta_test_message', $incoming, (string) ($incoming['id'] ?? ''), null, 'ignored');

                            continue;
                        }

                        $storedMessages[] = $this->storeWebhookMessage($incoming, $value);
                    }
                }

                foreach (($value['statuses'] ?? []) as $status) {
                    $this->updateMessageStatus($status);
                }

                foreach (($value['history'] ?? []) as $history) {
                    $this->storeWebhookEvent('history', (array) $history, (string) ($history['id'] ?? ''), null, (string) ($history['status'] ?? 'received'));
                    $historyResult = $this->historyProcessor->process((array) $history, (array) $value);
                    $storedMessages = [...$storedMessages, ...array_map(
                        fn (WhatsappMessage $message): array => [
                            ...$message->toArray(),
                            'conversation' => $message->conversation_id
                                ? WhatsappConversation::find($message->conversation_id)?->toArray()
                                : null,
                        ],
                        $historyResult['messages'],
                    )];
                }
            }
        }

        if ($this->smbEchoProcessor->hasEchoes($payload)) {
            $echoResult = $this->smbEchoProcessor->processPayload($payload, $rawEvent);
            $storedMessages = [...$storedMessages, ...$echoResult['messages']];
        }

        $notification = RealtimeNotification::create([
            'role' => 'Admin',
            'type' => 'whatsapp',
            'title' => count($storedMessages) > 0 ? 'New WhatsApp message received' : 'WhatsApp webhook received',
            'body' => count($storedMessages).' message(s) processed from Cloud API.',
            'link' => 'whatsapp',
        ]);

        $this->audit->log($request, 'whatsapp.webhook.received', 'webhook', null, null, $request->all());
        $this->broadcaster->broadcast('notification', $notification->toArray(), 'role:Admin');

        return response()->json([
            'received' => true,
            'messages_stored' => count($storedMessages),
        ]);
    }

    public function receive360DialogWebhook(Request $request): JsonResponse
    {
        abort_unless($this->hasValid360DialogWebhookSecret($request), 403, 'Invalid 360dialog webhook secret.');

        $payload = $request->all();
        $event = WhatsappWebhookEvent::create([
            'provider' => '360dialog',
            'event_type' => '360dialog_webhook_post',
            'raw_event_type' => $this->detect360DialogRawEventType($payload),
            'status' => 'queued',
            'payload' => $payload,
        ]);

        Process360DialogWebhook::dispatch($event->id);

        return response()->json([
            'received' => true,
            'provider' => '360dialog',
            'event_id' => $event->id,
        ]);
    }

    public function conversations(Request $request): JsonResponse
    {
        // WHATSAPP_MEDIA_GLOBAL_TRUTH_V1
        // WHATSAPP_MEDIA_GLOBAL_TRUTH_V1_CONVERSATIONS
        // Keep every current Telnyx media type in the shared operational inbox.
        $search = trim((string) $request->query('search', ''));

        // WHATSAPP_EXACT_CONVERSATION_OPEN_V1
        $requestedConversationId = max(
            0,
            (int) $request->query(
                'conversation_id',
                0
            )
        );

        $mode = 'live';
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(20, (int) $request->query('per_page', 50)));
        $paginated = $request->boolean('paginated');
        $query = WhatsappConversation::query()
            ->leftJoin('crm_leads', 'crm_leads.id', '=', 'whatsapp_conversations.lead_id')
            ->select('whatsapp_conversations.*')
            ->orderByDesc('whatsapp_conversations.last_message_at')
            ->orderByDesc('whatsapp_conversations.updated_at');
        // WHATSAPP_NEW_ASSIGNED_OPERATIONAL_INBOX_V3B
        //
        // Operational WhatsApp start:
        // 28 July 2026 00:00 Europe/London.
        //
        // Agent rules:
        // - only conversations assigned to that Agent
        // - new Telnyx WhatsApp activity is visible
        // - assigned Meta Ads leads remain visible
        // - previous WhatsApp history stays stored but hidden
        $operationalCutoff =
            \Carbon\CarbonImmutable::parse(
                '2026-07-28 00:00:00',
                'Europe/London'
            )
                ->utc()
                ->toDateTimeString();

        $currentInboxUser =
            $request->user();

        $query->where(
            function (
                $visibleConversations
            ) use (
                $operationalCutoff
            ): void {
                $visibleConversations
                    ->whereExists(
                        function (
                            $liveMessages
                        ) use (
                            $operationalCutoff
                        ): void {
                            $liveMessages
                                ->selectRaw('1')
                                ->from(
                                    'whatsapp_messages '
                                    .'as live_messages'
                                )
                                ->whereColumn(
                                    'live_messages'
                                    .'.conversation_id',
                                    'whatsapp_conversations'
                                    .'.id'
                                )
                                ->where(
                                    'live_messages'
                                    .'.message_type',
                                    'whatsapp'
                                )
                                ->whereRaw(
                                    "JSON_UNQUOTE("
                                    ."JSON_EXTRACT("
                                    ."live_messages.payload, "
                                    ."'$.provider'"
                                    .")) = ?",
                                    ['telnyx']
                                )
                                ->whereRaw(
                                    "COALESCE("
                                    ."JSON_UNQUOTE("
                                    ."JSON_EXTRACT("
                                    ."live_messages.payload, "
                                    ."'$.source'"
                                    .")), '') <> ?",
                                    ['history']
                                )
                                ->whereRaw(
                                    "COALESCE("
                                    ."live_messages"
                                    .".canonical_order_at, "
                                    ."live_messages"
                                    .".whatsapp_timestamp, "
                                    ."live_messages.sent_at, "
                                    ."live_messages.created_at"
                                    .") >= ?",
                                    [
                                        $operationalCutoff,
                                    ]
                                );
                        }
                    )
                    ->orWhere(
                        function (
                            $assignedMetaLead
                        ): void {
                            $assignedMetaLead
                                ->whereRaw(
                                    "LOWER("
                                    ."COALESCE("
                                    ."crm_leads.source, "
                                    ."''"
                                    .")) IN (?, ?)",
                                    [
                                        'meta_ads',
                                        'meta_lead_form',
                                    ]
                                )
                                ->whereRaw(
                                    'COALESCE('
                                    .'crm_leads.first_inquiry_at, '
                                    .'crm_leads.created_at'
                                    .') >= ?',
                                    ['2026-07-28 00:00:00']
                                )
                                ->whereNotNull(
                                    'crm_leads'
                                    .'.assigned_agent_id'
                                );
                        }
                    )
                    // ZOYA_VERIFIED_LEAD_EXCEPTION_V2_WHATSAPP
                    ->orWhere(
                        'whatsapp_conversations.id',
                        1270
                    )
                    ->orWhere(
                        'crm_leads.id',
                        3898
                    );
            }
        );

        if (
            $currentInboxUser?->isAgent()
            && ! $currentInboxUser
                ?->isInquiryManager()
            && ! $currentInboxUser
                ?->isAdmin()
        ) {
            $query->where(
                function (
                    $agentAssignment
                ) use (
                    $currentInboxUser
                ): void {
                    $agentAssignment
                        ->where(
                            'whatsapp_conversations'
                            .'.assigned_to',
                            $currentInboxUser->id
                        )
                        ->orWhere(
                            'crm_leads'
                            .'.assigned_agent_id',
                            $currentInboxUser->id
                        );
                }
            );
        }

        if ($requestedConversationId > 0) {
            $query->where(
                'whatsapp_conversations.id',
                $requestedConversationId
            );
        }

        if (
            $search !== ''
            && $requestedConversationId <= 0
        ) {
            $like = '%'.strtolower($search).'%';
            $digits =
                preg_replace('/\D+/', '', $search)
                ?: '';

            // WHATSAPP_PHONE_SEARCH_FASTPATH_V1
            //
            // A phone-number lookup should not run the expensive
            // message/contact/lead/customer correlated text search.
            // Exact phone searches are resolved directly against
            // the conversation and linked lead phone fields.
            if (strlen($digits) >= 7) {
                $phoneVariants = array_values(
                    array_unique(
                        array_filter(
                            [
                                trim($search),
                                $digits,
                                '+'.$digits,
                                'p:'.$digits,
                                'p:+'.$digits,
                            ],
                            fn ($value): bool =>
                                $value !== ''
                        )
                    )
                );

                $query->where(
                    function (
                        $phoneSearch
                    ) use (
                        $digits,
                        $phoneVariants
                    ): void {
                        $phoneSearch
                            ->whereIn(
                                'whatsapp_conversations.phone',
                                $phoneVariants
                            )
                            ->orWhere(
                                'crm_leads.normalized_phone',
                                $digits
                            )
                            ->orWhereRaw(
                                $this->normalizedPhoneSql(
                                    'whatsapp_conversations.phone'
                                ).' = ?',
                                [$digits]
                            );
                    }
                );
            } else {
                $query->where(function ($nested) use ($like, $digits, $operationalCutoff): void {
                    $nested->whereRaw('LOWER(whatsapp_conversations.customer_name) like ?', [$like])
                        ->orWhereRaw('LOWER(whatsapp_conversations.phone) like ?', [$like])
                        ->orWhereExists(function ($messageSearch) use ($like, $operationalCutoff): void {
                            $messageSearch->selectRaw('1')
                                ->from('whatsapp_messages as search_messages')
                                ->whereColumn('search_messages.conversation_id', 'whatsapp_conversations.id')
                                ->where('search_messages.message_type', 'whatsapp')
                                ->whereRaw(
                                    "JSON_UNQUOTE(JSON_EXTRACT(search_messages.payload, '$.provider')) = ?",
                                    ['telnyx']
                                )
                                ->whereRaw(
                                    "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(search_messages.payload, '$.source')), '') <> ?",
                                    ['history']
                                )
                                ->whereRaw(
                                    "COALESCE(search_messages.canonical_order_at, search_messages.whatsapp_timestamp, search_messages.sent_at, search_messages.created_at) >= ?",
                                    [$operationalCutoff]
                                )
                                ->whereRaw('LOWER(search_messages.body) like ?', [$like]);
                        })
                        ->when(Schema::hasTable('crm_contact_book'), function ($searchQuery) use ($like, $digits): void {
                            $searchQuery->orWhereExists(function ($contactSearch) use ($like, $digits): void {
                                $contactSearch->selectRaw('1')
                                    ->from('crm_contact_book as search_contacts')
                                    ->whereRaw(
                                        $this->normalizedPhoneSql('search_contacts.normalized_phone')
                                        .' = '
                                        .$this->normalizedPhoneSql('whatsapp_conversations.phone')
                                    )
                                    ->where(function ($contacts) use ($like, $digits): void {
                                        $contacts->whereRaw('LOWER(search_contacts.name) like ?', [$like])
                                            ->orWhereRaw('LOWER(search_contacts.phone) like ?', [$like]);

                                        if ($digits !== '') {
                                            $contacts->orWhere(
                                                'search_contacts.normalized_phone',
                                                'like',
                                                '%'.$digits.'%'
                                            );
                                        }
                                    });
                            });
                        })
                        ->orWhereExists(function ($leadSearch) use ($like, $digits): void {
                            $leadSearch->selectRaw('1')
                                ->from('crm_leads as search_leads')
                                ->where(function ($leadLink): void {
                                    $leadLink
                                        ->whereColumn(
                                            'search_leads.id',
                                            'whatsapp_conversations.lead_id'
                                        )
                                        ->orWhere(function ($phones): void {
                                            $this->whereLeadPhoneMatchesConversation(
                                                $phones,
                                                'search_leads',
                                                'whatsapp_conversations.phone'
                                            );
                                        });
                                })
                                ->where(function ($leadNames) use ($like, $digits): void {
                                    $leadNames
                                        ->whereRaw(
                                            'LOWER(search_leads.name) like ?',
                                            [$like]
                                        )
                                        ->orWhereRaw(
                                            'LOWER(search_leads.phone) like ?',
                                            [$like]
                                        );

                                    if ($digits !== '') {
                                        $leadNames->orWhere(
                                            'search_leads.normalized_phone',
                                            'like',
                                            '%'.$digits.'%'
                                        );
                                    }
                                });
                        })
                        ->orWhereExists(function ($customerSearch) use ($like): void {
                            $customerSearch
                                ->selectRaw('1')
                                ->from('crm_customers as search_customers')
                                ->where(function ($customers): void {
                                    $conversationPhone =
                                        $this->normalizedPhoneSql(
                                            'whatsapp_conversations.phone'
                                        );

                                    $customers
                                        ->whereColumn(
                                            'search_customers.id',
                                            'whatsapp_conversations.customer_id'
                                        )
                                        ->orWhereRaw(
                                            $this->normalizedPhoneSql(
                                                'search_customers.phone'
                                            )
                                            .' = '
                                            .$conversationPhone
                                        );
                                })
                                ->whereRaw(
                                    'LOWER(search_customers.name) like ?',
                                    [$like]
                                );
                        });
                });
            }
        }

        $total = (clone $query)->count();
        $conversationModels = $query
            ->offset(($page - 1) * $perPage)
            ->limit($paginated ? $perPage : 100)
            ->get();
        $latestMessages = WhatsappMessage::query()
            ->whereIn('conversation_id', $conversationModels->pluck('id'))
            ->whereRaw(
                "JSON_UNQUOTE(JSON_EXTRACT(whatsapp_messages.payload, '$.provider')) = ?",
                ['telnyx']
            )
            ->whereRaw(
                "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(whatsapp_messages.payload, '$.source')), '') <> ?",
                ['history']
            )
            ->whereRaw(
                "COALESCE(whatsapp_messages.canonical_order_at, whatsapp_messages.whatsapp_timestamp, whatsapp_messages.sent_at, whatsapp_messages.created_at) >= ?",
                [$operationalCutoff]
            )
            ->tap(fn ($query) => WhatsappMessageOrdering::applyDescending($query))
            ->get()
            ->groupBy('conversation_id')
            ->map->first();
        $historyCounts = collect();
        $messageCounts = WhatsappMessage::query()
            ->whereIn('conversation_id', $conversationModels->pluck('id'))
            ->whereRaw(
                "JSON_UNQUOTE(JSON_EXTRACT(whatsapp_messages.payload, '$.provider')) = ?",
                ['telnyx']
            )
            ->whereRaw(
                "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(whatsapp_messages.payload, '$.source')), '') <> ?",
                ['history']
            )
            ->whereRaw(
                "COALESCE(whatsapp_messages.canonical_order_at, whatsapp_messages.whatsapp_timestamp, whatsapp_messages.sent_at, whatsapp_messages.created_at) >= ?",
                [$operationalCutoff]
            )
            ->selectRaw('conversation_id, COUNT(*) as total')
            ->groupBy('conversation_id')
            ->pluck('total', 'conversation_id');
        $matchingMessages = collect();
        if ($search !== '') {
            $matchingMessages = WhatsappMessage::query()
                ->whereIn('conversation_id', $conversationModels->pluck('id'))
                ->whereRaw(
                    "JSON_UNQUOTE(JSON_EXTRACT(whatsapp_messages.payload, '$.provider')) = ?",
                    ['telnyx']
                )
                ->whereRaw(
                    "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(whatsapp_messages.payload, '$.source')), '') <> ?",
                    ['history']
                )
                ->whereRaw(
                    "COALESCE(whatsapp_messages.canonical_order_at, whatsapp_messages.whatsapp_timestamp, whatsapp_messages.sent_at, whatsapp_messages.created_at) >= ?",
                    [$operationalCutoff]
                )
                ->whereRaw('LOWER(body) like ?', ['%'.strtolower($search).'%'])
                ->tap(fn ($query) => WhatsappMessageOrdering::applyDescending($query))
                ->get()
                ->groupBy('conversation_id')
                ->map->first();
        }
        $linkedLeads = DB::table('crm_leads')
            ->leftJoin('users', 'users.id', '=', 'crm_leads.assigned_agent_id')
            ->whereIn('crm_leads.id', $conversationModels->pluck('lead_id')->filter()->unique())
            ->get(['crm_leads.id', 'crm_leads.name', 'crm_leads.phone', 'crm_leads.normalized_phone', 'crm_leads.name_source', 'crm_leads.assigned_agent_id', 'users.name as assigned_agent_name'])
            ->keyBy('id');
        $phoneMatchedLeads = $this->leadMatchesForConversations($conversationModels);
        $conversationAssignments = DB::table('users')
            ->whereIn('id', $conversationModels->pluck('assigned_to')->filter()->unique())
            ->pluck('name', 'id');
        $customers = DB::table('crm_customers')
            ->whereIn('id', $conversationModels->pluck('customer_id')->filter()->unique())
            ->get(['id', 'name', 'phone', 'name_source'])
            ->keyBy('id');
        $leads = DB::table('crm_leads')
            ->whereIn('id', $conversationModels->pluck('lead_id')->filter()->unique())
            ->get(['id', 'name', 'phone', 'name_source'])
            ->keyBy('id');

        $conversations = $conversationModels->map(function (WhatsappConversation $conversation) use ($request, $latestMessages, $historyCounts, $messageCounts, $matchingMessages, $linkedLeads, $phoneMatchedLeads, $conversationAssignments, $customers, $leads): array {
            $row = $conversation->toArray();
            $latestMessage = $latestMessages->get($conversation->id);
            $matchingMessage = $matchingMessages->get($conversation->id);
            $leadAssignment = $conversation->lead_id
                ? $linkedLeads->get($conversation->lead_id)
                : $phoneMatchedLeads->get($this->normalizedPhoneDigits($conversation->phone));
            $effectiveAssignedTo = $leadAssignment ? $leadAssignment->assigned_agent_id : $conversation->assigned_to;
            $effectiveName = $this->effectiveConversationName(
                $conversation,
                $conversation->customer_id ? $customers->get($conversation->customer_id) : null,
                $conversation->lead_id ? $leads->get($conversation->lead_id) : $leadAssignment,
                $latestMessage,
            );
            unset($row['latest_message']);

            return [
                ...$row,
                'raw_customer_name' => $conversation->customer_name,
                'customer_name' => $effectiveName,
                'effective_customer_name' => $effectiveName,
                'effective_lead_id' => $leadAssignment?->id,
                'lead_name' => $leadAssignment?->name,
                'customer_profile_name' => $conversation->customer_id ? $customers->get($conversation->customer_id)?->name : null,
                'lead_assigned_agent_id' => $leadAssignment?->assigned_agent_id,
                'lead_assigned_agent_name' => $leadAssignment?->assigned_agent_name,
                'effective_assigned_to' => $effectiveAssignedTo,
                'effective_assigned_agent_name' => $leadAssignment
                    ? $leadAssignment->assigned_agent_name
                    : ($effectiveAssignedTo ? $conversationAssignments->get($effectiveAssignedTo) : null),
                'can_send_media' => $this->canSendMediaForUser($request, $conversation),
                'can_reply' => $request->user()?->isAdmin()
                    || $request->user()?->isInquiryManager()
                    || $this->canSendMediaForUser($request, $conversation),
                ...$this->serviceWindowState($conversation),
                'last_message_preview' => $latestMessage ? $this->messageTextResolver->forModel($latestMessage) : null,
                'last_message_direction' => $latestMessage?->direction,
                'last_message_status' => $latestMessage?->status,
                'last_message_type' => $latestMessage?->message_type,
                'last_message_mime_type' => $latestMessage?->mime_type,
                'last_message_filename' => $latestMessage?->filename,
                'last_message_media_url' => $latestMessage?->media_url,
                'last_message_media_id' => $latestMessage?->media_id,
                'last_message_local_path' => $latestMessage?->local_path,
                'last_message_time' => $latestMessage?->created_at,
                'message_count' => (int) ($messageCounts->get($conversation->id) ?? 0),
                'history_message_count' => (int) ($historyCounts->get($conversation->id) ?? 0),
                'has_imported_history' => (int) ($historyCounts->get($conversation->id) ?? 0) > 0,
                'matching_message_preview' => $matchingMessage ? $this->messageTextResolver->forModel($matchingMessage) : null,
                'matching_message_time' => $matchingMessage?->created_at,
            ];
        });

        if (! $paginated) {
            return response()->json($conversations);
        }

        return response()->json([
            'data' => $conversations,
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'showing' => min($total, $page * $perPage),
                'has_more' => $page * $perPage < $total,
                'mode' => $mode,
            ],
        ]);
    }

    public function storeConversation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['nullable', 'integer', 'exists:crm_customers,id'],
            'lead_id' => ['nullable', 'integer', 'exists:crm_leads,id'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:60'],
            'status' => ['required', Rule::in(['Open', 'Pending', 'Closed'])],
            'priority' => ['required', Rule::in(['Low', 'Normal', 'High'])],
            'notes' => ['nullable', 'string'],
            'labels' => ['nullable', 'array'],
            'labels.*' => ['string', 'max:40'],
        ]);

        if (blank($data['customer_id'] ?? null)) {
            $customer = $this->matcher->match($data['phone']);
            $data['customer_id'] = $customer?->id;
            $data['customer_name'] = $data['customer_name'] ?: $customer?->name;
        }

        $data['phone'] = $this->matcher->normalize($data['phone']);

        // WHATSAPP_META_LEAD_CONVERSATION_LINK_V1
        //
        // A conversation created from an assigned Meta lead must
        // inherit that lead ID and agent assignment. This prevents
        // the new chat from appearing as Unassigned and disappearing
        // from the assigned agent's WhatsApp inbox after refresh.
        $conversationPhoneDigits = preg_replace(
            '/\\D+/',
            '',
            (string) $data['phone']
        ) ?: '';

        $conversationPhoneSuffix =
            strlen($conversationPhoneDigits) > 10
                ? substr(
                    $conversationPhoneDigits,
                    -10
                )
                : $conversationPhoneDigits;

        $matchedAssignedLead = null;

        if ($conversationPhoneSuffix !== '') {
            $leadNormalizedPhoneSql =
                $this->normalizedPhoneSql(
                    'crm_leads.normalized_phone'
                );

            $leadPhoneSql =
                $this->normalizedPhoneSql(
                    'crm_leads.phone'
                );

            $matchedAssignedLead =
                DB::table('crm_leads')
                    ->whereNotNull(
                        'assigned_agent_id'
                    )
                    ->where(
                        function ($phones) use (
                            $leadNormalizedPhoneSql,
                            $leadPhoneSql,
                            $conversationPhoneSuffix
                        ): void {
                            $phones
                                ->whereRaw(
                                    "RIGHT({$leadNormalizedPhoneSql}, 10) = ?",
                                    [
                                        $conversationPhoneSuffix,
                                    ]
                                )
                                ->orWhereRaw(
                                    "RIGHT({$leadPhoneSql}, 10) = ?",
                                    [
                                        $conversationPhoneSuffix,
                                    ]
                                );
                        }
                    )
                    ->orderByRaw(
                        "CASE
                            WHEN LOWER(
                                COALESCE(source, '')
                            ) IN (
                                'meta_ads',
                                'meta_lead_form'
                            )
                            THEN 0
                            ELSE 1
                        END"
                    )
                    ->orderByDesc('updated_at')
                    ->orderByDesc('id')
                    ->first([
                        'id',
                        'assigned_agent_id',
                    ]);
        }

        if (
            blank($data['lead_id'] ?? null)
            && $matchedAssignedLead
        ) {
            $data['lead_id'] =
                $matchedAssignedLead->id;
        }

        if (
            blank($data['assigned_to'] ?? null)
            && $matchedAssignedLead
                ?->assigned_agent_id
        ) {
            $data['assigned_to'] =
                $matchedAssignedLead
                    ->assigned_agent_id;
        }

        if (
            $request->user()?->isAgent()
            && ! $request->user()
                ?->isInquiryManager()
            && ! $request->user()
                ?->isAdmin()
        ) {
            if (
                $matchedAssignedLead
                && (int) $matchedAssignedLead
                    ->assigned_agent_id
                    !== (int) $request
                        ->user()->id
            ) {
                abort(
                    403,
                    'This lead is assigned to another agent.'
                );
            }

            $data['assigned_to'] =
                $request->user()->id;

            if (
                filled($data['lead_id'] ?? null)
                && ! DB::table('crm_leads')
                    ->where(
                        'id',
                        $data['lead_id']
                    )
                    ->where(
                        'assigned_agent_id',
                        $request->user()->id
                    )
                    ->exists()
            ) {
                $data['lead_id'] = null;
            }
        } elseif (
            blank($data['assigned_to'] ?? null)
            && $request->user()?->isAgent()
        ) {
            $data['assigned_to'] =
                $request->user()->id;
        }
        if (filled($data['customer_name'] ?? null)) {
            $data['name_source'] = 'manual';
            $data['name_synced_at'] = now();
        }
        $existingConversation = $this->conversationResolver->canonicalForPhoneLead($data['phone'], (int) ($data['lead_id'] ?? 0) ?: null);
        if ($existingConversation) {
            $old = $existingConversation->toArray();
            $existingConversation->update(array_filter($data, fn ($value) => $value !== null));
            $fresh = $existingConversation->fresh();
            $this->audit->log($request, 'whatsapp.conversation.reused', WhatsappConversation::class, $fresh->id, $old, $fresh->toArray());
            $this->broadcaster->broadcast('conversation-updated', $fresh->toArray());

            return response()->json($fresh);
        }
        $conversation = WhatsappConversation::create($data);
        $this->audit->log($request, 'whatsapp.conversation.created', WhatsappConversation::class, $conversation->id, null, $conversation->toArray());
        $this->broadcaster->broadcast('conversation-updated', $conversation->toArray());

        return response()->json($conversation, 201);
    }

    public function updateConversation(Request $request, int $id): JsonResponse
    {
        $conversation = WhatsappConversation::findOrFail($id);
        $this->authorizeConversationRead($request, $conversation);
        $old = $conversation->toArray();

        $data = $request->validate([
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'customer_id' => ['nullable', 'integer', 'exists:crm_customers,id'],
            'lead_id' => ['nullable', 'integer', 'exists:crm_leads,id'],
            'customer_name' => ['sometimes', 'required', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in(['Open', 'Pending', 'Closed'])],
            'priority' => ['sometimes', Rule::in(['Low', 'Normal', 'High'])],
            'notes' => ['nullable', 'string'],
            'labels' => ['nullable', 'array'],
            'labels.*' => ['string', 'max:40'],
        ]);
        if ($request->user()?->isAgent() && ! $request->user()?->isInquiryManager() && ! $request->user()?->isAdmin()) {
            unset($data['assigned_to'], $data['customer_id'], $data['lead_id']);
        }

        $conversation->update($data);
        if (array_key_exists('customer_name', $data) && filled($data['customer_name'] ?? null)) {
            $conversation->forceFill([
                'name_source' => 'manual',
                'name_synced_at' => now(),
            ])->save();
            $this->syncManualConversationName($conversation->fresh(), (string) $data['customer_name']);
        }
        $fresh = $conversation->fresh();
        if (array_key_exists('assigned_to', $data)) {
            $this->leadInquiries->assignConversation($fresh, $data['assigned_to'], $request->user()?->id);
        }
        $this->audit->log($request, 'whatsapp.conversation.updated', WhatsappConversation::class, $conversation->id, $old, $fresh->toArray());
        $this->broadcaster->broadcast('conversation-updated', $fresh->toArray());

        return response()->json($fresh);
    }

    public function assignConversation(Request $request, int $id): JsonResponse
    {
        $conversation = WhatsappConversation::findOrFail($id);
        $old = $conversation->toArray();
        $data = $request->validate([
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $conversation->update($data);
        $fresh = $conversation->fresh();
        $this->leadInquiries->assignConversation($fresh, $data['assigned_to'], $request->user()?->id);
        $this->audit->log($request, 'whatsapp.conversation.assigned', WhatsappConversation::class, $conversation->id, $old, $fresh->toArray());
        $this->broadcaster->broadcast('conversation-updated', $fresh->toArray());

        return response()->json($fresh);
    }

    public function messages(Request $request, int $conversationId): JsonResponse
    {
        // WHATSAPP_MEDIA_GLOBAL_TRUTH_V1_MESSAGES
        // Keep every current Telnyx media type in the shared operational inbox.
        $conversation = WhatsappConversation::findOrFail($conversationId);
        $this->authorizeSharedConversationRead($request, $conversation);
        $this->readStates->markConversationRead($conversation);
        if ($this->canSendMediaForUser($request, $conversation)) {
            $this->leadInquiries->markConversationHandled(
                $conversation,
                $request->user()?->id
            );
        }

        $afterId = max(0, (int) $request->query('after_id', 0));
        $limit = min(200, max(25, (int) $request->query('limit', 100)));

        // WHATSAPP_OPERATIONAL_MESSAGE_HISTORY_V3B
        //
        // Old WhatsApp records remain stored for audit
        // but are not returned to the operational Inbox.
        $operationalCutoff =
            \Carbon\CarbonImmutable::parse(
                '2026-07-28 00:00:00',
                'Europe/London'
            )
                ->utc()
                ->toDateTimeString();

        $messageQuery = WhatsappMessage::query()
            ->with('reactions')
            ->where('conversation_id', $conversationId)
            ->whereRaw(
                "JSON_UNQUOTE(JSON_EXTRACT(whatsapp_messages.payload, '$.provider')) = ?",
                ['telnyx']
            )
            ->select('whatsapp_messages.*')
            ->selectRaw(WhatsappMessageOrdering::canonicalExpression('whatsapp_messages').' as canonical_order_at')
            ->whereRaw(
                "JSON_UNQUOTE(JSON_EXTRACT(whatsapp_messages.payload, '$.provider')) = ?",
                ['telnyx']
            )
            ->whereRaw(
                "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(whatsapp_messages.payload, '$.source')), '') <> ?",
                ['history']
            )
            ->whereRaw(
                "COALESCE(whatsapp_messages.canonical_order_at, whatsapp_messages.whatsapp_timestamp, whatsapp_messages.sent_at, whatsapp_messages.created_at) >= ?",
                [$operationalCutoff]
            );

        if ($afterId > 0) {
            $messages = $messageQuery
                ->where('id', '>', $afterId)
                ->tap(fn ($query) => WhatsappMessageOrdering::applyAscending($query, 'whatsapp_messages'))
                ->limit($limit)
                ->get();
        } else {
            $messages = $messageQuery
                ->tap(fn ($query) => WhatsappMessageOrdering::applyDescending($query, 'whatsapp_messages'))
                ->limit($limit)
                ->get()
                ->sortBy([
                    ['canonical_order_at', 'asc'],
                    ['canonical_order_sequence', 'asc'],
                    ['id', 'asc'],
                ])
                ->values();
        }

        $messages = $messages->map(fn (WhatsappMessage $message): array => $this->serializeWhatsappMessage($message));

        return response()->json($messages);
    }

    public function markConversationRead(Request $request, int $conversationId): JsonResponse
    {
        $conversation = WhatsappConversation::findOrFail($conversationId);
        $this->authorizeSharedConversationRead($request, $conversation);

        $result = $this->readStates->markConversationRead($conversation);
        $fresh = $result['conversation'];

        $this->broadcaster->broadcast('conversation-updated', $fresh->toArray());

        return response()->json([
            'conversation' => $fresh,
            'unread_count' => 0,
            'previous_unread_count' => $result['previous_unread_count'],
            'messages_marked_read' => $result['messages_marked_read'],
            'dashboard' => $result['dashboard'],
        ]);
    }

    public function context(Request $request, int $conversationId): JsonResponse
    {
        $conversation = WhatsappConversation::findOrFail($conversationId);
        $this->authorizeSharedConversationRead($request, $conversation);

        $customer = $conversation->customer_id
            ? DB::table('crm_customers')->where('id', $conversation->customer_id)->first()
            : null;
        $lead = $conversation->lead_id
            ? DB::table('crm_leads')->where('id', $conversation->lead_id)->first()
            : $this->leadMatchForConversation($conversation);
        $leadAssignedAgent = $lead?->assigned_agent_id
            ? DB::table('users')->where('id', $lead->assigned_agent_id)->first(['id', 'name'])
            : null;
        $conversationAssignedAgent = ! $lead && $conversation->assigned_to
            ? DB::table('users')->where('id', $conversation->assigned_to)->first(['id', 'name'])
            : null;
        $displayName = $this->effectiveConversationName($conversation, $customer, $lead, $conversation->latestMessage()->first());

        $bookings = DB::table('bookings')
            ->when($conversation->customer_id, fn ($query, $customerId) => $query->where('customer_id', $customerId))
            ->when(! $conversation->customer_id && $conversation->customer_name, fn ($query) => $query->where('customer_name', $conversation->customer_name))
            ->latest()
            ->limit(5)
            ->get();

        $visaCases = DB::table('visa_cases')
            ->when($conversation->customer_id, fn ($query, $customerId) => $query->where('customer_id', $customerId))
            ->when(! $conversation->customer_id && $conversation->customer_name, fn ($query) => $query->where('customer_name', $conversation->customer_name))
            ->latest()
            ->limit(5)
            ->get();

        $timeline = collect();
        if ($conversation->customer_id || $conversation->lead_id) {
            $timeline = CustomerTimelineEvent::query()
                ->where(function ($query) use ($conversation): void {
                    if ($conversation->customer_id) {
                        $query->where('customer_id', $conversation->customer_id);
                    }
                    if ($conversation->lead_id) {
                        $conversation->customer_id
                            ? $query->orWhere('lead_id', $conversation->lead_id)
                            : $query->where('lead_id', $conversation->lead_id);
                    }
                })
                ->latest()
                ->limit(8)
                ->get();
        }

        return response()->json([
            'customer' => $customer,
            'lead' => $lead,
            'display_name' => $displayName,
            'effective_customer_name' => $displayName,
            'assignment' => [
                'assigned_to' => $lead ? $lead->assigned_agent_id : $conversation->assigned_to,
                'assigned_agent_name' => $lead ? $leadAssignedAgent?->name : $conversationAssignedAgent?->name,
                'source' => $lead ? 'lead' : 'conversation',
            ],
            'bookings' => $bookings,
            'visa_cases' => $visaCases,
            'timeline' => $timeline,
        ]);
    }

    public function sendMessage(Request $request, int $conversationId): JsonResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'whatsapp.send_message', 'create'), 403, 'You are not allowed to send WhatsApp messages from CRM.');

        $conversation = WhatsappConversation::findOrFail($conversationId);
        $this->authorizeConversationRead($request, $conversation);
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:4000', 'required_without_all:media,template_name'],
            'template_name' => ['nullable', 'string', 'max:120'],
            'media' => ['nullable', 'file', 'max:25600', 'mimetypes:image/jpeg,image/png,image/webp,application/pdf,text/plain,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,audio/mpeg,audio/mp4,audio/ogg,video/mp4,video/quicktime'],
            'caption' => ['nullable', 'string', 'max:1024'],
        ]);

        $file = $request->file('media');
        $mediaType = $file ? $this->outboundMediaType((string) $file->getMimeType()) : null;
        $localPath = null;
        $mediaId = null;
        $templateName = trim((string) ($data['template_name'] ?? ''));
        if ($templateName === '' && (bool) $request->boolean('send_template')) {
            $templateName = trim((string) config('services.whatsapp.reengagement_template_name', ''));
        }
        $isTemplateSend = $templateName !== '';

        // WHATSAPP_TEMPLATE_LANGUAGE_MAP_V2
        $templateLanguage = $isTemplateSend
            ? $this->templateLanguageFor($templateName)
            : null;
        $serviceWindow = $this->serviceWindowState($conversation);

        // WHATSAPP_DYNAMIC_AGENT_GAMBIA_TEMPLATE_V1
        $templateBodyParameter =
            $isTemplateSend
                ? (
                    in_array(
                        $templateName,
                        [
                            'rr_travels_gambia_agent_welcome',
                            'rr_travels_lagos_agent_welcome',
                        ],
                        true
                    )
                        ? $this->templateAgentName(
                            $request,
                            $conversation
                        )
                        : $this->templateCustomerName(
                            $conversation
                        )
                )
                : null;

        // WHATSAPP_DYNAMIC_AGENT_LAGOS_TEMPLATE_V1_1
        $templateDisplayBody =
            match ($templateName) {
                'rr_travels_gambia_agent_welcome' =>
                    $this->gambiaAgentWelcomeBody(
                        (string) $templateBodyParameter
                    ),

                'rr_travels_lagos_agent_welcome' =>
                    $this->lagosAgentWelcomeBody(
                        (string) $templateBodyParameter
                    ),

                default =>
                    null,
            };

        if (! $file && ! $isTemplateSend && ! $serviceWindow['free_reply_window_open']) {
            return response()->json([
                'message' => $this->templateRequiredMessage(),
                'code' => 'whatsapp_template_required',
                ...$serviceWindow,
            ], 422);
        }

        if (! $file) {
            $bodyForDuplicateCheck = trim((string) ($data['body'] ?? ($templateDisplayBody ?: ($isTemplateSend ? '[Template: '.$templateName.']' : ''))));
            $duplicate = $this->recentDuplicateOutboundMessage($conversation, $request->user()?->id, $bodyForDuplicateCheck, $isTemplateSend ? 'template' : 'text', $templateName ?: null);
            if ($duplicate) {
                return response()->json([
                    'message' => $this->serializeWhatsappMessage($duplicate),
                    'duplicate' => true,
                    'sent' => in_array($duplicate->status, ['sent', 'delivered', 'read', 'prepared'], true),
                    'failure_reason' => $this->failureReasonFor($duplicate->payload ?? []),
                ], 200);
            }
        }

        if ($file) {
            $this->authorizeConversationMediaSend($request, $conversation);
            $upload = $this->whatsapp->uploadMedia($file);
            if (! ($upload['uploaded'] ?? false)) {
                return response()->json(['message' => 'WhatsApp media upload failed.', 'api_result' => $upload], 422);
            }

            $mediaId = (string) $upload['media_id'];
            $localPath = $upload['local_path']
                ?? $file->store(
                    'whatsapp-media/outbound/'
                    .now()->format('Y/m'),
                    'public'
                );
            $result = $this->whatsapp->sendMedia(
                $conversation->phone,
                $mediaType,
                $mediaId,
                $data['caption'] ?? $data['body'] ?? null,
                $file->getClientOriginalName(),
            );
        } elseif ($isTemplateSend) {
            $result = $this->whatsapp->sendTemplate(
                $conversation->phone,
                $templateName,
                $templateLanguage,
                $templateBodyParameter,
            );
        } else {
            $result = $this->whatsapp->sendText($conversation->phone, (string) $data['body']);
        }

        $apiMessageId =
            data_get($result, 'response.messages.0.id')
            ?? data_get($result, 'response.data.id')
            ?? data_get($result, 'message_id');
        $failureReason = $this->failureReasonFor(['api_result' => $result]);
        $sent = (bool) ($result['sent'] ?? false) && filled($apiMessageId);
        $message = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => $apiMessageId,
            'direction' => 'outbound_admin',
            'message_type' => $isTemplateSend ? 'template' : ($mediaType ?: 'text'),
            'body' => $data['body'] ?? $data['caption'] ?? ($templateDisplayBody ?: ($isTemplateSend ? '[Template: '.$templateName.']' : null)),
            'status' => $sent ? 'sent' : ($isTemplateSend ? 'failed' : ($failureReason ? 'failed' : 'prepared')),
            'payload' => [
                'api_result' => $result,
                'provider' => $result['provider']
                    ?? config(
                        'services.whatsapp.provider',
                        'meta_direct'
                    ),
                'send_source' => 'crm_admin',
                'admin_user' => $request->user()?->only(['id', 'name', 'email', 'role']),
                'failure_reason' => $failureReason,
                ...$serviceWindow,
                'template_language' => $templateLanguage,
            ],
            'created_by' => $request->user()?->id,
            'sent_by_name' => $request->user()?->name,
            'customer_number' => $conversation->phone,
            'media_url' => $localPath ? Storage::disk('public')->url($localPath) : null,
            'media_id' => $mediaId,
            'filename' => $file?->getClientOriginalName(),
            'mime_type' => $file?->getMimeType(),
            'caption' => $data['caption'] ?? null,
            'local_path' => $localPath,
            'whatsapp_timestamp' => null,
            'sent_at' => now(config('app.timezone')),
            'template_name' => $templateName ?: null,
        ]);

        $conversation->update(['last_message_at' => $message->canonical_order_at ?? now('UTC')]);
        $this->leadInquiries->markConversationHandled(
            $conversation,
            $request->user()?->id,
            true,
            (string) ($message->body ?? ''),
            $message->sent_at ?: $message->created_at,
        );
        $freshConversation = $conversation->fresh();
        CustomerTimelineEvent::create([
            'customer_id' => $conversation->customer_id,
            'lead_id' => $conversation->lead_id,
            'user_id' => $request->user()?->id,
            'event_type' => 'whatsapp_message',
            'title' => 'WhatsApp reply sent from CRM',
            'description' => $data['body'] ?? $data['caption'] ?? '['.($isTemplateSend ? 'template' : ($mediaType ?: 'message')).']',
            'metadata' => [
                'direction' => 'outbound_admin',
                'message_id' => $message->id,
                'sent_by' => $request->user()?->name,
                'customer_number' => $conversation->phone,
                'template_name' => $templateName ?: null,
                'template_language' => $templateLanguage,
                'media_id' => $mediaId,
                'status' => $message->status,
            ],
        ]);
        $notification = RealtimeNotification::create([
            'role' => 'Manager',
            'type' => 'whatsapp',
            'title' => 'WhatsApp reply sent from CRM',
            'body' => $conversation->customer_name ?: $conversation->phone,
            'link' => 'whatsapp',
        ]);
        $this->audit->log($request, 'whatsapp.message.sent_by_admin', WhatsappMessage::class, $message->id, null, $message->toArray());
        $payload = [
            ...$this->serializeWhatsappMessage($message),
            'conversation' => $freshConversation->toArray(),
        ];
        $this->broadcaster->broadcast('message-created', $payload, 'conversation:'.$conversation->id);
        $this->broadcaster->broadcast('conversation-updated', $freshConversation->toArray());
        $this->broadcaster->broadcast('notification', $notification->toArray(), 'role:Manager');

        return response()->json(['message' => $message, 'api_result' => $result, 'sent' => $sent, 'failure_reason' => $failureReason], 201);
    }

    // WHATSAPP_TEMPLATE_LANGUAGE_MAP_V2
    private function templateLanguageFor(
        string $templateName
    ): string {
        $normalizedName = strtolower(
            trim($templateName)
        );

        $languages = config(
            'services.whatsapp.template_languages',
            []
        );

        if (
            is_array($languages)
            && filled(
                $languages[$normalizedName]
                ?? null
            )
        ) {
            return trim(
                (string) $languages[
                    $normalizedName
                ]
            );
        }

        return trim(
            (string) config(
                'services.whatsapp.template_language',
                'en_GB'
            )
        );
    }

    private function templateAgentName(
        Request $request,
        WhatsappConversation $conversation
    ): string {
        $agentId =
            (int) (
                $conversation->assigned_to
                ?? 0
            );

        if ($conversation->lead_id) {
            $leadAgentId =
                DB::table('crm_leads')
                    ->where(
                        'id',
                        (int) $conversation->lead_id
                    )
                    ->value(
                        'assigned_agent_id'
                    );

            if ($leadAgentId) {
                $agentId =
                    (int) $leadAgentId;
            }
        }

        $name =
            $agentId > 0
                ? DB::table('users')
                    ->where(
                        'id',
                        $agentId
                    )
                    ->value('name')
                : null;

        if (blank($name)) {
            $name =
                $request->user()?->name;
        }

        $name =
            trim(
                (string) $name
            );

        if ($name === '') {
            return 'RR Travels';
        }

        $parts =
            preg_split(
                '/\s+/u',
                $name
            )
            ?: [];

        return trim(
            (string) (
                $parts[0]
                ?? 'RR Travels'
            )
        ) ?: 'RR Travels';
    }

    private function gambiaAgentWelcomeBody(
        string $agentName
    ): string {
        return implode(
            "\n",
            [
                'Hi Good Afternoon',
                'Hope you are well',
                'This is '
                    .$agentName
                    .', from RR Travels.',
                'Are you looking for some flights to Gambia.',
                'Can i have your dates please',
            ]
        );
    }

    private function lagosAgentWelcomeBody(
        string $agentName
    ): string {
        return implode(
            "\n",
            [
                'Hi Good Afternoon',
                'Hope you are well',
                'This is '
                    .$agentName
                    .', from RR Travels.',
                'Are you looking for some flights to Lagos.',
                'Can i have your dates please',
            ]
        );
    }


    private function templateCustomerName(WhatsappConversation $conversation): string
    {
        $name = trim((string) ($conversation->customer_name ?: $conversation->phone));
        $first = trim((string) (preg_split('/\s+/', $name)[0] ?? ''));

        if ($first === '' || preg_match('/^\+?\d+$/', $first)) {
            return 'there';
        }

        return mb_substr($first, 0, 80);
    }

    private function serviceWindowState(WhatsappConversation $conversation): array
    {
        $lastInboundQuery = WhatsappMessage::query()
            ->where(
                'conversation_id',
                $conversation->id
            )
            ->where('direction', 'inbound');

        if (
            config(
                'services.whatsapp.provider'
            ) === 'telnyx'
        ) {
            $lastInboundQuery->whereRaw(
                "JSON_UNQUOTE("
                ."JSON_EXTRACT(payload, '$.provider')"
                .") = ?",
                ['telnyx']
            );
        }

        $lastInboundAt = $lastInboundQuery
            ->selectRaw(
                'MAX(COALESCE('
                .'whatsapp_timestamp, sent_at, created_at'
                .')) as last_at'
            )
            ->value('last_at');
        $lastInbound = $lastInboundAt ? Carbon::parse($lastInboundAt) : null;
        $expiresAt = $lastInbound?->copy()->addHours(24);
        $isOpen = $expiresAt ? now()->lt($expiresAt) : false;


        $templateName = trim(
            (string) config(
                'services.whatsapp.reengagement_template_name',
                ''
            )
        );
        return [
            'last_inbound_at' => $lastInbound?->toDateTimeString(),
            'free_reply_window_expires_at' => $expiresAt?->toDateTimeString(),
            'free_reply_window_open' => $isOpen,
            'template_required' => ! $isOpen,
            'template_name' => $templateName,
            'template_language' => $this->templateLanguageFor($templateName),
        ];
    }

    private function failureReasonFor(array $payload): ?string
    {
        if (($payload['failure_reason'] ?? null) === $this->templateRequiredMessage()) {
            return $this->templateRequiredMessage();
        }

        $code = data_get($payload, 'latest_status.errors.0.code')
            ?? data_get($payload, 'api_result.response.error.code')
            ?? data_get($payload, 'api_result.response.errors.0.code');

        if ((string) $code === '131047') {
            return $this->templateRequiredMessage();
        }

        $details = data_get($payload, 'api_result.response.error.error_data.details')
            ?? data_get($payload, 'api_result.response.errors.0.error_data.details')
            ?? data_get($payload, 'api_result.response.error.message')
            ?? data_get(
                $payload,
                'api_result.response.errors.0.message'
            )
            ?? data_get(
                $payload,
                'api_result.response.errors.0.detail'
            )
            ?? data_get(
                $payload,
                'api_result.response.errors.0.title'
            )
            ?? data_get($payload, 'api_result.reason')
            ?? data_get($payload, 'api_result.exception');

        if ((string) $code === '132000') {
            return 'WhatsApp template parameter mismatch: '.($details ?: 'Meta rejected the template parameters.');
        }

        return $details ?: null;
    }

    private function serializeWhatsappMessage(WhatsappMessage $message): array
    {
        if (! $message->relationLoaded('reactions')) {
            $message->load('reactions');
        }

        $payload = $message->payload ?? [];
        $displayBody = $this->messageTextResolver->forModel($message);
        $originalBody = $this->referralPreviewResolver->originalBody($payload, $message->body) ?: $displayBody;
        $canonicalOrderAt = $message->canonical_order_at
            ?? WhatsappMessageOrdering::at($message)?->toDateTimeString();

        return [
            ...$message->toArray(),
            'canonical_order_at' => $canonicalOrderAt,
            'display_text' => $displayBody,
            'display_body' => $displayBody,
            'original_body' => $originalBody,
            'referral' => $this->referralPreviewResolver->forPayload($payload),
            'failure_reason' => $this->failureReasonFor($payload),
            'reactions' => $message->reactions->map(fn (WhatsappMessageReaction $reaction): array => [
                'id' => $reaction->id,
                'emoji' => $reaction->emoji,
                'customer_number' => $reaction->customer_number,
                'created_at' => $reaction->created_at,
            ])->values(),
        ];
    }

    private function templateRequiredMessage(): string
    {
        return '24-hour WhatsApp window closed. Use approved template message.';
    }

    private function isLiveTelnyxConversation(WhatsappConversation $conversation): bool
    {
        return WhatsappMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('message_type', 'whatsapp')
            ->whereRaw(
                "JSON_UNQUOTE(JSON_EXTRACT(payload, '$.provider')) = ?",
                ['telnyx']
            )
            ->exists();
    }

    private function authorizeSharedConversationRead(Request $request, WhatsappConversation $conversation): void
    {
        if ($this->isLiveTelnyxConversation($conversation)) {
            return;
        }

        $this->authorizeConversationRead($request, $conversation);
    }

    private function authorizeConversationRead(Request $request, WhatsappConversation $conversation): void
    {
        if (! $request->user()?->isAgent() || $request->user()?->isInquiryManager()) {
            return;
        }

        if ($conversation->lead_id) {
            abort_unless(
                DB::table('crm_leads')->where('id', $conversation->lead_id)->where('assigned_agent_id', $request->user()->id)->exists(),
                403,
                'This conversation is assigned to another agent.'
            );

            return;
        }

        if ($this->leadMatchForConversation($conversation, $request->user()->id)) {
            return;
        }

        abort_unless(filled($conversation->assigned_to) && (int) $conversation->assigned_to === (int) $request->user()->id, 403, 'This conversation is assigned to another agent.');
    }

    private function recentDuplicateOutboundMessage(WhatsappConversation $conversation, ?int $userId, string $body, string $messageType, ?string $templateName = null): ?WhatsappMessage
    {
        if ($body === '') {
            return null;
        }

        return WhatsappMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound_admin')
            ->where('message_type', $messageType)
            ->where('body', $body)
            ->where('created_at', '>=', now()->subSeconds(10))
            ->when($userId, fn ($query) => $query->where('created_by', $userId))
            ->when($templateName, fn ($query) => $query->where('template_name', $templateName))
            ->whereIn('status', ['prepared', 'sent', 'delivered', 'read', 'failed'])
            ->latest('id')
            ->first();
    }

    private function authorizeConversationMediaSend(Request $request, WhatsappConversation $conversation): void
    {
        $user = $request->user();

        if ($this->canSendMediaForUser($request, $conversation)) {
            return;
        }

        abort(403, 'You can only send files to WhatsApp conversations assigned to you.');
    }

    private function canSendMediaForUser(Request $request, WhatsappConversation $conversation): bool
    {
        $user = $request->user();

        if ($user?->isAdmin() || $user?->isInquiryManager()) {
            return true;
        }

        if (! $user?->isAgent()) {
            return false;
        }

        if ($conversation->lead_id) {
            return DB::table('crm_leads')
                ->where('id', $conversation->lead_id)
                ->where('assigned_agent_id', $user->id)
                ->exists();
        }

        if ($this->leadMatchForConversation($conversation, $user->id)) {
            return true;
        }

        return filled($conversation->assigned_to) && (int) $conversation->assigned_to === (int) $user->id;
    }

    private function leadMatchForConversation(WhatsappConversation $conversation, ?int $assignedAgentId = null): ?object
    {
        $phone = $this->normalizedPhoneDigits($conversation->phone);
        if ($phone === '') {
            return null;
        }

        $query = DB::table('crm_leads')
            ->leftJoin('users', 'users.id', '=', 'crm_leads.assigned_agent_id')
            ->where(function ($phones) use ($phone): void {
                $phones->where('crm_leads.normalized_phone', $phone)
                    ->orWhereRaw($this->normalizedPhoneSql('crm_leads.phone').' = ?', [$phone]);
                foreach (['customer_phone', 'phone_no'] as $column) {
                    if (Schema::hasColumn('crm_leads', $column)) {
                        $phones->orWhereRaw($this->normalizedPhoneSql('crm_leads.'.$column).' = ?', [$phone]);
                    }
                }
            });

        if ($assignedAgentId) {
            $query->where('crm_leads.assigned_agent_id', $assignedAgentId);
        }

        return $query->latest('crm_leads.id')->first([
            'crm_leads.id',
            'crm_leads.name',
            'crm_leads.phone',
            'crm_leads.normalized_phone',
            'crm_leads.name_source',
            'crm_leads.assigned_agent_id',
            'users.name as assigned_agent_name',
        ]);
    }

    private function leadMatchesForConversations($conversations)
    {
        $phones = collect($conversations)
            ->map(fn (WhatsappConversation $conversation): string => $this->normalizedPhoneDigits($conversation->phone))
            ->filter()
            ->unique()
            ->values();

        if ($phones->isEmpty()) {
            return collect();
        }

        return DB::table('crm_leads')
            ->leftJoin('users', 'users.id', '=', 'crm_leads.assigned_agent_id')
            ->whereIn('crm_leads.normalized_phone', $phones)
            ->orderByDesc('crm_leads.id')
            ->get([
                'crm_leads.id',
                'crm_leads.name',
                'crm_leads.phone',
                'crm_leads.normalized_phone',
                'crm_leads.name_source',
                'crm_leads.assigned_agent_id',
                'users.name as assigned_agent_name',
            ])
            ->groupBy('normalized_phone')
            ->map->first();
    }

    private function whereLeadPhoneMatchesConversation($query, string $leadAlias, string $conversationPhoneColumn): void
    {
        $conversationPhone = $this->normalizedPhoneSql($conversationPhoneColumn);
        $query->where(function ($phones) use ($leadAlias, $conversationPhone): void {
            $phones->whereRaw("{$leadAlias}.normalized_phone = {$conversationPhone}")
                ->orWhereRaw($this->normalizedPhoneSql("{$leadAlias}.phone")." = {$conversationPhone}");
            foreach (['customer_phone', 'phone_no'] as $column) {
                if (Schema::hasColumn('crm_leads', $column)) {
                    $phones->orWhereRaw($this->normalizedPhoneSql("{$leadAlias}.{$column}")." = {$conversationPhone}");
                }
            }
        });
    }

    private function normalizedPhoneSql(string $column): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";
    }

    private function normalizedPhoneDigits(?string $phone): string
    {
        return preg_replace('/\D+/', '', (string) $phone) ?: '';
    }

    private function effectiveConversationName(WhatsappConversation $conversation, ?object $customer = null, ?object $lead = null, ?WhatsappMessage $latestMessage = null): string
    {
        $candidates = [];

        if (($conversation->name_source ?? null) === 'manual') {
            $candidates[] = $conversation->customer_name;
        }

        $candidates[] = $customer?->name ?? null;
        $candidates[] = $lead?->name ?? null;
        $candidates[] = $conversation->customer_name;

        if ($latestMessage && is_array($latestMessage->payload ?? null)) {
            $candidates[] = $this->contactNameSyncer->bestName($latestMessage->payload);
        }

        foreach ($candidates as $candidate) {
            if ($this->isUsableCustomerName($candidate, $conversation->phone)) {
                return trim((string) $candidate);
            }
        }

        return $conversation->phone;
    }

    private function isUsableCustomerName(mixed $name, ?string $phone): bool
    {
        $value = trim((string) $name);

        if ($value === '') {
            return false;
        }

        $normalized = strtolower($value);
        if (in_array($normalized, ['customer', 'unknown customer', 'whatsapp customer', 'new customer', 'unknown', 'n/a'], true)) {
            return false;
        }

        $nameDigits = preg_replace('/\D+/', '', $value) ?? '';
        if ($nameDigits === '') {
            return true;
        }

        $phoneDigits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        return $phoneDigits === '' || ! (
            $nameDigits === $phoneDigits
            || str_ends_with($nameDigits, substr($phoneDigits, -8))
            || str_ends_with($phoneDigits, substr($nameDigits, -8))
        );
    }

    private function syncManualConversationName(WhatsappConversation $conversation, string $name): void
    {
        $updates = [
            'name' => $name,
            'name_source' => 'manual',
            'name_synced_at' => now(),
            'updated_at' => now(),
        ];

        if ($conversation->lead_id) {
            DB::table('crm_leads')->where('id', $conversation->lead_id)->update($updates);
        }

        if ($conversation->customer_id) {
            DB::table('crm_customers')->where('id', $conversation->customer_id)->update($updates);
        }
    }

    public function summaries(int $conversationId): JsonResponse
    {
        return response()->json(ConversationSummary::query()
            ->where('conversation_id', $conversationId)
            ->orderByDesc('created_at')
            ->get());
    }

    public function media(Request $request, int $id)
    {
        $message = WhatsappMessage::query()->findOrFail($id);
        $conversation = WhatsappConversation::query()->findOrFail($message->conversation_id);

        $this->authorizeConversationRead($request, $conversation);

        try {
            $resolved = $this->resolveWhatsappMedia($message);

            if (! $resolved['ok']) {
                return $this->whatsappMediaErrorResponse($resolved['message'] ?? 'Attachment could not be opened.', $resolved['status'] ?? 422);
            }

            return response()->file($resolved['path'], [
                'Content-Type' => $resolved['mime_type'] ?? 'application/octet-stream',
                'Content-Disposition' => 'inline; filename="'.$resolved['filename'].'"',
            ]);
        } catch (Throwable $exception) {
            return $this->whatsappMediaErrorResponse('Attachment could not be opened right now. Please try again in a moment.', 500);
        }
    }

    public function cacheMediaForMessage(int $id): void
    {
        $message = WhatsappMessage::query()->find($id);
        if ($message && in_array($message->message_type, ['image', 'audio', 'video', 'document'], true)) {
            $this->resolveWhatsappMedia($message);
        }
    }

    private function storeWebhookMessage(array $incoming, array $value, ?string $forcedDirection = null): array
    {
        $from = (string) ($incoming['from'] ?? '');
        $metadata = $value['metadata'] ?? [];
        $direction = $forcedDirection ?: $this->webhookMessageDirection($incoming, $metadata);
        $customerNumber = $this->webhookCustomerNumber($incoming, $value, $direction);
        $normalizedPhone = $this->matcher->normalize($customerNumber);
        $contact = collect($value['contacts'] ?? [])->firstWhere('wa_id', $customerNumber) ?: collect($value['contacts'] ?? [])->firstWhere('wa_id', $from);
        $customer = $this->matcher->match($normalizedPhone);
        $messageId = $incoming['id'] ?? null;
        if (($incoming['type'] ?? null) === 'reaction') {
            return $this->storeWebhookReaction($incoming, $value, $direction, $customerNumber, $normalizedPhone, $messageId);
        }

        $body = $this->messageTextResolver->resolve(
            $incoming,
            null,
            $incoming['caption'] ?? null,
            $incoming['type'] ?? null,
        );
        $conversation = $this->resolveWebhookConversation($incoming, $value, $customer, $contact, $customerNumber, $normalizedPhone);

        $media = $this->webhookMediaData($incoming);

        $messageData = [
            'conversation_id' => $conversation->id,
            'direction' => $direction,
            'message_type' => (string) ($incoming['type'] ?? 'text'),
            'body' => $body,
            'status' => $direction === 'inbound' ? 'received' : 'sent',
            'payload' => [
                'message' => $incoming,
                'metadata' => $metadata,
                'contact' => $contact,
                'source' => $direction === 'outbound_app' ? 'whatsapp_business_app_mirror' : 'customer_inbound',
                'media' => $media,
            ],
            'sent_by_name' => $direction === 'outbound_app' ? 'WhatsApp Business App' : null,
            'customer_number' => $normalizedPhone,
            'media_url' => $media['reference'] ?? null,
            'media_id' => $media['id'] ?? null,
            'filename' => $media['filename'] ?? null,
            'mime_type' => $media['mime_type'] ?? null,
            'caption' => $media['caption'] ?? null,
            'whatsapp_timestamp' => $this->whatsappTimestamp($incoming['timestamp'] ?? null),
            'template_name' => $incoming['template']['name'] ?? null,
        ];

        $message = $messageId
            ? WhatsappMessage::updateOrCreate(['whatsapp_message_id' => $messageId], $messageData)
            : WhatsappMessage::create($messageData);

        $this->storeWebhookEvent($direction === 'outbound_app' ? 'message_outbound_app' : 'message_inbound', $incoming, $messageId, $conversation->id, $message->status);

        if ($message->wasRecentlyCreated) {
            if (! empty($media['id'])) {
                CacheWhatsappMedia::dispatchAfterResponse($message->id);
            }

            $conversationUpdate = [
                'last_message_at' => $message->whatsapp_timestamp ?? now(),
                'status' => $conversation->status === 'Closed' ? 'Open' : $conversation->status,
            ];

            if ($direction === 'inbound') {
                $conversationUpdate['unread_count'] = DB::raw('unread_count + 1');
            }

            $conversation->update([
                ...$conversationUpdate,
            ]);

            CustomerTimelineEvent::create([
                'customer_id' => $conversation->customer_id,
                'lead_id' => $conversation->lead_id,
                'event_type' => 'whatsapp_message',
                'title' => $direction === 'outbound_app' ? 'WhatsApp Business App message sent' : 'WhatsApp message received',
                'description' => $body,
                'metadata' => ['conversation_id' => $conversation->id, 'message_id' => $message->id, 'direction' => $direction],
            ]);

            if ($direction === 'inbound') {
                $this->createAiLeadFromMessage($conversation->fresh(), $body, $incoming);
                $this->refreshConversationSummary($conversation->fresh());
            }
        }

        $freshConversation = $conversation->fresh();
        $payload = [
            ...$this->serializeWhatsappMessage($message),
            'conversation' => $freshConversation->toArray(),
        ];

        $this->broadcaster->broadcast('message-created', $payload, 'conversation:'.$conversation->id);
        $this->broadcaster->broadcast('conversation-updated', $freshConversation->toArray());

        return $payload;
    }

    private function resolveWebhookConversation(array $incoming, array $value, ?object $customer, mixed $contact, string $customerNumber, string $normalizedPhone): WhatsappConversation
    {
        $leadName = $this->leadNameForPhone($normalizedPhone);
        $conversation = $this->conversationResolver->canonicalForPhoneLead($normalizedPhone, (int) ($leadName['id'] ?? 0) ?: null);
        $conversation ??= WhatsappConversation::query()
            ->where('phone', $normalizedPhone)
            ->orWhere('phone', $customerNumber)
            ->orderByDesc('updated_at')
            ->first();

        if (! $conversation) {
            $contactBookName = $this->contactBook->findByPhone($normalizedPhone)?->name;
            $conversationData = [
                'customer_id' => $customer?->id,
                'lead_id' => $leadName['id'] ?? null,
                'customer_name' => $this->nameResolver->resolve($customer, $contactBookName ?: data_get($contact, 'profile.name'), $leadName['name'] ?? null, $normalizedPhone),
                'phone' => $normalizedPhone,
                'status' => 'Open',
                'priority' => 'Normal',
                'unread_count' => 0,
            ];
            if ($contactBookName && Schema::hasColumn('whatsapp_conversations', 'name_source')) {
                $conversationData['name_source'] = 'contact_book';
            }
            if ($contactBookName && Schema::hasColumn('whatsapp_conversations', 'name_synced_at')) {
                $conversationData['name_synced_at'] = now();
            }
            $conversation = WhatsappConversation::create($conversationData);
            $this->contactBook->applyToConversation($conversation->fresh(), $normalizedPhone);
        }

        $this->contactBook->applyToConversation($conversation->fresh(), $normalizedPhone);
        $conversation = $conversation->fresh();
        $resolvedName = $this->nameResolver->resolve($customer, data_get($contact, 'profile.name'), $conversation->customer_name, $normalizedPhone);
        $conversationUpdates = [];

        if ($customer && $conversation->customer_id !== $customer->id) {
            $conversationUpdates['customer_id'] = $customer->id;
        }

        if ($resolvedName && $resolvedName !== $conversation->customer_name) {
            $conversationUpdates['customer_name'] = $resolvedName;
        }

        if ($conversationUpdates !== []) {
            $conversation->update($conversationUpdates);
        }

        $this->contactNameSyncer->syncConversation($conversation->fresh(), [
            'contact' => $contact,
            'contacts' => $value['contacts'] ?? [],
            'message' => $incoming,
        ], 'whatsapp_profile');

        return $conversation->fresh();
    }

    private function storeWebhookReaction(array $incoming, array $value, string $direction, string $customerNumber, string $normalizedPhone, ?string $messageId): array
    {
        $reaction = (array) ($incoming['reaction'] ?? []);
        $emoji = trim((string) ($reaction['emoji'] ?? ''));
        $targetMessageId = trim((string) ($reaction['message_id'] ?? ''));
        $metadata = $value['metadata'] ?? [];
        $from = (string) ($incoming['from'] ?? '');
        $contact = collect($value['contacts'] ?? [])->firstWhere('wa_id', $customerNumber) ?: collect($value['contacts'] ?? [])->firstWhere('wa_id', $from);
        $customer = $this->matcher->match($normalizedPhone);
        $conversation = $this->resolveWebhookConversation($incoming, $value, $customer, $contact, $customerNumber, $normalizedPhone);
        $target = $targetMessageId !== ''
            ? WhatsappMessage::query()->where('whatsapp_message_id', $targetMessageId)->first()
            : null;

        $eventStatus = $emoji === '' ? 'ignored' : 'received';
        $this->storeWebhookEvent('message_reaction', $incoming, $messageId ?: $targetMessageId, $conversation->id, $eventStatus);

        if ($emoji === '') {
            return [];
        }

        if ($target) {
            WhatsappMessageReaction::updateOrCreate([
                'conversation_id' => $conversation->id,
                'target_whatsapp_message_id' => $targetMessageId,
                'customer_number' => $normalizedPhone,
                'emoji' => $emoji,
            ], [
                'message_id' => $target->id,
                'payload' => [
                    'message' => $incoming,
                    'metadata' => $metadata,
                    'contact' => $contact,
                    'source_message_id' => $messageId,
                ],
            ]);

            $freshConversation = $conversation->fresh();
            $target->load('reactions');
            $targetPayload = [
                ...$this->serializeWhatsappMessage($target),
                'conversation' => $freshConversation->toArray(),
            ];
            $this->broadcaster->broadcast('message-created', $targetPayload, 'conversation:'.$conversation->id);
            $this->broadcaster->broadcast('conversation-updated', $freshConversation->toArray());

            return [
                'reaction' => true,
                'conversation_id' => $conversation->id,
                'target_whatsapp_message_id' => $targetMessageId,
                'emoji' => $emoji,
            ];
        }

        $systemMessageId = $messageId ?: 'reaction:'.md5($conversation->id.'|'.$targetMessageId.'|'.$emoji.'|'.$normalizedPhone.'|'.($incoming['timestamp'] ?? ''));
        $message = WhatsappMessage::updateOrCreate(['whatsapp_message_id' => $systemMessageId], [
            'conversation_id' => $conversation->id,
            'direction' => 'system',
            'message_type' => 'reaction',
            'body' => 'Customer reacted '.$emoji,
            'status' => 'received',
            'payload' => [
                'message' => $incoming,
                'metadata' => $metadata,
                'contact' => $contact,
                'reaction' => [
                    'emoji' => $emoji,
                    'message_id' => $targetMessageId,
                ],
            ],
            'customer_number' => $normalizedPhone,
            'whatsapp_timestamp' => $this->whatsappTimestamp($incoming['timestamp'] ?? null),
        ]);

        if ($message->wasRecentlyCreated) {
            $conversation->update([
                'last_message_at' => $message->whatsapp_timestamp ?? now(),
                'status' => $conversation->status === 'Closed' ? 'Open' : $conversation->status,
            ]);
        }

        $freshConversation = $conversation->fresh();
        $payload = [
            ...$this->serializeWhatsappMessage($message),
            'conversation' => $freshConversation->toArray(),
        ];

        $this->broadcaster->broadcast('message-created', $payload, 'conversation:'.$conversation->id);
        $this->broadcaster->broadcast('conversation-updated', $freshConversation->toArray());

        return $payload;
    }

    private function whatsappTimestamp(mixed $timestamp): ?Carbon
    {
        if (! is_numeric($timestamp) || (int) $timestamp <= 0) {
            return null;
        }

        return Carbon::createFromTimestampUTC((int) $timestamp);
    }

    private function outboundMediaType(string $mimeType): string
    {
        return match (true) {
            str_starts_with($mimeType, 'image/') => 'image',
            str_starts_with($mimeType, 'audio/') => 'audio',
            str_starts_with($mimeType, 'video/') => 'video',
            default => 'document',
        };
    }

    private function leadNameForPhone(string $phone): ?array
    {
        $suffix = substr(preg_replace('/\D+/', '', $phone) ?? '', -8);
        if ($suffix === '') {
            return null;
        }

        $lead = DB::table('crm_leads')->where('phone', 'like', '%'.$suffix.'%')->latest()->first(['id', 'name']);

        return $lead ? ['id' => (int) $lead->id, 'name' => (string) $lead->name] : null;
    }

    private function updateMessageStatus(array $status): void
    {
        $messageId = $status['id'] ?? null;

        if (! $messageId) {
            $this->storeWebhookEvent('message_status', $status, null, null, (string) ($status['status'] ?? 'updated'));

            return;
        }

        $message = WhatsappMessage::query()->where('whatsapp_message_id', $messageId)->first();

        $this->storeWebhookEvent('message_status', $status, $messageId, $message?->conversation_id, (string) ($status['status'] ?? 'updated'));

        if (! $message) {
            return;
        }

        $payload = $message->payload ?? [];
        $payload['latest_status'] = $status;
        $message->update([
            'status' => (string) ($status['status'] ?? 'updated'),
            'payload' => $payload,
        ]);
    }

    private function isMetaDashboardTestMessage(array $message, array $value): bool
    {
        $body = trim((string) ($message['text']['body'] ?? ''));
        $from = preg_replace('/\D+/', '', (string) ($message['from'] ?? '')) ?: '';
        $contact = collect($value['contacts'] ?? [])->firstWhere('wa_id', (string) ($message['from'] ?? ''));
        $profileName = strtolower(trim((string) data_get($contact, 'profile.name', '')));

        return $from === '16315551181'
            && strtolower($profileName) === 'test user name'
            && strtolower($body) === 'this is a text message';
    }

    private function webhookMessageDirection(array $message, array $metadata): string
    {
        $from = $this->matcher->normalize((string) ($message['from'] ?? ''));
        $displayPhone = $this->matcher->normalize((string) ($metadata['display_phone_number'] ?? ''));

        if (($message['from_me'] ?? false) === true || ($message['direction'] ?? null) === 'outbound') {
            return 'outbound_app';
        }

        if ($from !== '' && $displayPhone !== '' && $from === $displayPhone) {
            return 'outbound_app';
        }

        return 'inbound';
    }

    private function webhookCustomerNumber(array $message, array $value, string $direction): string
    {
        if ($direction === 'outbound_app') {
            return (string) (
                $message['to']
                ?? $message['recipient_id']
                ?? $message['customer']['wa_id']
                ?? data_get(collect($value['contacts'] ?? [])->first(), 'wa_id')
                ?? $message['from']
                ?? ''
            );
        }

        return (string) ($message['from'] ?? '');
    }

    private function webhookMediaId(array $message): ?string
    {
        foreach (['image', 'video', 'audio', 'document', 'sticker'] as $type) {
            if (! empty($message[$type]['id'])) {
                return (string) $message[$type]['id'];
            }
        }

        return null;
    }

    private function webhookMediaData(array $message): array
    {
        foreach (['image', 'video', 'audio', 'document', 'sticker'] as $type) {
            $media = $message[$type] ?? null;

            if (! is_array($media) || $media === []) {
                continue;
            }

            return [
                'type' => $type,
                'id' => $media['id'] ?? null,
                'url' => $media['url'] ?? ($media['link'] ?? null),
                'mime_type' => $media['mime_type'] ?? null,
                'filename' => $media['filename'] ?? null,
                'caption' => $media['caption'] ?? null,
                'reference' => $media['url'] ?? ($media['link'] ?? ($media['id'] ?? null)),
            ];
        }

        return [];
    }

    private function resolveWhatsappMedia(WhatsappMessage $message): array
    {
        $disk = Storage::disk('public');
        $payload = is_array($message->payload) ? $message->payload : [];
        $existingLocalPath = $message->local_path ?? $payload['media_local_path'] ?? $this->mediaLocalPathFromUrl($message->media_url);

        if ($existingLocalPath && $disk->exists($existingLocalPath)) {
            return [
                'ok' => true,
                'path' => $disk->path($existingLocalPath),
                'mime_type' => $payload['media_mime_type'] ?? $this->mediaMimeTypeFromMessage($message) ?? $disk->mimeType($existingLocalPath),
                'filename' => $this->mediaFilenameFromMessage($message, $existingLocalPath),
            ];
        }

        $details = $this->extractWhatsappMediaDetails($message);

        if (($details['media_id'] ?? null) === null) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'This attachment is missing its WhatsApp media reference.',
            ];
        }

        if (! filled(config('services.whatsapp.access_token'))) {
            return [
                'ok' => false,
                'status' => 500,
                'message' => 'WhatsApp media token is not configured.',
            ];
        }

        $graphVersion = trim((string) config('services.whatsapp.graph_version', 'v22.0'), '/');
        $mediaMetaResponse = Http::withToken((string) config('services.whatsapp.access_token'))
            ->acceptJson()
            ->timeout(20)
            ->get('https://graph.facebook.com/'.$graphVersion.'/'.$details['media_id']);

        if (! $mediaMetaResponse->successful()) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'WhatsApp media metadata could not be loaded.',
            ];
        }

        $mediaMeta = $mediaMetaResponse->json();
        $downloadUrl = $mediaMeta['url'] ?? $details['remote_url'] ?? null;

        if (! $downloadUrl) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'WhatsApp did not return a downloadable attachment URL.',
            ];
        }

        $downloadResponse = Http::withToken((string) config('services.whatsapp.access_token'))
            ->timeout(30)
            ->get($downloadUrl);

        if (! $downloadResponse->successful()) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'WhatsApp attachment download failed.',
            ];
        }

        $mimeType = $mediaMeta['mime_type'] ?? $details['mime_type'] ?? $downloadResponse->header('Content-Type') ?? 'application/octet-stream';
        $extension = $this->extensionForMimeType($mimeType, $details['filename'] ?? null);
        $relativePath = 'whatsapp-media/'.now()->format('Y/m').'/'.$message->id.'-'.($details['media_id']).'.'.$extension;

        $disk->put($relativePath, $downloadResponse->body());

        $payload['media_local_path'] = $relativePath;
        $payload['media_id'] = $details['media_id'];
        $payload['media_mime_type'] = $mimeType;
        $payload['media_remote_url'] = $downloadUrl;
        $payload['media_downloaded_at'] = now()->toIso8601String();

        $message->update([
            'media_url' => $disk->url($relativePath),
            'media_id' => $details['media_id'],
            'mime_type' => $mimeType,
            'local_path' => $relativePath,
            'payload' => $payload,
        ]);

        return [
            'ok' => true,
            'path' => $disk->path($relativePath),
            'mime_type' => $mimeType,
            'filename' => $this->mediaFilenameFromMessage($message->fresh(), $relativePath),
        ];
    }

    private function extractWhatsappMediaDetails(WhatsappMessage $message): array
    {
        $payload = is_array($message->payload) ? $message->payload : [];
        $nodes = [];

        if (isset($payload['message']) && is_array($payload['message'])) {
            $nodes[] = $payload['message'];
        }

        $nodes[] = $payload;

        foreach ($nodes as $node) {
            foreach (['image', 'video', 'audio', 'document', 'sticker'] as $type) {
                $media = $node[$type] ?? null;

                if (! is_array($media) || $media === []) {
                    continue;
                }

                return [
                    'media_id' => $media['id'] ?? $this->numericMediaId($message->media_url),
                    'remote_url' => $media['url'] ?? ($media['link'] ?? null),
                    'mime_type' => $media['mime_type'] ?? null,
                    'filename' => $media['filename'] ?? null,
                    'type' => $type,
                ];
            }
        }

        return [
            'media_id' => $message->media_id ?? $payload['media_id'] ?? $this->numericMediaId($message->media_url),
            'remote_url' => $payload['media_remote_url'] ?? (filter_var($message->media_url, FILTER_VALIDATE_URL) ? $message->media_url : null),
            'mime_type' => $message->mime_type ?? $payload['media_mime_type'] ?? null,
            'filename' => $message->filename,
            'type' => $message->message_type,
        ];
    }

    private function mediaLocalPathFromUrl(?string $mediaUrl): ?string
    {
        if (! $mediaUrl || ! str_contains($mediaUrl, '/storage/')) {
            return null;
        }

        return ltrim(Str::after($mediaUrl, '/storage/'), '/');
    }

    private function numericMediaId(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        $text = trim((string) $value);

        return preg_match('/^\d+$/', $text) === 1 ? $text : null;
    }

    private function mediaMimeTypeFromMessage(WhatsappMessage $message): ?string
    {
        $payload = is_array($message->payload) ? $message->payload : [];

        return $message->mime_type ?? $payload['media_mime_type'] ?? $payload['media']['mime_type'] ?? null;
    }

    private function mediaFilenameFromMessage(WhatsappMessage $message, string $relativePath): string
    {
        $payload = is_array($message->payload) ? $message->payload : [];
        $filename = $message->filename
            ?? $payload['media']['filename']
            ?? data_get($payload, 'message.document.filename')
            ?? data_get($payload, 'document.filename');

        return $filename ?: basename($relativePath);
    }

    private function extensionForMimeType(string $mimeType, ?string $filename = null): string
    {
        $extension = $filename ? pathinfo($filename, PATHINFO_EXTENSION) : '';

        if ($extension !== '') {
            return strtolower($extension);
        }

        return match (strtolower($mimeType)) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'audio/ogg' => 'ogg',
            'audio/mpeg' => 'mp3',
            'audio/mp4' => 'm4a',
            'video/mp4' => 'mp4',
            'application/pdf' => 'pdf',
            default => 'bin',
        };
    }

    private function whatsappMediaErrorResponse(string $message, int $status)
    {
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Attachment unavailable</title><meta name="viewport" content="width=device-width, initial-scale=1"></head><body style="font-family:Arial,sans-serif;padding:24px;background:#f8fafc;color:#0f172a;"><h1 style="font-size:20px;margin:0 0 12px;">Attachment unavailable</h1><p style="margin:0;line-height:1.5;">'.e($message).'</p></body></html>';

        return response($html, $status)->header('Content-Type', 'text/html; charset=UTF-8');
    }

    private function storeWebhookEvent(
        string $eventType,
        array $payload,
        ?string $messageId = null,
        ?int $conversationId = null,
        ?string $status = null,
        string $provider = 'meta_direct',
        ?string $rawEventType = null,
    ): WhatsappWebhookEvent {
        return WhatsappWebhookEvent::create([
            'provider' => $provider,
            'event_type' => $eventType,
            'raw_event_type' => $rawEventType,
            'whatsapp_message_id' => $messageId,
            'conversation_id' => $conversationId,
            'status' => $status,
            'payload' => $payload,
            'processed_at' => now(),
        ]);
    }

    private function hasValid360DialogWebhookSecret(Request $request): bool
    {
        $secret = (string) config('services.360dialog.webhook_secret');

        if ($secret === '') {
            return ! app()->environment('production');
        }

        $provided = (string) (
            $request->header('X-360Dialog-Webhook-Secret')
            ?: $request->header('X-360Dialog-Signature')
            ?: $request->header('X-Hub-Signature-256')
            ?: $request->query('secret')
        );

        if (str_starts_with($provided, 'sha256=')) {
            $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

            return hash_equals($expected, $provided);
        }

        return hash_equals($secret, $provided);
    }

    private function detect360DialogRawEventType(array $payload): string
    {
        foreach (($payload['entry'] ?? []) as $entry) {
            foreach (($entry['changes'] ?? []) as $change) {
                $field = (string) ($change['field'] ?? '');
                $value = (array) ($change['value'] ?? []);

                if (in_array(strtolower($field), ['smb_message_echoes', 'message_echoes'], true)) {
                    return strtolower($field);
                }

                if (! empty($value['messages'])) {
                    return 'messages';
                }

                if (! empty($value['smb_message_echoes'])) {
                    return 'smb_message_echoes';
                }

                if (! empty($value['message_echoes'])) {
                    return 'message_echoes';
                }

                if (! empty($value['statuses'])) {
                    return 'statuses';
                }

                if (! empty($value['history'])) {
                    return 'history';
                }

                if ($field !== '') {
                    return $field;
                }
            }
        }

        return (string) ($payload['event'] ?? $payload['type'] ?? 'unknown');
    }

    private function hasValidWebhookSignature(Request $request): bool
    {
        $secret = (string) config('services.whatsapp.app_secret');

        if ($secret === '') {
            return ! app()->environment('production');
        }

        $signature = (string) $request->header('X-Hub-Signature-256');

        if (! str_starts_with($signature, 'sha256=')) {
            return false;
        }

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

        return hash_equals($expected, $signature);
    }

    private function createAiLeadFromMessage(WhatsappConversation $conversation, string $body, array $payload = []): void
    {
        $syncResult = $this->whatsappInquirySync->syncConversation($conversation->fresh());
        $leadId = (int) ($syncResult['lead_id'] ?? 0);
        if (! $leadId) {
            return;
        }
        $leadData = $this->assistant->extractLeadData($body);
        if (filled($leadData['destination']) || filled($leadData['travel_date']) || filled($leadData['passenger_count'])) {
            DB::table('crm_leads')->where('id', $leadId)->update([
                'destination' => $leadData['destination'] ?: DB::raw('destination'),
                'interest' => $leadData['destination'] ?: DB::raw('interest'),
                'travel_date' => $leadData['travel_date'] ?: DB::raw('travel_date'),
                'passenger_count' => $leadData['passenger_count'] ?: DB::raw('passenger_count'),
                'lead_score' => $leadData['lead_score'],
                'updated_at' => now(),
            ]);
        }

        CustomerTimelineEvent::create([
            'customer_id' => $conversation->customer_id,
            'lead_id' => $leadId,
            'event_type' => 'lead_created',
            'title' => 'WhatsApp inquiry updated',
            'description' => "{$leadData['destination']} / {$leadData['passenger_count']} passenger(s) / {$leadData['lead_score']} score",
            'metadata' => $leadData,
        ]);

        $notification = RealtimeNotification::create([
            'role' => 'Manager',
            'type' => 'lead',
            'title' => 'WhatsApp inquiry received',
            'body' => "{$leadData['destination']} / {$leadData['lead_score']} score",
            'link' => 'leads',
        ]);

        $this->broadcaster->broadcast('notification', $notification->toArray(), 'role:Manager');
        $this->broadcaster->broadcast('conversation-updated', $conversation->fresh()->toArray());
    }

    private function refreshConversationSummary(WhatsappConversation $conversation): void
    {
        $messages = WhatsappMessage::query()
            ->where('conversation_id', $conversation->id)
            ->orderBy('created_at')
            ->get()
            ->toArray();

        if ($messages === []) {
            return;
        }

        $analysis = $this->assistant->analyze($conversation, $messages);
        $summary = ConversationSummary::query()
            ->where('conversation_id', $conversation->id)
            ->orderByDesc('generated_at')
            ->orderByDesc('created_at')
            ->first();

        $attributes = [
            'summary' => $analysis['summary'],
            'key_points' => [
                'travel_dates' => $analysis['travel_dates'],
                'destinations' => $analysis['destinations'],
                'passenger_count' => $analysis['passenger_count'],
                'lead_score' => $analysis['lead_score'] ?? 'Medium',
                'budget' => $analysis['budget'],
                'follow_up_tasks' => $analysis['follow_up_tasks'],
                'confidence' => $analysis['confidence'],
                'source' => $analysis['source'],
            ],
            'next_action' => $analysis['follow_up_tasks'][0]['title'] ?? null,
            'sentiment' => $analysis['sentiment'],
            'generated_at' => now(),
        ];

        if ($summary) {
            $summary->update($attributes);

            return;
        }

        ConversationSummary::create([
            'conversation_id' => $conversation->id,
            ...$attributes,
        ]);
    }
}
