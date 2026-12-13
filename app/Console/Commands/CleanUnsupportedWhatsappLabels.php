<?php

namespace App\Console\Commands;

use App\Models\WhatsappMessage;
use App\Services\WhatsappMessageTextResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CleanUnsupportedWhatsappLabels extends Command
{
    protected $signature = 'whatsapp:clean-unsupported-labels {--dry-run : Show changes without updating data}';

    protected $description = 'Replace raw unsupported WhatsApp labels with professional Meta-aware labels';

    public function handle(WhatsappMessageTextResolver $resolver): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $messages = WhatsappMessage::query()
            ->whereRaw('LOWER(TRIM(body)) = ?', ['[unsupported]'])
            ->orderBy('id')
            ->get();
        $scanned = $messages->count();
        $labelsCleaned = 0;
        $skipped = 0;
        $leadUpdates = 0;

        $this->line('Raw [unsupported] WhatsApp rows found: '.$scanned);

        foreach ($messages as $message) {
            $resolved = $resolver->forModel($message);
            if ($resolved === '[unsupported]' || trim($resolved) === '') {
                $skipped++;
                continue;
            }

            $this->line("#{$message->id} {$message->customer_number}: {$resolved}");
            $labelsCleaned++;
            if ($dryRun) {
                continue;
            }

            $message->update(['body' => $resolved]);

            $conversation = DB::table('whatsapp_conversations')->where('id', $message->conversation_id)->first();
            $leadQuery = DB::table('crm_leads')->whereRaw('LOWER(TRIM(latest_message)) = ?', ['[unsupported]']);
            if ($conversation?->lead_id) {
                $leadQuery->where('id', $conversation->lead_id);
            } else {
                $leadQuery->where('whatsapp_conversation_id', $message->conversation_id);
            }

            $updated = $leadQuery->update([
                'latest_message' => $resolved,
                'updated_at' => now(),
            ]);
            $leadUpdates += $updated;
        }

        if ($dryRun) {
            $this->warn('Dry run: no data changed.');
        } else {
            $this->info("Cleaned {$labelsCleaned} message(s) and {$leadUpdates} related lead(s).");
        }
        $this->line("scanned: {$scanned}");
        $this->line('duplicate unsupported removed: 0');
        $this->line('reactions repaired: 0');
        $this->line("labels cleaned: {$labelsCleaned}");
        $this->line("skipped: {$skipped}");

        return self::SUCCESS;
    }
}
