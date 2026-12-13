<?php

namespace App\Console\Commands;

use App\Services\WhatsappCustomerMatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

class MergeWhatsappDuplicateLeads extends Command
{
    protected $signature = 'inquiries:merge-whatsapp-duplicates {--dry-run : Report duplicate WhatsApp leads without changing data} {--apply : Merge duplicate WhatsApp leads into canonical Meta/Google leads}';

    protected $description = 'Merge duplicate WhatsApp CRM leads into existing Meta Ads / Google Sheet leads by normalized phone.';

    public function handle(WhatsappCustomerMatcher $matcher): int
    {
        $apply = (bool) $this->option('apply');
        $groups = $this->duplicateGroups($matcher);
        $stats = ['duplicate_phone_groups' => count($groups), 'duplicates_found' => 0, 'merged' => 0, 'skipped' => 0];
        $rows = [];

        if ($apply) {
            $this->ensureBackupTable();
        }

        foreach ($groups as $phone => $group) {
            $canonical = collect($group)->first(fn ($lead) => in_array($lead->source, ['meta_ads', 'google_sheet', 'meta_lead_form'], true));
            $duplicates = collect($group)->filter(fn ($lead) => in_array($lead->source, ['whatsapp', 'whatsapp_campaign_response'], true));

            if (! $canonical || $duplicates->isEmpty()) {
                $stats['skipped']++;
                continue;
            }

            foreach ($duplicates as $duplicate) {
                $stats['duplicates_found']++;
                $rows[] = [
                    'phone' => $phone,
                    'canonical_id' => $canonical->id,
                    'canonical_source' => $canonical->source,
                    'duplicate_id' => $duplicate->id,
                    'duplicate_source' => $duplicate->source,
                    'conversation_id' => $duplicate->whatsapp_conversation_id ?: '-',
                ];

                if ($apply) {
                    $this->mergeLead($canonical, $duplicate);
                    $stats['merged']++;
                }
            }
        }

        $this->line($apply ? 'Mode: apply' : 'Mode: dry-run');
        foreach ($stats as $key => $value) {
            $this->line(str_replace('_', ' ', $key).': '.$value);
        }
        if ($rows !== []) {
            $this->table(['phone', 'canonical_id', 'canonical_source', 'duplicate_id', 'duplicate_source', 'conversation_id'], array_slice($rows, 0, 25));
        }

        return self::SUCCESS;
    }

    private function duplicateGroups(WhatsappCustomerMatcher $matcher): array
    {
        $leads = DB::table('crm_leads')
            ->whereIn('source', ['meta_ads', 'google_sheet', 'meta_lead_form', 'whatsapp', 'whatsapp_campaign_response'])
            ->get();

        return $leads
            ->groupBy(function ($lead) use ($matcher): string {
                $phone = (string) ($lead->normalized_phone ?: $lead->phone ?: '');
                return preg_replace('/\D+/', '', $matcher->normalize($phone)) ?: '';
            })
            ->filter(function ($group, string $phone): bool {
                if ($phone === '' || $group->count() < 2) {
                    return false;
                }

                return $group->contains(fn ($lead) => in_array($lead->source, ['meta_ads', 'google_sheet', 'meta_lead_form'], true))
                    && $group->contains(fn ($lead) => in_array($lead->source, ['whatsapp', 'whatsapp_campaign_response'], true));
            })
            ->map(fn ($group) => $group->sortBy(function ($lead): int {
                $rank = in_array($lead->source, ['meta_ads', 'google_sheet', 'meta_lead_form'], true) ? 0 : 1;
                return ($rank * 1000000) + (int) $lead->id;
            })->values()->all())
            ->all();
    }

    private function mergeLead(object $canonical, object $duplicate): void
    {
        DB::transaction(function () use ($canonical, $duplicate): void {
            DB::table('crm_leads_backup_whatsapp_duplicates')->insert([
                'backup_name' => 'merge-whatsapp-duplicates-'.now()->format('YmdHis'),
                'lead_id' => $duplicate->id,
                'payload' => json_encode($duplicate, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $updates = ['updated_at' => now()];
            foreach (['whatsapp_conversation_id', 'latest_message', 'last_message_at', 'last_customer_message_at'] as $column) {
                if (Schema::hasColumn('crm_leads', $column) && blank($canonical->{$column} ?? null) && filled($duplicate->{$column} ?? null)) {
                    $updates[$column] = $duplicate->{$column};
                }
            }
            if (blank($canonical->assigned_agent_id ?? null) && filled($duplicate->assigned_agent_id ?? null)) {
                $updates['assigned_agent_id'] = $duplicate->assigned_agent_id;
                $updates['owner'] = $duplicate->owner;
            }
            if (blank($canonical->notes ?? null) && filled($duplicate->notes ?? null)) {
                $updates['notes'] = $duplicate->notes;
            }

            DB::table('crm_leads')->where('id', $canonical->id)->update($updates);
            if ($duplicate->whatsapp_conversation_id) {
                DB::table('whatsapp_conversations')->where('id', $duplicate->whatsapp_conversation_id)->update([
                    'lead_id' => $canonical->id,
                    'updated_at' => now(),
                ]);
            }
            if (Schema::hasTable('lead_notes')) {
                DB::table('lead_notes')->where('lead_id', $duplicate->id)->update(['lead_id' => $canonical->id, 'updated_at' => now()]);
            }

            DB::table('crm_leads')->where('id', $duplicate->id)->delete();
        });
    }

    private function ensureBackupTable(): void
    {
        if (Schema::hasTable('crm_leads_backup_whatsapp_duplicates')) {
            return;
        }

        Schema::create('crm_leads_backup_whatsapp_duplicates', function (Blueprint $table): void {
            $table->id();
            $table->string('backup_name')->index();
            $table->unsignedBigInteger('lead_id')->index();
            $table->json('payload');
            $table->timestamps();
        });
    }
}