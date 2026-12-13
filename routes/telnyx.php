<?php

use App\Http\Controllers\CallRecordingController;
use App\Http\Controllers\TelnyxAgentPhoneController;
use App\Http\Controllers\TelnyxGlobalPhoneController;
use App\Http\Controllers\TelnyxWebhookController;
use App\Http\Controllers\TelnyxWhatsappController;
use App\Http\Controllers\WhatsappController;
use Illuminate\Support\Facades\Route;

Route::post('webhooks/telnyx/messaging', [TelnyxWebhookController::class, 'messaging'])
    ->middleware('throttle:webhooks')
    ->middleware(\App\Http\Middleware\SyncTelnyxWhatsappLead::class);
Route::post('webhooks/telnyx/voice', [TelnyxWebhookController::class, 'voice'])
    ->middleware('throttle:webhooks');
Route::post('webhooks/telnyx/recordings', [TelnyxWebhookController::class, 'recordings'])
    ->middleware('throttle:webhooks');

Route::view('call-recordings', 'telnyx.call-recordings')
    ->middleware(['auth', 'password.changed', 'portfolio.demo', 'role:Super Admin,Admin,Manager,Agent']);
Route::view('agent-phone', 'telnyx.agent-phone')
    ->middleware(['auth', 'password.changed', 'portfolio.demo', 'role:Super Admin,Admin,Manager,Agent']);

Route::get('api/telnyx/status', [TelnyxWebhookController::class, 'status'])
    ->middleware(['auth', 'password.changed', 'throttle:crm-api', 'portfolio.demo', 'role:Super Admin,Admin,Manager']);
Route::get('api/telnyx/setup', [CallRecordingController::class, 'setup'])
    ->middleware(['auth', 'password.changed', 'throttle:crm-api', 'portfolio.demo', 'role:Super Admin,Admin,Manager,Agent']);

Route::middleware(['auth', 'password.changed', 'portfolio.demo'])->prefix('api')->group(function (): void {
    Route::get('whatsapp/status', [TelnyxWhatsappController::class, 'status'])->middleware('role:Super Admin,Admin,Manager,Agent');
    Route::get('whatsapp/dashboard-stats', [TelnyxWhatsappController::class, 'dashboardStats'])->middleware('role:Super Admin,Admin,Manager,Agent');

    Route::get('call-recordings', [CallRecordingController::class, 'index'])->middleware('role:Super Admin,Admin,Manager,Agent');
    Route::get('call-recordings/{id}/download', [CallRecordingController::class, 'download'])->middleware('role:Super Admin,Admin,Manager,Agent');
    Route::post('call-recordings/{id}/stop', [CallRecordingController::class, 'stop'])->middleware(['throttle:crm-api', 'role:Super Admin,Admin,Manager,Agent']);
    Route::patch('call-recordings/{id}/legal-hold', [CallRecordingController::class, 'legalHold'])->middleware(['throttle:crm-api', 'audit.admin', 'role:Super Admin,Admin']);
    Route::delete('call-recordings/{id}', [CallRecordingController::class, 'destroy'])->middleware(['throttle:crm-api', 'audit.admin', 'role:Super Admin,Admin']);
    Route::post('leads/{lead}/recorded-call', [CallRecordingController::class, 'startRecordedCall'])->middleware(['throttle:crm-api', 'role:Super Admin,Admin,Manager,Agent']);

    Route::get('telnyx/agent-phone/status', [TelnyxAgentPhoneController::class, 'status'])->middleware('role:Super Admin,Admin,Manager,Agent');
    Route::post('telnyx/agent-phone/heartbeat', [TelnyxAgentPhoneController::class, 'heartbeat'])->middleware(['throttle:crm-api', 'role:Super Admin,Admin,Manager,Agent']);
    Route::post('telnyx/agent-phone/recording-policy', [TelnyxAgentPhoneController::class, 'acknowledgeRecordingPolicy'])->middleware(['throttle:crm-api', 'role:Super Admin,Admin,Manager,Agent']);
    Route::post('telnyx/agent-phone/token', [TelnyxAgentPhoneController::class, 'token'])->middleware(['throttle:crm-api', 'role:Super Admin,Admin,Manager,Agent']);
    Route::get('telnyx/call-sessions', [TelnyxAgentPhoneController::class, 'sessions'])->middleware('role:Super Admin,Admin,Manager,Agent');

    Route::get('telnyx/global-phone/status', [TelnyxGlobalPhoneController::class, 'status'])->middleware('role:Super Admin,Admin,Manager,Agent');
    Route::get('telnyx/global-phone/transfer-targets', [TelnyxGlobalPhoneController::class, 'transferTargets'])->middleware('role:Super Admin,Admin,Manager,Agent');
    Route::post('telnyx/global-phone/transfer', [TelnyxGlobalPhoneController::class, 'transfer'])->middleware(['throttle:crm-api', 'role:Super Admin,Admin,Manager,Agent']);
    Route::get('telnyx/call-transfers', [TelnyxGlobalPhoneController::class, 'transfers'])->middleware('role:Super Admin,Admin,Manager,Agent');

    Route::get('telnyx/agent-endpoints', [TelnyxAgentPhoneController::class, 'endpoints'])->middleware('role:Super Admin,Admin,Manager');
    Route::put('telnyx/agent-endpoints/{user}', [TelnyxAgentPhoneController::class, 'upsertEndpoint'])->middleware(['throttle:crm-api', 'audit.admin', 'role:Super Admin,Admin,Manager']);
    Route::post('telnyx/agent-endpoints/{user}/provision-webrtc', [TelnyxAgentPhoneController::class, 'provisionWebrtc'])->middleware(['throttle:crm-api', 'audit.admin', 'role:Super Admin,Admin,Manager']);
});

Route::post('api/whatsapp/conversations/{id}/messages', [WhatsappController::class, 'sendMessage'])
    ->middleware(['auth', 'password.changed', 'throttle:crm-api', 'portfolio.demo', 'role:Super Admin,Admin,Manager,Agent']);
