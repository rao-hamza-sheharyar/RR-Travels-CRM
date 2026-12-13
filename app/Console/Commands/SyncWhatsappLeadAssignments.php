<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncWhatsappLeadAssignments extends Command
{
    protected $signature = 'whatsapp:sync-lead-assignments {--dry-run : Report changes without updating records} {--limit=1000 : Maximum conversations to scan}';
    protected $description = 'Safely link WhatsApp conversations to CRM leads by normalized phone and sync lead assignment';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = max(1, min((int) $this->option('limit'), 10000));
        $scanned = 0;
        $linked = 0;
        $synced = 0;

        DB::table('whatsapp_conversations')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (object $conversation) use ($dryRun, &$scanned, &$linked, &$synced): void {
                $scanned++;
                $lead = $this->leadForConversation($conversation);
                if (! $lead) {
                    return;
                }

                $updates = ['updated_at' => now()];
                if (! $conversation->lead_id) {
                    $updates['lead_id'] = $lead->id;
                    $linked++;
                }
                if ((int) ($conversation->assigned_to ?? 0) !== (int) ($lead->assigned_agent_id ?? 0)) {
                    $updates['assigned_to'] = $lead->assigned_agent_id;
                    $synced++;
                }

                if (count($updates) === 1) {
                    return;
                }

                $this->line(sprintf(
                    '%s conversation #%d phone %s -> lead #%d (%s), assigned_to %s',
                    $dryRun ? 'Would sync' : 'Syncing',
                    $conversation->id,
                    $conversation->phone,
                    $lead->id,
                    $lead->name,
                    $lead->assigned_agent_id ?: 'NULL'
                ));

                if (! $dryRun) {
                    DB::table('whatsapp_conversations')->where('id', $conversation->id)->update($updates);
                    if (! $lead->whatsapp_conversation_id) {
                        DB::table('crm_leads')->where('id', $lead->id)->update([
                            'whatsapp_conversation_id' => $conversation->id,
                            'updated_at' => now(),
                        ]);
                    }
                }
            });

        $this->info("Scanned {$scanned} WhatsApp conversation(s); ".($dryRun ? 'would link' : 'linked')." {$linked}; ".($dryRun ? 'would sync' : 'synced')." {$synced} assignment(s).");

        return self::SUCCESS;
    }

    private function leadForConversation(object $conversation): ?object
    {
        if ($conversation->lead_id) {
            return DB::table('crm_leads')->where('id', $conversation->lead_id)->first();
        }

        $phone = preg_replace('/\D+/', '', (string) $conversation->phone) ?: '';
        if ($phone === '') {
            return null;
        }

        return DB::table('crm_leads')
            ->where(function ($query) use ($phone): void {
                $query->where('normalized_phone', $phone)
                    ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '') = ?", [$phone]);
            })
            ->latest('id')
            ->first();
    }
}
