<?php

namespace Tests\Feature;

use App\Services\TelnyxCallControlClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelnyxTelephonyTokenResponseTest extends TestCase
{
    private string $token = 'eyJhbGciOiJIUzUxMiIsInR5cCI6IkpXVCJ9.eyJhdWQiOiJ0ZWxueHhfdGVsZXBob255Iiwic3ViIjoidGVzdC1jcmVkZW50aWFsIn0.c2lnbmF0dXJl';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('telnyx.api_key', 'test-api-key');
    }

    public function test_plain_text_token_response_is_supported(): void
    {
        Http::fake(fn () => Http::response($this->token, 201, ['Content-Type' => 'text/plain']));

        $this->assertSame(
            $this->token,
            app(TelnyxCallControlClient::class)->createTelephonyToken('credential-plain'),
        );
    }

    public function test_json_string_token_response_is_supported(): void
    {
        Http::fake(fn () => Http::response(json_encode($this->token), 201, ['Content-Type' => 'application/json']));

        $this->assertSame(
            $this->token,
            app(TelnyxCallControlClient::class)->createTelephonyToken('credential-json-string'),
        );
    }

    public function test_nested_token_response_is_supported(): void
    {
        Http::fake(fn () => Http::response(['data' => ['token' => $this->token]], 201));

        $this->assertSame(
            $this->token,
            app(TelnyxCallControlClient::class)->createTelephonyToken('credential-nested'),
        );
    }
}
