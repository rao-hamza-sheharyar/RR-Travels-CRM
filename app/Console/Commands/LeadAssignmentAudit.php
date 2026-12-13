<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LeadAssignmentAudit extends Command
{
    protected $signature = 'leads:assignment-audit {--conversation-id=} {--date=}';
    protected $description = 'Audit lead/conversation assignment consistency and suspicious non-agent assignments.';

    public function handle(): int
    {
        $conversationId = $this->option('conversation-id') ? (int) $this->option('conversation-id') : null;
        $date = (string) ($this->option('date') ?: '');
        $date = $date === 'today' ? now()->toDateString() : $date;

        $query = DB::table('crm_leads')
            ->leftJoin('users as assigned', 'assigned.id', '=', 'crm_leads.assigned_agent_id')
            ->leftJoin('whatsapp_conversations', 'whatsapp_conversations.id', '=', 'crm_leads.whatsapp_conversation_id');

        if ($conversationId) {
            $query->where('crm_leads.whatsapp_conversation_id', $conversationId);
        }
        if ($date !== '') {
            $query->whereDate(DB::raw('COALESCE(crm_leads.lead_received_at, crm_leads.first_inquiry_at, crm_leads.created_at)'), $date);
        }

        $rows = $query
            ->select(
                'crm_leads.id',
                'crm_leads.whatsapp_conversation_id',
                'crm_leads.assigned_agent_id',
                'assigned.name as assigned_name',
                'assigned.role as assigned_role',
                'whatsapp_conversations.assigned_to',
                'crm_leads.last_agent_message_at',
                'crm_leads.last_customer_message_at'
            )
            ->orderByDesc('crm_leads.id')
            ->limit(50)
            ->get();

        $suspicious = $rows->filter(fn ($row) => $row->assigned_agent_id && $row->assigned_role !== 'Agent');
        $mismatch = $rows->filter(fn ($row) => $row->assigned_agent_id && $row->assigned_to && (int) $row->assigned_agent_id !== (int) $row->assigned_to);

        $this->info('date: '.($date ?: 'all'));
        $this->info('rows_checked_sample: '.$rows->count());
        $this->info('non_agent_assignments_sample: '.$suspicious->count());
        $this->info('lead_conversation_assignment_mismatch_sample: '.$mismatch->count());

        if ($rows->isNotEmpty()) {
            $this->table(
                ['lead_id', 'conversation_id', 'assigned_agent_id', 'assigned_name', 'assigned_role', 'conversation_assigned_to', 'last_agent', 'last_customer'],
                $rows->map(fn ($row) => [
                    $row->id,
                    $row->whatsapp_conversation_id ?: '-',
                    $row->assigned_agent_id ?: '-',
                    $row->assigned_name ?: '-',
                    $row->assigned_role ?: '-',
                    $row->assigned_to ?: '-',
                    $row->last_agent_message_at ?: '-',
                    $row->last_customer_message_at ?: '-',
                ])->all()
            );
        }

        return self::SUCCESS;
    }
}
