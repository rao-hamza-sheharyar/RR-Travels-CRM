<?php

namespace App\Console\Commands;

use App\Services\WhatsappCustomerMatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class IngestionAudit extends Command
{
    protected $signature = 'inquiries:ingestion-audit {--date=today : today or YYYY-MM-DD}';

    protected $description = 'Audit Meta Ads, Google Sheet, and WhatsApp lead ingestion health.';

    public function handle(WhatsappCustomerMatcher $matcher): int
    {
        $date = $this->dateOption();
        $csvPath = storage_path('app/imports/google-sheet-leads.csv');
        $csvMtime = is_file($csvPath) ? Carbon::createFromTimestamp(filemtime($csvPath)) : null;
        $metaLogPath = storage_path('logs/meta-ads-import.log');
        $metaLogMtime = is_file($metaLogPath) ? Carbon::createFromTimestamp(filemtime($metaLogPath)) : null;
        $lastWebhook = DB::table('whatsapp_webhook_events')->max('created_at');

        $duplicateGroups = $this->duplicatePhoneGroups($matcher);
        $linkedMetaGoogle = DB::table('crm_leads')
            ->whereIn('source', ['meta_ads', 'google_sheet', 'meta_lead_form'])
            ->whereNotNull('whatsapp_conversation_id')
            ->count();
        $unlinkedInbound = DB::table('whatsapp_messages')
            ->where('direction', 'inbound')
            ->whereNotNull('conversation_id')
            ->distinct()
            ->pluck('conversation_id')
            ->filter(fn ($id) => ! DB::table('crm_leads')->where('whatsapp_conversation_id', $id)->orWhere('id', DB::table('whatsapp_conversations')->where('id', $id)->value('lead_id'))->exists())
            ->count();

        $this->line('Date: '.$date->toDateString());
        $this->line('meta_ads leads: '.$this->sourceCount('meta_ads', $date));
        $this->line('google_sheet leads: '.$this->sourceCount('google_sheet', $date));
        $this->line('whatsapp leads: '.DB::table('crm_leads')->whereIn('source', ['whatsapp', 'whatsapp_campaign_response'])->whereDate('first_inquiry_at', $date)->count());
        $this->line('duplicate phone groups: '.count($duplicateGroups));
        $this->line('linked meta/google leads with WhatsApp conversation: '.$linkedMetaGoogle);
        $this->line('unlinked WhatsApp inbound conversations: '.$unlinkedInbound);
        $this->line('stale Google CSV file: '.(! $csvMtime || $csvMtime->lt(now()->subHours(24)) ? 'yes' : 'no'));
        $this->line('Google CSV modified at: '.($csvMtime?->toDateTimeString() ?: 'missing'));
        $this->line('last meta ads import log time: '.($metaLogMtime?->toDateTimeString() ?: 'missing'));
        $this->line('last WhatsApp webhook time: '.($lastWebhook ?: 'missing'));

        if ($duplicateGroups !== []) {
            $this->table(['phone', 'lead_count', 'sources'], collect($duplicateGroups)->map(fn ($group, $phone) => [$phone, count($group), implode(', ', collect($group)->pluck('source')->unique()->all())])->values()->take(20)->all());
        }

        return self::SUCCESS;
    }

    private function dateOption(): Carbon
    {
        $value = (string) $this->option('date');
        return strtolower($value) === 'today' ? today() : Carbon::parse($value)->startOfDay();
    }

    private function sourceCount(string $source, Carbon $date): int
    {
        return DB::table('crm_leads')->where('source', $source)->whereDate('first_inquiry_at', $date)->count();
    }

    private function duplicatePhoneGroups(WhatsappCustomerMatcher $matcher): array
    {
        return DB::table('crm_leads')
            ->whereIn('source', ['meta_ads', 'google_sheet', 'meta_lead_form', 'whatsapp', 'whatsapp_campaign_response'])
            ->get()
            ->groupBy(fn ($lead) => preg_replace('/\D+/', '', $matcher->normalize((string) ($lead->normalized_phone ?: $lead->phone))) ?: '')
            ->filter(fn ($group, $phone) => $phone !== '' && $group->count() > 1)
            ->all();
    }
}