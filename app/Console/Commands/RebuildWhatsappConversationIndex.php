<?php

namespace App\Console\Commands;

use App\Services\WhatsappConversationIndexRebuilder;
use Illuminate\Console\Command;

class RebuildWhatsappConversationIndex extends Command
{
    protected $signature = 'whatsapp:rebuild-conversation-index {--from-conversation-id=}';

    protected $description = 'Rebuild WhatsApp conversation latest-message index fields from stored messages';

    public function handle(WhatsappConversationIndexRebuilder $rebuilder): int
    {
        $fromConversationId = filled($this->option('from-conversation-id'))
            ? max(1, (int) $this->option('from-conversation-id'))
            : null;

        $stats = $rebuilder->rebuild($fromConversationId);

        foreach ($stats as $label => $value) {
            $this->line($label.': '.$value);
        }

        return self::SUCCESS;
    }
}
