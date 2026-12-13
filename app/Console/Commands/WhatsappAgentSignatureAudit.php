<?php

namespace App\Console\Commands;

use App\Models\WhatsappConversation;
use App\Services\WhatsappInquiryLeadSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class WhatsappAgentSignatureAudit extends Command
{
    protected $signature = 'whatsapp:agent-signature-audit {--phone= : Customer phone number to inspect} {--conversation-id= : Conversation ID to inspect}';

    protected $description = 'Audit WhatsApp Business App agent signature assignment for one phone or conversation.';

    public function handle(WhatsappInquiryLeadSyncService $sync): int
    {
        $conversations = $this->conversations();

        if ($conversations->isEmpty()) {
            $this->warn('No matching WhatsApp conversation found.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($conversations as $conversation) {
            $preview = $sync->assignmentPreview($conversation);
            $latest = DB::table('whatsapp_messages')
                ->where('conversation_id', $conversation->id)
                ->where('direction', 'outbound_app')
                ->orderByRaw('COALESCE(sent_at, whatsapp_timestamp, created_at) DESC')
                ->orderByDesc('id')
                ->limit(3)
                ->pluck('body')
                ->map(fn ($body) => substr((string) $body, 0, 80))
                ->implode(' | ');

            $rows[] = [
                'conversation_id' => $preview['conversation_id'] ?? $conversation->id,
                'phone' => $preview['phone'] ?? $conversation->phone,
                'current_assigned_agent' => $this->userName($preview['current_assigned_agent_id'] ?? null),
                'latest_outbound_app_messages' => $latest ?: '-',
                'detected_agent_name' => $preview['detected_agent_name'] ?? '-',
                'matched_crm_user' => $this->userName($preview['detected_agent_id'] ?? null),
                'linked_lead_id' => $preview['lead_id'] ?? '-',
                'action_needed' => ! empty($preview['action_needed']) ? 'yes' : 'no',
            ];
        }

        $this->table([
            'conversation id',
            'phone',
            'current assigned agent',
            'latest outbound_app messages',
            'detected agent name',
            'matched CRM user',
            'linked lead id',
            'action needed',
        ], $rows);

        return self::SUCCESS;
    }

    private function conversations()
    {
        $query = WhatsappConversation::query();

        if (filled($this->option('conversation-id'))) {
            return $query->whereKey((int) $this->option('conversation-id'))->get();
        }

        $phone = preg_replace('/\D+/', '', (string) $this->option('phone'));
        if ($phone !== '') {
            $suffix = substr($phone, -8);
            $query->where(function ($inner) use ($phone, $suffix): void {
                $inner->whereRaw($this->phoneDigitsSql('phone').' = ?', [$phone]);
                if ($suffix !== '') {
                    $inner->orWhere('phone', 'like', '%'.$suffix);
                }
            });
        }

        return $query->orderByDesc('updated_at')->limit(20)->get();
    }

    private function userName(mixed $id): string
    {
        return $id ? (string) (DB::table('users')->where('id', (int) $id)->value('name') ?: $id) : '-';
    }

    private function phoneDigitsSql(string $column): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, 'p:', ''), 'P:', ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";
    }
}

