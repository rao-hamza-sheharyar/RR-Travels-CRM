<?php

namespace App\Console\Commands;

use App\Models\WhatsappConversation;
use App\Services\WhatsappReadStateService;
use Illuminate\Console\Command;

class RepairWhatsappReadStates extends Command
{
    protected $signature = 'whatsapp:repair-read-states {--dry-run}';

    protected $description = 'Repair WhatsApp unread counts and mark imported history-only conversations read';

    public function handle(WhatsappReadStateService $readStates): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $before = $readStates->dashboardStats(5);
        $stats = [
            'conversations_scanned' => 0,
            'unread_counts_fixed' => 0,
            'imported_history_marked_read' => 0,
            'sample_fixed_conversation_ids' => [],
        ];

        WhatsappConversation::query()
            ->orderBy('id')
            ->chunkById(500, function ($conversations) use ($readStates, $dryRun, &$stats): void {
                foreach ($conversations as $conversation) {
                    $stats['conversations_scanned']++;
                    $result = $readStates->repairConversation($conversation, $dryRun);
                    if ($result['changed']) {
                        $stats['unread_counts_fixed']++;
                        if (count($stats['sample_fixed_conversation_ids']) < 10) {
                            $stats['sample_fixed_conversation_ids'][] = $conversation->id;
                        }
                    }
                    if ($result['history_only']) {
                        $stats['imported_history_marked_read']++;
                    }
                }
            });

        $after = $dryRun ? $before : $readStates->dashboardStats(5);

        $this->line('dry_run: '.($dryRun ? 'yes' : 'no'));
        $this->line('conversations_scanned: '.$stats['conversations_scanned']);
        $this->line('unread_counts_fixed: '.$stats['unread_counts_fixed']);
        $this->line('imported_history_marked_read: '.$stats['imported_history_marked_read']);
        $this->line('dashboard_pending_before: '.$before['pending_chats']);
        $this->line('dashboard_pending_after: '.$after['pending_chats']);
        $this->line('sample_fixed_conversation_ids: '.implode(',', $stats['sample_fixed_conversation_ids']));

        return self::SUCCESS;
    }
}
