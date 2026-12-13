<?php

namespace App\Console\Commands;

use App\Models\WhatsappConversation;
use App\Services\WhatsappInquiryLeadSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AssignWhatsappFromAgentSignature extends Command
{
    protected $signature = 'whatsapp:assign-from-agent-signature {--dry-run : Report changes without updating records} {--apply : Apply assignment sync} {--limit=1000 : Maximum conversations to scan}';

    protected $description = 'Assign unassigned WhatsApp conversations/leads from CRM sender or Business App agent signatures.';

    public function handle(WhatsappInquiryLeadSyncService $sync): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run') || ! $apply;
        $limit = max(1, min((int) $this->option('limit'), 10000));

        $conversations = WhatsappConversation::query()
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('whatsapp_messages')
                    ->whereColumn('whatsapp_messages.conversation_id', 'whatsapp_conversations.id')
                    ->whereIn('whatsapp_messages.direction', ['outbound_admin', 'outbound_app']);
            })
            ->where(function ($query): void {
                $query->whereNull('assigned_to')->orWhere('assigned_to', 0);
            })
            ->orderByDesc('updated_at')
            ->limit($limit)
            ->get();

        $rows = [];
        $assigned = 0;
        $skipped = 0;
        $errors = 0;

        foreach ($conversations as $conversation) {
            $preview = $sync->assignmentPreview($conversation);
            $actionNeeded = ! empty($preview['action_needed']);

            if ($actionNeeded && $apply) {
                $result = $sync->syncConversation($conversation);
                if (! empty($result['error'])) {
                    $errors++;
                } elseif (! empty($result['assignment_synced'])) {
                    $assigned++;
                } else {
                    $skipped++;
                }
            } elseif ($actionNeeded) {
                $assigned++;
            } else {
                $skipped++;
            }

            if ($actionNeeded || count($rows) < 15) {
                $rows[] = [
                    'conversation_id' => $conversation->id,
                    'phone' => $conversation->phone,
                    'detected_agent' => $preview['detected_agent_name'] ?? '-',
                    'lead_id' => $preview['lead_id'] ?? '-',
                    'action' => $actionNeeded ? ($apply ? 'assigned' : 'would assign') : 'skip',
                    'reason' => $preview['reason'] ?? '-',
                ];
            }
        }

        $this->info(($dryRun ? 'Dry run' : 'Apply').' scanned '.$conversations->count().' conversation(s).');
        $this->info(($dryRun ? 'Would assign' : 'Assigned').': '.$assigned);
        $this->info('Skipped: '.$skipped);
        $this->info('Errors: '.$errors);
        $this->table(['conversation id', 'phone', 'detected agent', 'lead id', 'action', 'reason'], $rows);

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }
}
