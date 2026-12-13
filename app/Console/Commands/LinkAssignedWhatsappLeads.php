<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LinkAssignedWhatsappLeads extends Command
{
    protected $signature = 'whatsapp:link-assigned-leads {--dry-run : Report matches without updating links} {--limit=1000 : Maximum assigned leads to scan}';

    protected $description = 'Safely link assigned CRM leads to matching WhatsApp conversations by normalized phone or wa_id.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));

        $leads = DB::table('crm_leads')
            ->whereNotNull('assigned_agent_id')
            ->where(function ($query): void {
                $query->whereNull('whatsapp_conversation_id')->orWhere('whatsapp_conversation_id', 0);
            })
            ->orderByDesc(DB::raw('COALESCE(last_message_at, updated_at, first_inquiry_at, created_at)'))
            ->limit($limit)
            ->get(['id', 'name', 'phone', 'normalized_phone', 'assigned_agent_id', 'whatsapp_conversation_id']);

        $matched = 0;
        $ambiguous = 0;
        $unmatched = 0;
        $rows = [];

        foreach ($leads as $lead) {
            $candidates = $this->candidateConversations($lead);
            $action = 'unmatched';
            $conversationId = null;

            if ($candidates->count() === 1) {
                $matched++;
                $conversation = $candidates->first();
                $conversationId = (int) $conversation->id;
                $action = $dryRun ? 'would link' : 'linked';

                if (! $dryRun) {
                    DB::table('crm_leads')->where('id', $lead->id)->update([
                        'whatsapp_conversation_id' => $conversationId,
                        'updated_at' => now(),
                    ]);

                    if (Schema::hasColumn('whatsapp_conversations', 'lead_id') && blank($conversation->lead_id ?? null)) {
                        DB::table('whatsapp_conversations')->where('id', $conversationId)->whereNull('lead_id')->update([
                            'lead_id' => $lead->id,
                            'updated_at' => now(),
                        ]);
                    }

                    $this->writeAudit((int) $lead->id, $conversationId, (int) $lead->assigned_agent_id);
                }
            } elseif ($candidates->count() > 1) {
                $ambiguous++;
                $action = 'ambiguous: '.$candidates->pluck('id')->implode(',');
            } else {
                $unmatched++;
            }

            $rows[] = [
                'lead_id' => $lead->id,
                'phone' => $lead->phone ?: $lead->normalized_phone,
                'assigned_agent_id' => $lead->assigned_agent_id,
                'conversation_id' => $conversationId ?: '-',
                'action' => $action,
            ];
        }

        $this->line(($dryRun ? 'Dry run' : 'Apply').' scanned '.$leads->count().' assigned lead(s).');
        $this->line('matched: '.$matched);
        $this->line('ambiguous: '.$ambiguous);
        $this->line('unmatched: '.$unmatched);
        $this->table(['lead id', 'phone', 'assigned agent', 'conversation id', 'action'], array_slice($rows, 0, 50));

        return self::SUCCESS;
    }

    private function candidateConversations(object $lead)
    {
        $phone = $this->digits((string) ($lead->normalized_phone ?: $lead->phone));
        if ($phone === '') {
            return collect();
        }

        $suffix = strlen($phone) > 10 ? substr($phone, -10) : $phone;

        return DB::table('whatsapp_conversations')
            ->where(function ($query) use ($phone, $suffix): void {
                $query->whereRaw($this->normalizedPhoneSql('phone').' = ?', [$phone]);
                if ($suffix !== $phone) {
                    $query->orWhereRaw($this->normalizedPhoneSql('phone').' like ?', ['%'.$suffix]);
                }
                if (Schema::hasColumn('whatsapp_conversations', 'wa_id')) {
                    $query->orWhereRaw($this->normalizedPhoneSql('wa_id').' = ?', [$phone]);
                }
            })
            ->orderByDesc(DB::raw('COALESCE(last_message_at, updated_at, created_at)'))
            ->limit(5)
            ->get(['id', 'phone', 'lead_id', 'assigned_to']);
    }

    private function normalizedPhoneSql(string $column): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, 'p:', ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', '')";
    }

    private function digits(string $phone): string
    {
        $phone = preg_replace('/^p\s*:/i', '', $phone);

        return preg_replace('/\D+/', '', $phone) ?: '';
    }

    private function writeAudit(int $leadId, int $conversationId, int $agentId): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        $payload = [
            'event' => 'whatsapp.assigned_lead_linked',
            'lead_id' => $leadId,
            'conversation_id' => $conversationId,
            'assigned_agent_id' => $agentId,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $columns = collect(Schema::getColumnListing('audit_logs'));
        $insert = [];
        foreach ($payload as $key => $value) {
            if ($columns->contains($key)) {
                $insert[$key] = $value;
            }
        }
        if ($columns->contains('action')) $insert['action'] = 'whatsapp.assigned_lead_linked';
        if ($columns->contains('description')) $insert['description'] = 'Linked assigned lead to WhatsApp conversation.';
        if ($columns->contains('metadata')) $insert['metadata'] = json_encode($payload);

        if ($insert !== []) {
            DB::table('audit_logs')->insert($insert);
        }
    }
}
