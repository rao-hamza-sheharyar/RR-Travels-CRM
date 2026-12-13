<?php

namespace App\Console\Commands;

use App\Services\WhatsappCustomerMatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LeadPhoneAudit extends Command
{
    protected $signature = 'inquiries:lead-phone-audit {--phone=}';

    protected $description = 'Show all CRM leads matching a normalized phone number and whether duplicate merge is needed.';

    public function handle(WhatsappCustomerMatcher $matcher): int
    {
        $phone = trim((string) $this->option('phone'));
        if ($phone === '') {
            $this->error('Provide --phone=+447729580061');
            return self::FAILURE;
        }

        $normalized = preg_replace('/\D+/', '', $matcher->normalize($phone)) ?: '';
        $suffix = substr($normalized, -8);
        $leads = DB::table('crm_leads')
            ->leftJoin('users', 'users.id', '=', 'crm_leads.assigned_agent_id')
            ->where(function ($query) use ($normalized, $suffix): void {
                $query->where('crm_leads.normalized_phone', $normalized)
                    ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(crm_leads.phone, 'p:', ''), 'P:', ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '') = ?", [$normalized]);
                if ($suffix !== '') {
                    $query->orWhere('crm_leads.phone', 'like', '%'.$suffix)
                        ->orWhere('crm_leads.normalized_phone', 'like', '%'.$suffix);
                }
            })
            ->orderByRaw("CASE WHEN crm_leads.source IN ('meta_ads','google_sheet','meta_lead_form') THEN 0 WHEN crm_leads.source IN ('whatsapp','whatsapp_campaign_response') THEN 1 ELSE 2 END")
            ->orderBy('crm_leads.id')
            ->get([
                'crm_leads.id', 'crm_leads.name', 'crm_leads.phone', 'crm_leads.normalized_phone', 'crm_leads.source', 'crm_leads.source_record_id',
                'crm_leads.whatsapp_conversation_id', 'crm_leads.first_inquiry_at', 'crm_leads.created_at', 'crm_leads.assigned_agent_id', 'users.name as assigned_agent_name',
            ]);

        $hasCanonical = $leads->contains(fn ($lead) => in_array($lead->source, ['meta_ads', 'google_sheet', 'meta_lead_form'], true));
        $hasWhatsapp = $leads->contains(fn ($lead) => in_array($lead->source, ['whatsapp', 'whatsapp_campaign_response'], true));

        $this->line('Input phone: '.$phone);
        $this->line('Normalized phone: '.$normalized);
        $this->line('Matching leads: '.$leads->count());
        $this->line('Duplicate merge needed: '.($hasCanonical && $hasWhatsapp ? 'yes' : 'no'));

        $this->table(
            ['id', 'name', 'phone', 'normalized_phone', 'source', 'source_record_id', 'conversation', 'first_inquiry_at', 'created_at', 'assigned'],
            $leads->map(fn ($lead) => [
                $lead->id,
                $lead->name,
                $lead->phone,
                $lead->normalized_phone,
                $lead->source,
                $lead->source_record_id,
                $lead->whatsapp_conversation_id ?: '-',
                $lead->first_inquiry_at ?: '-',
                $lead->created_at ?: '-',
                $lead->assigned_agent_name ?: ($lead->assigned_agent_id ?: '-'),
            ])->all()
        );

        return self::SUCCESS;
    }
}