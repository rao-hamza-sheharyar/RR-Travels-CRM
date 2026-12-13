<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AgentKpiService
{
    public function summary(?int $agentId = null): array
    {
        $activities = DB::table('lead_communication_activities')
            ->when($agentId, fn ($query) => $query->where('agent_id', $agentId));

        $sent = (clone $activities)->where('direction', 'outbound')->count();
        $successful = (clone $activities)->whereIn('status', ['sent', 'delivered', 'read', 'queued', 'simulated'])->count();
        $byChannel = (clone $activities)
            ->selectRaw('channel, COUNT(*) as total')
            ->groupBy('channel')
            ->pluck('total', 'channel');

        $firstActivityAt = (clone $activities)->min('occurred_at');
        $lastActivityAt = (clone $activities)->max('occurred_at');
        $firstResponseMinutes = null;

        if ($agentId) {
            $firstResponse = DB::table('crm_leads')
                ->join(DB::raw('(select lead_id, min(occurred_at) as first_activity_at from lead_communication_activities group by lead_id) as firsts'), 'firsts.lead_id', '=', 'crm_leads.id')
                ->where('crm_leads.assigned_agent_id', $agentId)
                ->orderBy('firsts.first_activity_at')
                ->first([
                    DB::raw('COALESCE(crm_leads.first_inquiry_at, crm_leads.created_at) as received_at'),
                    'firsts.first_activity_at',
                ]);

            if ($firstResponse?->received_at && $firstResponse?->first_activity_at) {
                $firstResponseMinutes = Carbon::parse($firstResponse->received_at)->diffInMinutes(Carbon::parse($firstResponse->first_activity_at), false);
            }
        }

        return [
            'agent_id' => $agentId,
            'total_activities' => (clone $activities)->count(),
            'outbound_activities' => $sent,
            'successful_contacts' => $successful,
            'conversion_rate' => $sent > 0 ? round(($successful / $sent) * 100, 1) : 0,
            'whatsapp_sent' => (int) ($byChannel['whatsapp'] ?? 0),
            'sms_sent' => (int) ($byChannel['sms'] ?? 0),
            'calls_attempted' => (int) ($byChannel['call'] ?? 0),
            'emails_sent' => (int) ($byChannel['email'] ?? 0),
            'first_activity_at' => $firstActivityAt,
            'last_activity_at' => $lastActivityAt,
            'first_response_time_minutes' => $firstResponseMinutes,
        ];
    }
}
