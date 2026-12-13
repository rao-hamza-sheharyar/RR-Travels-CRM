<?php

namespace App\Console\Commands;

use App\Services\WhatsappMessageOrdering;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RepairWhatsappMessageOrder extends Command
{
    protected $signature = 'whatsapp:repair-message-order {--dry-run : Show changes without updating rows} {--apply : Apply canonical order values} {--conversation-id= : Limit to one conversation}';

    protected $description = 'Recalculate canonical WhatsApp message ordering values safely and idempotently.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run') || ! $apply;
        $conversationId = (int) $this->option('conversation-id');

        $stats = [
            'messages_scanned' => 0,
            'would_update' => 0,
            'updated' => 0,
            'unchanged' => 0,
        ];
        $samples = [];

        $query = DB::table('whatsapp_messages')->orderBy('id');
        if ($conversationId > 0) {
            $query->where('conversation_id', $conversationId);
        }

        $query->chunkById(500, function ($messages) use ($apply, &$stats, &$samples): void {
            foreach ($messages as $message) {
                $stats['messages_scanned']++;
                $canonicalAt = WhatsappMessageOrdering::calculatedAt($message)?->toDateTimeString();
                $sequence = (int) ($message->id ?? 0);
                $basis = WhatsappMessageOrdering::calculatedBasis($message);
                $timezoneBasis = WhatsappMessageOrdering::timezoneBasis($message);
                $currentAt = $message->canonical_order_at ? (string) $message->canonical_order_at : null;
                $currentSequence = $message->canonical_order_sequence !== null ? (int) $message->canonical_order_sequence : null;
                $changed = $currentAt !== $canonicalAt || $currentSequence !== $sequence;

                if (! $changed) {
                    $stats['unchanged']++;
                    continue;
                }

                $stats['would_update']++;
                if (count($samples) < 20) {
                    $samples[] = [
                        'id' => $message->id,
                        'conversation_id' => $message->conversation_id,
                        'direction' => $message->direction,
                        'basis' => $basis,
                        'timezone_basis' => $timezoneBasis,
                        'before' => $currentAt ?: '-',
                        'after' => $canonicalAt ?: '-',
                        'body' => mb_substr(trim((string) $message->body), 0, 70),
                    ];
                }

                if ($apply) {
                    DB::table('whatsapp_messages')->where('id', $message->id)->update([
                        'canonical_order_at' => $canonicalAt,
                        'canonical_order_sequence' => $sequence,
                    ]);
                    $stats['updated']++;
                }
            }
        });

        $this->line($dryRun ? 'Mode: dry-run' : 'Mode: apply');
        if ($conversationId > 0) {
            $this->line('conversation_id: '.$conversationId);
        }
        foreach ($stats as $key => $value) {
            $this->line(str_replace('_', ' ', $key).': '.$value);
        }
        if ($samples !== []) {
            $this->table(['id', 'conversation_id', 'direction', 'basis', 'timezone_basis', 'before', 'after', 'body'], $samples);
        }

        return self::SUCCESS;
    }
}