<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class TawafEnquiryWebhookController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $secret = (string) config('tawaf.webhook_secret');

        if (
            ! config('tawaf.enabled') ||
            strlen($secret) < 32
        ) {
            return response()->json([
                'ok' => false,
                'error' => 'Service unavailable',
            ], 503);
        }

        $raw = $request->getContent();

        if (strlen($raw) > 16384) {
            return response()->json([
                'ok' => false,
            ], 413);
        }

        if (! $request->isJson()) {
            return response()->json([
                'ok' => false,
            ], 415);
        }

        $timestamp = (string) $request->header(
            'X-Tawaf-Timestamp',
            ''
        );

        $signature = (string) $request->header(
            'X-Tawaf-Signature',
            ''
        );

        if (
            ! preg_match('/^\d{10}$/D', $timestamp) ||
            abs(time() - (int) $timestamp) > 300 ||
            ! preg_match('/^[a-f0-9]{64}$/D', $signature)
        ) {
            return response()->json([
                'ok' => false,
                'error' => 'Unauthorized',
            ], 401);
        }

        $expected = hash_hmac(
            'sha256',
            $timestamp.'.'.$raw,
            $secret
        );

        if (! hash_equals($expected, $signature)) {
            return response()->json([
                'ok' => false,
                'error' => 'Unauthorized',
            ], 401);
        }

        $payload = json_decode($raw, true);

        if (! is_array($payload)) {
            return response()->json([
                'ok' => false,
            ], 400);
        }

        $validator = Validator::make($payload, [
            'reference' => [
                'required',
                'string',
                'regex:/^TT-\d{8}-[A-F0-9]{8}$/D',
            ],

            'type' => 'required|in:quick,quote',

            'name' => 'required|string|min:2|max:120',

            'phone' => [
                'required',
                'string',
                'max:30',
                'regex:/^[+()\d\s.\-]+$/D',
            ],

            'email' => 'nullable|email|max:160',

            'destination' => 'nullable|string|max:160',

            'consent_at' => 'required|date',

            'details' => [
                'required',
                'array:airport,month,travellers,stay,duration,room,flexibility,priorities,additional_notes',
            ],

            'details.airport' => 'required|string|max:80',
            'details.month' => 'required|string|max:80',
            'details.travellers' => 'required|string|max:80',
            'details.stay' => 'required|string|max:80',
            'details.duration' => 'nullable|string|max:80',
            'details.room' => 'nullable|string|max:100',
            'details.flexibility' => 'nullable|string|max:80',
            'details.priorities' => 'nullable|string|max:700',
            'details.additional_notes' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ok' => false,
                'error' => 'Invalid enquiry data',
            ], 422);
        }

        $data = $validator->validated();

        $digits = preg_replace('/\D/', '', $data['phone']);

        if (strlen($digits) < 7 || strlen($digits) > 18) {
            return response()->json([
                'ok' => false,
                'error' => 'Invalid phone',
            ], 422);
        }

        $hash = hash('sha256', $raw);
        $now = now('UTC');

        try {
            DB::table('tawaf_enquiries')->insert([
                'reference' => $data['reference'],
                'source' => 'website',
                'enquiry_type' => $data['type'],

                'name' => $data['name'],
                'phone' => $data['phone'],
                'email' => $data['email'] ?? null,

                'destination' => $data['destination'] ?? null,

                'details' => json_encode(
                    $data['details'],
                    JSON_THROW_ON_ERROR
                ),

                'status' => 'new',

                'consent_at' => CarbonImmutable::parse(
                    $data['consent_at']
                )->utc()->toDateTimeString(),

                'received_at' => $now,

                'payload_hash' => $hash,

                'sheet_sync_status' => 'pending',
                'sheet_sync_attempts' => 0,

                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = DB::table('tawaf_enquiries')
                ->where('reference', $data['reference'])
                ->first();

            if (
                $existing &&
                hash_equals($existing->payload_hash, $hash)
            ) {
                return response()->json([
                    'ok' => true,
                    'reference' => $data['reference'],
                    'duplicate' => true,
                ], 200);
            }

            return response()->json([
                'ok' => false,
                'error' => 'Reference conflict',
            ], 409);
        }

        return response()->json([
            'ok' => true,
            'reference' => $data['reference'],
        ], 201);
    }
}
