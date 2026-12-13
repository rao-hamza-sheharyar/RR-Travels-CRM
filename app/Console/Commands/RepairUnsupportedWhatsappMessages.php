<?php

namespace App\Console\Commands;

use App\Models\WhatsappMessage;
use App\Models\WhatsappMessageReaction;
use App\Services\WhatsappMessageTextResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RepairUnsupportedWhatsappMessages extends Command
{
    protected $signature = 'whatsapp:repair-unsupported {--dry-run : Show repairs without changing data}';

    protected $description = 'Repair unsupported WhatsApp message text from stored Meta/Dualhook payloads';

    public function handle(WhatsappMessageTextResolver $resolver): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $candidates = WhatsappMessage::query()
            ->where(function ($query): void {
                $query->whereNull('body')
                    ->orWhere('body', '')
                    ->orWhereRaw('LOWER(TRIM(body)) IN (?, ?)', ['[unsupported]', '[message]']);
            })
            ->orderBy('id')
            ->get();
        $scanned = $candidates->count();
        $duplicateUnsupportedRemoved = 0;
        $reactionsRepaired = 0;
        $labelsCleaned = 0;
        $skipped = 0;
        $leadUpdates = 0;

        $this->line('Unsupported/empty WhatsApp rows found: '.$scanned);

        foreach ($candidates as $message) {
            $payload = is_array($message->payload) ? $message->payload : [];
            $payloadMessage = (array) data_get($payload, 'message', []);
            if (($payloadMessage['type'] ?? null) === 'reaction') {
                $emoji = trim((string) data_get($payloadMessage, 'reaction.emoji', ''));
                $targetMessageId = trim((string) data_get($payloadMessage, 'reaction.message_id', ''));
                $target = $targetMessageId !== ''
                    ? WhatsappMessage::query()->where('whatsapp_message_id', $targetMessageId)->first()
                    : null;

                if ($emoji === '') {
                    $skipped++;
                    continue;
                }

                $reactionsRepaired++;
                $this->line("#{$message->id} reaction repaired: {$emoji}");
                if ($dryRun) {
                    continue;
                }

                if ($target && Schema::hasTable('whatsapp_message_reactions')) {
                    WhatsappMessageReaction::updateOrCreate([
                        'conversation_id' => $message->conversation_id,
                        'target_whatsapp_message_id' => $targetMessageId,
                        'customer_number' => $message->customer_number,
                        'emoji' => $emoji,
                    ], [
                        'message_id' => $target->id,
                        'payload' => $payload,
                    ]);
                    $message->delete();
                    $duplicateUnsupportedRemoved++;
                } else {
                    $message->update([
                        'message_type' => 'reaction',
                        'direction' => 'system',
                        'body' => 'Customer reacted '.$emoji,
                    ]);
                }

                continue;
            }

            if ($this->hasSiblingValidMessage($message, $resolver)) {
                $duplicateUnsupportedRemoved++;
                $this->line("#{$message->id} duplicate unsupported removed");
                if (! $dryRun) {
                    $message->delete();
                }
                continue;
            }

            $resolved = $resolver->forModel($message);
            if ($resolver->isPlaceholder($resolved)) {
                $skipped++;
                continue;
            }

            $labelsCleaned++;
            $this->line("#{$message->id} {$message->customer_number}: {$resolved}");
            if ($dryRun) {
                continue;
            }

            $message->update(['body' => $resolved]);
            $conversation = DB::table('whatsapp_conversations')->where('id', $message->conversation_id)->first();
            if (! $conversation?->lead_id) {
                continue;
            }

            $latestInboundId = DB::table('whatsapp_messages')
                ->where('conversation_id', $message->conversation_id)
                ->where('direction', 'inbound')
                ->orderByRaw('COALESCE(whatsapp_timestamp, sent_at, created_at) DESC')
                ->orderByDesc('id')
                ->value('id');
            $lead = DB::table('crm_leads')->where('id', $conversation->lead_id)->first();
            $leadTextNeedsRepair = $lead && $resolver->isPlaceholder($lead->latest_message ?? null);

            if ($lead && ($leadTextNeedsRepair || (int) $latestInboundId === (int) $message->id)) {
                DB::table('crm_leads')->where('id', $lead->id)->update([
                    'latest_message' => $resolved,
                    'last_message_at' => $message->whatsapp_timestamp ?? $message->sent_at ?? $message->created_at,
                    'updated_at' => now(),
                ]);
                $leadUpdates++;
            }
        }

        if ($dryRun) {
            $this->warn('Dry run: no data changed.');
        } else {
            $this->info("Updated {$leadUpdates} related lead(s).");
        }
        $this->line("scanned: {$scanned}");
        $this->line("duplicate unsupported removed: {$duplicateUnsupportedRemoved}");
        $this->line("reactions repaired: {$reactionsRepaired}");
        $this->line("labels cleaned: {$labelsCleaned}");
        $this->line("skipped: {$skipped}");

        return self::SUCCESS;
    }

    private function hasSiblingValidMessage(WhatsappMessage $message, WhatsappMessageTextResolver $resolver): bool
    {
        $timestamp = $message->whatsapp_timestamp ?? $message->sent_at ?? $message->created_at;
        if (! $timestamp) {
            return false;
        }
        $timestamp = $timestamp instanceof Carbon ? $timestamp : Carbon::parse($timestamp);

        return WhatsappMessage::query()
            ->where('conversation_id', $message->conversation_id)
            ->where('id', '!=', $message->id)
            ->where('direction', $message->direction)
            ->whereBetween('created_at', [$timestamp->copy()->subMinutes(2), $timestamp->copy()->addMinutes(2)])
            ->get()
            ->contains(fn (WhatsappMessage $candidate): bool => ! $resolver->isPlaceholder($resolver->forModel($candidate)));
    }
}
