<?php

namespace App\Http\Controllers;

use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\RbacService;
use App\Services\TelnyxMessagingService;
use App\Services\WhatsappReadStateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TelnyxWhatsappController extends Controller
{
    public function __construct(
        private TelnyxMessagingService $messaging,
        private WhatsappReadStateService $readStates,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $canSend = RbacService::can($request->user()?->role, 'whatsapp.send_message', 'create')
            && $this->messaging->isConfigured()
            && (bool) config('telnyx.whatsapp_enabled', false);

        return response()->json([
            'provider' => 'telnyx',
            'configured' => $this->messaging->isConfigured(),
            'send_enabled' => (bool) config('telnyx.whatsapp_enabled', false),
            'can_send' => $canSend,
            'phone_number' => config('telnyx.phone_number'),
            'webhook_url' => url('/webhooks/telnyx/messaging'),
            'crm_timezone' => config('app.timezone'),
            'mode' => 'telnyx-omnichannel',
        ]);
    }

    public function dashboardStats(): JsonResponse
    {
        return response()->json([
            ...$this->readStates->dashboardStats(0),
            'provider' => 'telnyx',
            'fetched_at' => now()->toDateTimeString(),
        ]);
    }

    public function sendMessage(
        Request $request,
        int $id
    ): JsonResponse {
        // TELNYX_WHATSAPP_VOICE_NOTE_V2
        $conversation = WhatsappConversation::query()
            ->findOrFail($id);

        $user = $request->user();

        abort_unless($user, 401);

        if (
            $user->isAgent()
            && ! $user->isInquiryManager()
        ) {
            abort_unless(
                (int) ($conversation->assigned_to ?? 0)
                    === (int) $user->id,
                403,
                'This conversation is assigned to another agent.'
            );
        }

        $data = $request->validate([
            'body' => [
                'nullable',
                'string',
                'max:4096',
                'required_without_all:template_name,media',
            ],

            'template_name' => [
                'nullable',
                'string',
                'max:255',
                'required_without_all:body,media',
            ],

            'media' => [
                'nullable',
                'file',
                'max:12288',
                'mimetypes:audio/webm,video/webm,audio/ogg,'
                    .'audio/mpeg,audio/mp4,audio/x-m4a',
            ],

            'voice_note' => [
                'nullable',
                'boolean',
            ],
        ]);

        $file = $request->file('media');

        if (
            filled($data['template_name'] ?? null)
            && blank($data['body'] ?? null)
            && ! $file
        ) {
            return response()->json([
                'sent' => false,

                'message' =>
                    'Telnyx WhatsApp template components are '
                    .'not configured for this CRM action yet.',
            ], 422);
        }

        $lead = $conversation->lead_id
            ? DB::table('crm_leads')
                ->where('id', $conversation->lead_id)
                ->first()
            : null;

        if (! $lead) {
            return response()->json([
                'sent' => false,

                'message' =>
                    'Link this WhatsApp conversation to a CRM '
                    .'lead before sending through Telnyx.',
            ], 422);
        }

        if ($file) {
            $mimeType = strtolower(
                (string) (
                    $file->getMimeType()
                    ?: $file->getClientMimeType()
                )
            );

            $allowedMimeTypes = [
                'audio/webm',
                'video/webm',
                'audio/ogg',
                'audio/mpeg',
                'audio/mp4',
                'audio/x-m4a',
            ];

            if (! in_array(
                $mimeType,
                $allowedMimeTypes,
                true
            )) {
                return response()->json([
                    'sent' => false,

                    'message' =>
                        'Unsupported voice-note format: '
                        .$mimeType,
                ], 422);
            }

            $temporaryPath = $file->getRealPath();

            if (
                ! is_string($temporaryPath)
                || ! is_file($temporaryPath)
            ) {
                return response()->json([
                    'sent' => false,
                    'message' => 'Voice-note upload was not received.',
                ], 422);
            }

            $disk = \Illuminate\Support\Facades\Storage::disk(
                'public'
            );

            $directory =
                'whatsapp-media/outbound-voice/'
                .now()->format('Y/m');

            $disk->makeDirectory($directory);

            $filename =
                'voice-note-'
                .\Illuminate\Support\Str::uuid()
                .'.ogg';

            $localPath = $directory.'/'.$filename;
            $outputPath = $disk->path($localPath);

            $arguments = [
                '/usr/bin/ffmpeg',
                '-hide_banner',
                '-loglevel',
                'error',
                '-y',
                '-i',
                $temporaryPath,
                '-vn',
                '-ac',
                '1',
                '-ar',
                '48000',
                '-c:a',
                'libopus',
                '-b:a',
                '32k',
                '-vbr',
                'on',
                '-application',
                'voip',
                $outputPath,
            ];

            $command = implode(
                ' ',
                array_map(
                    'escapeshellarg',
                    $arguments
                )
            ).' 2>&1';

            $conversionOutput = [];
            $conversionCode = 1;

            exec(
                $command,
                $conversionOutput,
                $conversionCode
            );

            if (
                $conversionCode !== 0
                || ! is_file($outputPath)
                || filesize($outputPath) < 1
            ) {
                $disk->delete($localPath);

                \Illuminate\Support\Facades\Log::error(
                    'WhatsApp voice-note conversion failed.',
                    [
                        'conversation_id' => $conversation->id,
                        'mime_type' => $mimeType,
                        'exit_code' => $conversionCode,

                        'output' => array_slice(
                            $conversionOutput,
                            -10
                        ),
                    ]
                );

                return response()->json([
                    'sent' => false,

                    'message' =>
                        'Voice note could not be converted '
                        .'to WhatsApp audio format.',
                ], 422);
            }

            $relativeUrl = $disk->url($localPath);

            $publicUrl = str_starts_with(
                $relativeUrl,
                'https://'
            )
                ? $relativeUrl
                : url($relativeUrl);

            try {
                $activity =
                    $this->messaging->sendWhatsappAudio(
                        $lead,
                        $user,
                        $publicUrl,
                        $localPath,
                        'audio/ogg',
                        $filename
                    );
            } catch (\Throwable $exception) {
                $disk->delete($localPath);

                \Illuminate\Support\Facades\Log::error(
                    'Telnyx WhatsApp audio send failed.',
                    [
                        'conversation_id' => $conversation->id,
                        'lead_id' => $lead->id,

                        'message' =>
                            $exception->getMessage(),
                    ]
                );

                throw $exception;
            }
        } else {
            $activity = $this->messaging->sendWhatsapp(
                $lead,
                $user,
                trim((string) $data['body'])
            );
        }

        $message = WhatsappMessage::query()
            ->where(
                'conversation_id',
                $conversation->id
            )
            ->where(
                'whatsapp_message_id',
                $activity->provider_sid
            )
            ->first();

        return response()->json([
            'sent' => true,
            'provider' => 'telnyx',
            'activity' => $activity,
            'message' => $message,
        ], 201);
    }
}
