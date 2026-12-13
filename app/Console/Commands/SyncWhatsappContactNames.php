<?php

namespace App\Console\Commands;

use App\Models\WhatsappMessage;
use App\Models\WhatsappWebhookEvent;
use App\Services\WhatsappContactNameSyncer;
use Illuminate\Console\Command;

class SyncWhatsappContactNames extends Command
{
    protected $signature = 'whatsapp:sync-contact-names {--limit=1000 : Maximum stored messages/events to scan}';
    protected $description = 'Safely sync CRM contact names from stored WhatsApp profile payloads';

    public function handle(WhatsappContactNameSyncer $syncer): int
    {
        $limit = max(1, min((int) $this->option('limit'), 10000));
        $updates = 0;
        $scannedMessages = 0;
        $scannedEvents = 0;

        WhatsappMessage::query()
            ->whereNotNull('payload')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->each(function (WhatsappMessage $message) use (&$updates, &$scannedMessages, $syncer): void {
                $scannedMessages++;

                if ($message->conversation && $syncer->syncConversation($message->conversation, $message->payload, 'meta_history')) {
                    $updates++;
                }
            });

        WhatsappWebhookEvent::query()
            ->whereNotNull('payload')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->each(function (WhatsappWebhookEvent $event) use (&$updates, &$scannedEvents, $syncer): void {
                $scannedEvents++;

                foreach ($this->contactsFromPayload($event->payload ?? []) as $contact) {
                    $phone = (string) ($contact['wa_id'] ?? $contact['phone'] ?? '');
                    if ($phone !== '') {
                        $updates += $syncer->syncByPhone($phone, $contact, 'meta_history');
                    }
                }
            });

        $this->info("Scanned {$scannedMessages} message payload(s) and {$scannedEvents} webhook event(s); updated {$updates} CRM name record(s).");

        return self::SUCCESS;
    }

    private function contactsFromPayload(array $payload): array
    {
        $contacts = [];
        $walk = function (mixed $node) use (&$walk, &$contacts): void {
            if (! is_array($node)) {
                return;
            }

            if (isset($node['wa_id']) && (isset($node['profile']) || isset($node['wa_name']) || isset($node['push_name']) || isset($node['display_name']) || isset($node['contact_name']))) {
                $contacts[] = $node;
            }

            foreach ($node as $child) {
                $walk($child);
            }
        };

        $walk($payload);

        return $contacts;
    }
}
