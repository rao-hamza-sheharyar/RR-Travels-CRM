<?php

namespace App\Http\Controllers;

use App\Models\WhatsappConversation;
use App\Services\AuditLogger;
use App\Services\CrmContactBookService;
use App\Services\WhatsappArchiveImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CrmContactBookController extends Controller
{
    public function __construct(
        private CrmContactBookService $contacts,
        private WhatsappArchiveImportService $archives,
        private AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $rows = DB::table('crm_contact_book')
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.strtolower($search).'%';
                $digits = preg_replace('/\D+/', '', $search) ?: '';
                $query->whereRaw('LOWER(name) like ?', [$like])
                    ->orWhereRaw('LOWER(phone) like ?', [$like])
                    ->orWhere('normalized_phone', 'like', '%'.$digits.'%');
            })
            ->orderBy('name')
            ->limit(300)
            ->get();

        return response()->json($rows);
    }

    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240'],
        ]);

        $file = $data['file'];
        $extension = strtolower($file->getClientOriginalExtension());
        abort_unless(in_array($extension, ['csv', 'vcf'], true), 422, 'Upload a CSV or VCF contact file.');

        $path = $file->storeAs('contact-book-imports', now()->format('Ymd-His').'-'.$file->getClientOriginalName());
        $contents = file_get_contents($file->getRealPath()) ?: '';
        $rows = $extension === 'vcf' ? $this->parseVcf($contents) : $this->parseCsv($contents);
        $createdOrUpdated = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $ok = $this->contacts->upsert((string) ($row['name'] ?? ''), (string) ($row['phone'] ?? ''), 'import_'.$extension);
            $ok ? $createdOrUpdated++ : $skipped++;
        }

        $this->audit->log($request, 'crm_contact_book.imported', null, null, null, [
            'file' => $file->getClientOriginalName(),
            'stored_path' => $path,
            'created_or_updated' => $createdOrUpdated,
            'skipped' => $skipped,
        ]);

        return response()->json([
            'created_or_updated' => $createdOrUpdated,
            'skipped' => $skipped,
            'stored_path' => $path,
        ], 201);
    }

    public function archive(Request $request, int $conversationId): JsonResponse
    {
        $conversation = WhatsappConversation::findOrFail($conversationId);
        $this->authorizeWhatsappConversation($request, $conversation);
        $search = trim((string) $request->query('search', ''));

        $rows = DB::table('whatsapp_archive_messages')
            ->where('conversation_id', $conversation->id)
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.strtolower($search).'%';
                $query->where(function ($searchQuery) use ($like): void {
                    $searchQuery->whereRaw('LOWER(message_body) like ?', [$like])
                        ->orWhereRaw('LOWER(sender_name) like ?', [$like]);
                });
            })
            ->orderBy('message_at')
            ->orderBy('id')
            ->limit(500)
            ->get();

        return response()->json($rows);
    }

    public function importArchive(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:txt,zip', 'max:102400'],
            'conversation_id' => ['nullable', 'integer', 'exists:whatsapp_conversations,id'],
        ]);

        $conversation = ! empty($data['conversation_id'])
            ? WhatsappConversation::findOrFail((int) $data['conversation_id'])
            : null;

        if ($conversation) {
            $this->authorizeWhatsappConversation($request, $conversation);
        }

        $result = $this->archives->importUploaded($data['file'], $conversation, $request->user()?->id);
        $this->audit->log($request, 'whatsapp.archive.imported', WhatsappConversation::class, $conversation?->id, null, $result);

        return response()->json($result, 201);
    }

    private function parseCsv(string $contents): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $contents));
        rewind($stream);
        $headers = array_map(fn ($value) => $this->header((string) $value), fgetcsv($stream) ?: []);
        $rows = [];

        while (($values = fgetcsv($stream)) !== false) {
            $values = array_pad($values, count($headers), null);
            $row = array_combine($headers, array_slice($values, 0, count($headers)));
            $rows[] = [
                'name' => $row['name'] ?? $row['full_name'] ?? $row['display_name'] ?? '',
                'phone' => $row['phone'] ?? $row['mobile'] ?? $row['whatsapp'] ?? $row['number'] ?? '',
            ];
        }

        fclose($stream);
        return $rows;
    }

    private function parseVcf(string $contents): array
    {
        preg_match_all('/BEGIN:VCARD(.*?)END:VCARD/s', $contents, $cards);
        $rows = [];

        foreach ($cards[1] ?? [] as $card) {
            preg_match('/^FN(?:;[^:]*)?:(.+)$/mi', $card, $name);
            preg_match_all('/^TEL(?:;[^:]*)?:(.+)$/mi', $card, $phones);
            foreach ($phones[1] ?? [] as $phone) {
                $rows[] = [
                    'name' => trim(str_replace(['\;', '\,'], [';', ','], $name[1] ?? '')),
                    'phone' => trim($phone),
                ];
            }
        }

        return $rows;
    }

    private function header(string $header): string
    {
        return trim(preg_replace('/_+/', '_', strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', trim($header)))), '_');
    }

    private function authorizeWhatsappConversation(Request $request, WhatsappConversation $conversation): void
    {
        $role = (string) $request->user()?->role;
        if (in_array($role, ['Super Admin', 'Admin'], true)) {
            return;
        }

        abort_unless((int) $conversation->assigned_to === (int) $request->user()?->id, 403, 'This conversation is assigned to another agent.');
    }
}
