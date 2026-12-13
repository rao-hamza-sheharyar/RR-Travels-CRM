<?php

namespace App\Console\Commands;

use App\Services\WhatsappMessageOrdering;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WhatsappGlobalOrderAudit extends Command
{
    protected $signature = 'whatsapp:global-order-audit {--limit=20 : Number of sample conversations to show}';

    protected $description = 'Audit global WhatsApp canonical message ordering and outbound admin timezone normalization.';

    public function handle(): int
    {
        if (! Schema::hasTable('whatsapp_messages')) {
            $this->error('whatsapp_messages table is missing.');
            return self::FAILURE;
        }

        $totalConversations = DB::table('whatsapp_conversations')->count();
        $conversationsWithDiff = 0;
        $outboundAdminMismatchCount = 0;
        $messagesNeedingRepair = 0;
        $samples = [];
        $sampleLimit = max(1, (int) $this->option('limit'));

        DB::table('whatsapp_messages')
            ->select('id', 'conversation_id', 'direction', 'body', 'created_at', 'sent_at', 'whatsapp_timestamp', 'canonical_order_at', 'canonical_order_sequence')
            ->whereNotNull('conversation_id')
            ->orderBy('conversation_id')
            ->orderBy('id')
            ->chunk(1000, function ($messages) use (&$outboundAdminMismatchCount, &$messagesNeedingRepair, &$samples, $sampleLimit): void {
                foreach ($messages as $message) {
                    $expected = WhatsappMessageOrdering::expectedUtcAt($message)?->toDateTimeString();
                    $current = $message->canonical_order_at ? (string) $message->canonical_order_at : null;

                    if ($expected !== $current || (int) ($message->canonical_order_sequence ?? 0) !== (int) $message->id) {
                        $messagesNeedingRepair++;
                    }

                    if ($message->direction === 'outbound_admin' && $expected !== $current) {
                        $outboundAdminMismatchCount++;
                        if (count($samples) < $sampleLimit) {
                            $samples[] = [
                                'conversation_id' => $message->conversation_id,
                                'message_id' => $message->id,
                                'direction' => $message->direction,
                                'created_at' => $message->created_at ?: '-',
                                'sent_at' => $message->sent_at ?: '-',
                                'whatsapp_timestamp' => $message->whatsapp_timestamp ?: '-',
                                'canonical_order_at' => $current ?: '-',
                                'expected_utc_order_at' => $expected ?: '-',
                                'timezone_basis' => WhatsappMessageOrdering::timezoneBasis($message),
                                'body' => mb_substr(trim((string) $message->body), 0, 60),
                            ];
                        }
                    }
                }
            });

        DB::table('whatsapp_messages')
            ->select('conversation_id')
            ->whereNotNull('conversation_id')
            ->distinct()
            ->orderBy('conversation_id')
            ->chunk(500, function ($rows) use (&$conversationsWithDiff): void {
                foreach ($rows as $row) {
                    $createdOrder = DB::table('whatsapp_messages')
                        ->where('conversation_id', $row->conversation_id)
                        ->orderBy('created_at')
                        ->orderBy('id')
                        ->pluck('id')
                        ->all();

                    $canonicalOrder = DB::table('whatsapp_messages')
                        ->where('conversation_id', $row->conversation_id)
                        ->orderByRaw(WhatsappMessageOrdering::canonicalExpression('whatsapp_messages').' ASC')
                        ->orderByRaw('whatsapp_messages.canonical_order_sequence ASC')
                        ->orderBy('id')
                        ->pluck('id')
                        ->all();

                    if ($createdOrder !== $canonicalOrder) {
                        $conversationsWithDiff++;
                    }
                }
            });

        $this->line('total conversations: '.$totalConversations);
        $this->line('conversations with created_at order differing from canonical: '.$conversationsWithDiff);
        $this->line('outbound_admin timezone mismatch count: '.$outboundAdminMismatchCount);
        $this->line('messages needing repair: '.$messagesNeedingRepair);

        if ($samples !== []) {
            $this->table([
                'conversation_id', 'message_id', 'direction', 'created_at', 'sent_at', 'whatsapp_timestamp',
                'canonical_order_at', 'expected_utc_order_at', 'timezone_basis', 'body',
            ], $samples);
        }

        return self::SUCCESS;
    }
}
