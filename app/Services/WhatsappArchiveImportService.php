<?php

namespace App\Services;

use App\Models\WhatsappConversation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

class WhatsappArchiveImportService
{
    public function __construct(private CrmContactBookService $contactBook) {}

    public function import(UploadedFile $file, ?WhatsappConversation $conversation, ?int $userId): array
    {
        $report = $this->importUploaded($file, $conversation, $userId);
        return $report['files'][0] ?? $report;
    }

    public function importUploaded(UploadedFile $file, ?WhatsappConversation $conversation, ?int $userId): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $items = $extension === 'zip'
            ? $this->txtFilesFromZip($file)
            : [[
                'filename' => $file->getClientOriginalName(),
                'contents' => file_get_contents($file->getRealPath()) ?: '',
                'zip_entry' => null,
            ]];

        $report = [
            'total_files' => count($items),
            'imported_messages' => 0,
            'skipped_files' => 0,
            'errors' => [],
            'files' => [],
        ];

        foreach ($items as $item) {
            try {
                $result = $this->importTextContents($item['filename'], $item['contents'], $conversation, $userId, $file->getClientOriginalName(), $item['zip_entry']);
                $report['files'][] = $result;
                if (($result['skipped'] ?? false) === true) {
                    $report['skipped_files']++;
                } else {
                    $report['imported_messages'] += (int) ($result['parsed'] ?? 0);
                }
            } catch (\Throwable $exception) {
                $report['skipped_files']++;
                $report['errors'][] = ['file' => $item['filename'], 'error' => $exception->getMessage()];
            }
        }

        return $report;
    }

    private function importTextContents(string $filename, string $contents, ?WhatsappConversation $conversation, ?int $userId, string $uploadName, ?string $zipEntry = null): array
    {
        $checksum = hash('sha256', $contents);
        $existingImport = DB::table('whatsapp_archive_imports')->where('checksum', $checksum)->first();
        if ($existingImport) {
            return [
                'filename' => $filename,
                'import_id' => (int) $existingImport->id,
                'parsed' => 0,
                'skipped' => true,
                'reason' => 'duplicate_checksum',
            ];
        }

        $messages = $this->parse((string) $contents);
        if ($messages === []) {
            return [
                'filename' => $filename,
                'parsed' => 0,
                'skipped' => true,
                'reason' => 'no_messages_found',
            ];
        }

        $path = 'whatsapp-archive-imports/'.now()->format('Ymd-His').'-'.Str::random(8).'-'.basename($filename);
        Storage::put($path, $contents);
        $identity = $this->detectIdentity($filename, $messages);
        $linkedConversation = $conversation ?: $this->matchConversationFromIdentity($identity) ?: $this->createArchiveConversation($identity, $checksum);

        $importId = DB::table('whatsapp_archive_imports')->insertGetId([
            'uploaded_by' => $userId,
            'conversation_id' => $linkedConversation?->id,
            'original_filename' => $uploadName,
            'stored_path' => $path,
            'checksum' => $checksum,
            'stats' => json_encode([
                'parsed' => count($messages),
                'linked_conversation_id' => $linkedConversation?->id,
                'source_filename' => $filename,
                'zip_entry' => $zipEntry,
                'identity' => $identity,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($messages as $message) {
            DB::table('whatsapp_archive_messages')->insert([
                'import_id' => $importId,
                'conversation_id' => $linkedConversation?->id,
                'normalized_phone' => $linkedConversation ? $this->contactBook->normalizePhone($linkedConversation->phone) : null,
                'sender_name' => $message['sender'],
                'sender_phone' => null,
                'message_body' => $message['body'],
                'message_at' => $message['message_at'],
                'raw_line' => $message['raw'],
                'raw_payload' => json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if ($this->isArchiveOnlyConversation($linkedConversation)) {
            DB::table('whatsapp_conversations')->where('id', $linkedConversation->id)->update([
                'last_message_at' => collect($messages)->pluck('message_at')->filter()->max(),
                'updated_at' => now(),
            ]);
        }

        return [
            'filename' => $filename,
            'import_id' => $importId,
            'stored_path' => $path,
            'parsed' => count($messages),
            'conversation_id' => $linkedConversation?->id,
            'archive_only' => $this->isArchiveOnlyConversation($linkedConversation),
        ];
    }

    public function parse(string $contents): array
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
        $lines = preg_split('/\r\n|\r|\n/', $contents) ?: [];
        $messages = [];

        foreach ($lines as $line) {
            $parsed = $this->parseLine($line);
            if ($parsed) {
                $messages[] = $parsed;
                continue;
            }

            if ($messages !== [] && trim($line) !== '') {
                $last = count($messages) - 1;
                $messages[$last]['body'] .= "\n".$line;
                $messages[$last]['raw'] .= "\n".$line;
            }
        }

        return $messages;
    }

    private function parseLine(string $line): ?array
    {
        $patterns = [
            '/^\[(?<date>\d{1,2}\/\d{1,2}\/\d{2,4}),?\s+(?<time>\d{1,2}:\d{2}(?::\d{2})?\s?(?:AM|PM|am|pm)?)\]\s(?<sender>[^:]+):\s(?<body>.*)$/u',
            '/^(?<date>\d{1,2}\/\d{1,2}\/\d{2,4}),?\s+(?<time>\d{1,2}:\d{2}(?::\d{2})?\s?(?:AM|PM|am|pm)?)\s-\s(?<sender>[^:]+):\s(?<body>.*)$/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $line, $matches)) {
                return [
                    'message_at' => $this->parseDate($matches['date'].' '.$matches['time'])?->toDateTimeString(),
                    'sender' => trim($matches['sender']),
                    'body' => trim($matches['body']),
                    'raw' => $line,
                ];
            }
        }

        return null;
    }

    private function parseDate(string $value): ?Carbon
    {
        foreach (['d/m/Y H:i:s', 'd/m/Y H:i', 'd/m/y H:i:s', 'd/m/y H:i', 'm/d/y h:i A', 'm/d/Y h:i A', 'm/d/y H:i', 'm/d/Y H:i'] as $format) {
            try {
                return Carbon::createFromFormat($format, $value);
            } catch (\Throwable) {
                // Try next known WhatsApp export format.
            }
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function matchConversation(array $message): ?WhatsappConversation
    {
        $sender = trim((string) ($message['sender'] ?? ''));
        if ($sender === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $sender) ?: '';
        if ($digits !== '') {
            return WhatsappConversation::query()
                ->where('phone', 'like', '%'.substr($digits, -8).'%')
                ->latest('updated_at')
                ->first();
        }

        return WhatsappConversation::query()
            ->whereRaw('LOWER(customer_name) = ?', [strtolower($sender)])
            ->latest('updated_at')
            ->first();
    }

    private function txtFilesFromZip(UploadedFile $file): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new \RuntimeException('ZIP support is not available on this server.');
        }

        $zip = new ZipArchive();
        if ($zip->open($file->getRealPath()) !== true) {
            throw new \RuntimeException('ZIP file could not be opened.');
        }

        $items = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            $safeName = str_replace('\\', '/', $name);
            if (
                str_contains($safeName, '../')
                || str_starts_with($safeName, '/')
                || ! str_ends_with(strtolower($safeName), '.txt')
            ) {
                continue;
            }

            $stats = $zip->statIndex($index) ?: [];
            if ((int) ($stats['size'] ?? 0) > 5 * 1024 * 1024) {
                continue;
            }

            $contents = $zip->getFromIndex($index);
            if ($contents === false || trim($contents) === '') {
                continue;
            }

            $items[] = [
                'filename' => basename($safeName),
                'contents' => $contents,
                'zip_entry' => $safeName,
            ];
        }

        $zip->close();
        return $items;
    }

    private function detectIdentity(string $filename, array $messages): array
    {
        $base = preg_replace('/\.txt$/i', '', basename($filename)) ?: $filename;
        $base = trim(preg_replace('/^WhatsApp Chat with\s+/i', '', $base));
        $digits = preg_replace('/\D+/', '', $base) ?: '';
        $name = trim(preg_replace('/[_-]+/', ' ', preg_replace('/\+?\d[\d\s().-]+/', '', $base) ?? '') ?? '');

        foreach ($messages as $message) {
            $sender = trim((string) ($message['sender'] ?? ''));
            if ($digits === '') {
                $digits = preg_replace('/\D+/', '', $sender) ?: '';
            }
            if ($name === '' && preg_replace('/\D+/', '', $sender) === '') {
                $name = $sender;
            }
        }

        $contact = $digits !== '' ? $this->contactBook->findByPhone($digits) : null;
        $contact ??= $name !== '' ? $this->contactBook->findByName($name) : null;

        return [
            'name' => $contact->name ?? ($name ?: null),
            'phone' => $contact->phone ?? ($digits ?: null),
            'normalized_phone' => $contact->normalized_phone ?? ($digits ?: null),
            'contact_book_id' => $contact->id ?? null,
        ];
    }

    private function matchConversationFromIdentity(array $identity): ?WhatsappConversation
    {
        $phone = (string) ($identity['normalized_phone'] ?? $identity['phone'] ?? '');
        $digits = preg_replace('/\D+/', '', $phone) ?: '';
        if ($digits !== '') {
            $conversation = WhatsappConversation::query()
                ->where('phone', $phone)
                ->orWhere('phone', ltrim($phone, '+'))
                ->orWhere('phone', 'like', '%'.substr($digits, -8).'%')
                ->latest('updated_at')
                ->first();
            if ($conversation) {
                return $conversation;
            }
        }

        $name = trim((string) ($identity['name'] ?? ''));
        if ($name !== '') {
            return WhatsappConversation::query()
                ->whereRaw('LOWER(customer_name) = ?', [strtolower($name)])
                ->latest('updated_at')
                ->first();
        }

        return null;
    }

    private function createArchiveConversation(array $identity, string $checksum): WhatsappConversation
    {
        $name = trim((string) ($identity['name'] ?? '')) ?: 'Imported Archive';
        $phone = trim((string) ($identity['normalized_phone'] ?? $identity['phone'] ?? ''));
        if ($phone === '') {
            $phone = 'archive-'.substr($checksum, 0, 12);
        }

        return WhatsappConversation::create([
            'customer_name' => mb_substr($name, 0, 120),
            'phone' => mb_substr($phone, 0, 80),
            'status' => 'Closed',
            'priority' => 'Normal',
            'notes' => 'Archive-only conversation created from imported WhatsApp TXT export.',
            'labels' => ['Archive Only'],
            'unread_count' => 0,
        ]);
    }

    private function isArchiveOnlyConversation(?WhatsappConversation $conversation): bool
    {
        if (! $conversation) {
            return false;
        }

        return in_array('Archive Only', (array) ($conversation->labels ?? []), true);
    }
}
