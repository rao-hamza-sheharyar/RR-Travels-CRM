<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class CallRecordingStorageService
{
    private const MAGIC = "RRREC1\0\0";
    private const CHUNK_BYTES = 1048576;

    public function store(object $recording): object
    {
        $recordingId = trim((string) ($recording->recording_id ?? ''));
        if ($recordingId === '') {
            throw new RuntimeException('Telnyx recording ID is missing.');
        }

        $metadata = $this->retrieveProviderRecording($recordingId);
        $format = strtolower((string) ($recording->format ?: ($metadata['format'] ?? 'mp3')));
        if (! in_array($format, ['mp3', 'wav'], true)) {
            $format = 'mp3';
        }

        $downloadUrl = (string) (
            data_get($metadata, 'download_urls.'.$format)
            ?: data_get($metadata, 'download_urls.mp3')
            ?: data_get($metadata, 'download_urls.wav')
            ?: ''
        );
        $this->assertSafeDownloadUrl($downloadUrl);

        $temporaryDirectory = storage_path('app/private/telnyx-recording-downloads');
        if (! is_dir($temporaryDirectory) && ! mkdir($temporaryDirectory, 0770, true) && ! is_dir($temporaryDirectory)) {
            throw new RuntimeException('Unable to create temporary call recording directory.');
        }

        $temporaryPath = tempnam($temporaryDirectory, 'telnyx-');
        if (! is_string($temporaryPath)) {
            throw new RuntimeException('Unable to allocate temporary call recording file.');
        }

        try {
            $response = Http::accept('*/*')
                ->timeout((int) config('telnyx.recording.download_timeout_seconds', 120))
                ->withOptions([
                    'sink' => $temporaryPath,
                    'allow_redirects' => false,
                ])
                ->get($downloadUrl);

            if (! $response->successful()) {
                throw new RuntimeException('Telnyx recording download failed with HTTP '.$response->status().'.');
            }

            clearstatcache(true, $temporaryPath);
            $size = filesize($temporaryPath);
            if (! is_int($size) || $size <= 0) {
                throw new RuntimeException('Downloaded call recording is empty.');
            }

            $maximum = (int) config('telnyx.recording.max_download_bytes', 524288000);
            if ($size > $maximum) {
                throw new RuntimeException('Downloaded call recording exceeds the configured size limit.');
            }

            $sha256 = hash_file('sha256', $temporaryPath);
            if (! is_string($sha256)) {
                throw new RuntimeException('Unable to hash downloaded call recording.');
            }

            $disk = (string) config('telnyx.recording.storage_disk', 'local');
            $relativePath = sprintf(
                'telnyx-call-recordings/%s/%s/%s.rrrec',
                now()->format('Y'),
                now()->format('m'),
                preg_replace('/[^A-Za-z0-9_-]/', '_', $recordingId)
            );

            $filesystem = Storage::disk($disk);
            $filesystem->makeDirectory(dirname($relativePath));
            $absolutePath = $filesystem->path($relativePath);
            $this->encryptFile($temporaryPath, $absolutePath);

            DB::table('telnyx_call_recordings')->where('id', $recording->id)->update([
                'status' => 'stored',
                'format' => $format,
                'channels' => $recording->channels ?: ($metadata['channels'] ?? null),
                'storage_disk' => $disk,
                'storage_path' => $relativePath,
                'encryption_version' => 'sodium-secretstream-xchacha20poly1305-v1',
                'mime_type' => $format === 'wav' ? 'audio/wav' : 'audio/mpeg',
                'size_bytes' => $size,
                'sha256' => $sha256,
                'downloaded_at' => now(),
                'processing_error' => null,
                'updated_at' => now(),
            ]);

            if ((bool) config('telnyx.recording.delete_provider_copy_after_download', false)) {
                $this->deleteProviderCopy($recordingId);
                DB::table('telnyx_call_recordings')->where('id', $recording->id)->update([
                    'provider_deleted_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return DB::table('telnyx_call_recordings')->where('id', $recording->id)->first();
        } catch (Throwable $exception) {
            DB::table('telnyx_call_recordings')->where('id', $recording->id)->update([
                'status' => 'storage_failed',
                'processing_error' => mb_substr($exception->getMessage(), 0, 5000),
                'updated_at' => now(),
            ]);

            throw $exception;
        } finally {
            @unlink($temporaryPath);
        }
    }

    public function streamDecrypted(object $recording): void
    {
        $disk = (string) ($recording->storage_disk ?: config('telnyx.recording.storage_disk', 'local'));
        $path = (string) ($recording->storage_path ?? '');
        if ($path === '' || ! Storage::disk($disk)->exists($path)) {
            throw new RuntimeException('Encrypted call recording file is unavailable.');
        }

        $handle = fopen(Storage::disk($disk)->path($path), 'rb');
        if (! is_resource($handle)) {
            throw new RuntimeException('Unable to open encrypted call recording.');
        }

        try {
            $magic = $this->readExactly($handle, strlen(self::MAGIC));
            if ($magic !== self::MAGIC) {
                throw new RuntimeException('Invalid call recording container.');
            }

            $header = $this->readExactly(
                $handle,
                SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES
            );
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $this->encryptionKey());
            $sawFinalFrame = false;

            while (! feof($handle)) {
                $lengthBytes = fread($handle, 4);
                if ($lengthBytes === '' || $lengthBytes === false) {
                    break;
                }
                if (strlen($lengthBytes) !== 4) {
                    throw new RuntimeException('Truncated encrypted call recording frame.');
                }

                $length = unpack('Nlength', $lengthBytes)['length'] ?? 0;
                if ($length <= 0 || $length > self::CHUNK_BYTES + 1024) {
                    throw new RuntimeException('Invalid encrypted call recording frame length.');
                }

                $ciphertext = $this->readExactly($handle, $length);
                $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $ciphertext);
                if ($result === false) {
                    throw new RuntimeException('Call recording decryption failed.');
                }

                [$plaintext, $tag] = $result;
                echo $plaintext;
                if (function_exists('ob_flush')) {
                    @ob_flush();
                }
                flush();

                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    $sawFinalFrame = true;
                    break;
                }
            }

            if (! $sawFinalFrame) {
                throw new RuntimeException('Encrypted call recording is incomplete.');
            }
        } finally {
            fclose($handle);
        }
    }

    public function deleteLocalCopy(object $recording): void
    {
        $path = (string) ($recording->storage_path ?? '');
        if ($path === '') {
            return;
        }

        $disk = (string) ($recording->storage_disk ?: config('telnyx.recording.storage_disk', 'local'));
        Storage::disk($disk)->delete($path);
    }

    public function deleteProviderCopy(string $recordingId): void
    {
        if ($recordingId === '') {
            return;
        }
        if (blank(config('telnyx.api_key'))) {
            throw new RuntimeException('Telnyx API key is required to delete the provider recording copy.');
        }

        $response = Http::acceptJson()
            ->withToken((string) config('telnyx.api_key'))
            ->timeout((int) config('telnyx.request_timeout', 10))
            ->delete('https://api.telnyx.com/v2/recordings/'.rawurlencode($recordingId));

        if (! $response->successful() && $response->status() !== 404) {
            throw new RuntimeException('Unable to delete the Telnyx provider recording copy.');
        }
    }

    public function downloadFilename(object $recording): string
    {
        $extension = strtolower((string) ($recording->format ?: 'mp3'));
        if (! in_array($extension, ['mp3', 'wav'], true)) {
            $extension = 'mp3';
        }

        return 'rr-travels-call-'.($recording->id ?? 'recording').'.'.$extension;
    }

    private function retrieveProviderRecording(string $recordingId): array
    {
        $response = Http::acceptJson()
            ->withToken((string) config('telnyx.api_key'))
            ->timeout((int) config('telnyx.request_timeout', 10))
            ->get('https://api.telnyx.com/v2/recordings/'.rawurlencode($recordingId));

        if (! $response->successful()) {
            throw new RuntimeException('Unable to retrieve Telnyx recording metadata.');
        }

        $data = $response->json('data');
        if (! is_array($data)) {
            throw new RuntimeException('Telnyx recording metadata response is invalid.');
        }

        return $data;
    }

    private function assertSafeDownloadUrl(string $url): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '' || filter_var($host, FILTER_VALIDATE_IP)) {
            throw new RuntimeException('Unsafe Telnyx recording download URL.');
        }

        $allowed = (array) config('telnyx.recording.allowed_download_hosts', []);
        foreach ($allowed as $suffix) {
            $suffix = ltrim(strtolower(trim((string) $suffix)), '.');
            if ($suffix !== '' && ($host === $suffix || str_ends_with($host, '.'.$suffix))) {
                return;
            }
        }

        throw new RuntimeException('Telnyx recording download host is not allow-listed.');
    }

    private function encryptFile(string $sourcePath, string $destinationPath): void
    {
        $source = fopen($sourcePath, 'rb');
        $destination = fopen($destinationPath, 'wb');
        if (! is_resource($source) || ! is_resource($destination)) {
            if (is_resource($source)) fclose($source);
            if (is_resource($destination)) fclose($destination);
            throw new RuntimeException('Unable to open call recording encryption streams.');
        }

        try {
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->encryptionKey());
            fwrite($destination, self::MAGIC);
            fwrite($destination, $header);

            $current = fread($source, self::CHUNK_BYTES);
            while ($current !== false && $current !== '') {
                $next = fread($source, self::CHUNK_BYTES);
                $final = $next === false || $next === '';
                $ciphertext = sodium_crypto_secretstream_xchacha20poly1305_push(
                    $state,
                    $current,
                    '',
                    $final
                        ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                        : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE
                );
                fwrite($destination, pack('N', strlen($ciphertext)));
                fwrite($destination, $ciphertext);
                $current = $next;
            }
        } finally {
            fclose($source);
            fclose($destination);
        }
    }

    private function encryptionKey(): string
    {
        $configured = trim((string) config('telnyx.recording.encryption_key'));
        if (str_starts_with($configured, 'base64:')) {
            $configured = substr($configured, 7);
        }

        $key = base64_decode($configured, true);
        if (! is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new RuntimeException('TELNYX_RECORDING_ENCRYPTION_KEY must be a base64-encoded 32-byte key.');
        }

        return $key;
    }

    private function readExactly($handle, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length && ! feof($handle)) {
            $chunk = fread($handle, $length - strlen($buffer));
            if ($chunk === false) {
                throw new RuntimeException('Unable to read encrypted call recording.');
            }
            $buffer .= $chunk;
        }

        if (strlen($buffer) !== $length) {
            throw new RuntimeException('Truncated encrypted call recording.');
        }

        return $buffer;
    }
}
