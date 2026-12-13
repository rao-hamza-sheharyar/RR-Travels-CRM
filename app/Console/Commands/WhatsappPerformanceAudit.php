<?php

namespace App\Console\Commands;

use App\Services\WhatsappMessageOrdering;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WhatsappPerformanceAudit extends Command
{
    protected $signature = 'whatsapp:performance-audit {--conversation-id= : Conversation id to audit message polling}';

    protected $description = 'Audit WhatsApp polling query health and basic endpoint data volumes';

    public function handle(): int
    {
        $conversationId = $this->option('conversation-id') ? (int) $this->option('conversation-id') : null;
        $conversationId = $conversationId ?: (int) DB::table('whatsapp_conversations')->orderByDesc('last_message_at')->value('id');

        $this->info('WhatsApp performance audit');
        $this->line('cache.default: '.config('cache.default'));
        $this->line('conversation_id_sample: '.($conversationId ?: 'none'));

        $this->line('whatsapp_conversations rows: '.$this->timeCount('whatsapp_conversations', fn () => DB::table('whatsapp_conversations')->count()));
        $this->line('whatsapp_messages rows: '.$this->timeCount('whatsapp_messages', fn () => DB::table('whatsapp_messages')->count()));

        $this->line('live_conversation_page_ms: '.$this->time(fn () => DB::table('whatsapp_conversations')
            ->select(['id', 'phone', 'customer_name', 'last_message_at', 'updated_at'])
            ->orderByDesc('last_message_at')
            ->orderByDesc('updated_at')
            ->limit(50)
            ->get()));

        if ($conversationId) {
            $messageQuery = DB::table('whatsapp_messages')
                ->where('conversation_id', $conversationId)
                ->orderByRaw(WhatsappMessageOrdering::canonicalExpression('whatsapp_messages').' ASC');
            if (Schema::hasColumn('whatsapp_messages', 'canonical_order_sequence')) {
                $messageQuery->orderByRaw('whatsapp_messages.canonical_order_sequence ASC');
            }
            $this->line('conversation_messages_ms: '.$this->time(fn () => $messageQuery
                ->orderBy('whatsapp_messages.id')
                ->limit(200)
                ->get()));
        }

        $this->table(['table', 'index'], collect([
            'whatsapp_conversations',
            'whatsapp_messages',
        ])->flatMap(fn (string $table) => $this->indexes($table))->all());

        return self::SUCCESS;
    }

    private function timeCount(string $label, callable $callback): string
    {
        $start = microtime(true);
        $count = $callback();

        return $count.' rows in '.number_format((microtime(true) - $start) * 1000, 2).' ms';
    }

    private function time(callable $callback): string
    {
        $start = microtime(true);
        $callback();

        return number_format((microtime(true) - $start) * 1000, 2).' ms';
    }

    private function indexes(string $table): array
    {
        if (! Schema::hasTable($table)) {
            return [[$table, 'missing table']];
        }

        try {
            return collect(DB::select("SHOW INDEX FROM {$table}"))
                ->groupBy('Key_name')
                ->map(fn ($rows, $name) => [$table, $name.': '.$rows->pluck('Column_name')->implode(', ')])
                ->values()
                ->all();
        } catch (\Throwable $exception) {
            return [[$table, 'index listing unavailable: '.$exception->getMessage()]];
        }
    }
}
