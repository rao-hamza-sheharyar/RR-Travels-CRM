<?php

namespace App\Http\Controllers;

use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TeamPerformanceController extends Controller
{
    public function index(): JsonResponse
    {
        $agents = DB::table('users')
            ->whereIn('role', RbacService::roles())
            ->where('email', 'not like', '%@rrtravels.local')
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', 'Active'))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role', 'status']);

        $rows = $agents->map(function ($agent) {
            $leadQuery = DB::table('crm_leads')->where('owner', $agent->name);
            $leadNames = (clone $leadQuery)->pluck('name')->filter()->unique()->values();
            $convertedStages = ['Ticket Issued', 'Completed'];

            $bookings = $leadNames->isNotEmpty()
                ? DB::table('bookings')->whereIn('customer_name', $leadNames)->get()
                : collect();

            $revenue = $this->agentRevenue((int) $agent->id, $agent->name, $leadNames);

            return [
                'agent_id' => $agent->id,
                'agent' => $agent->name,
                'role' => $agent->role,
                'status' => $agent->status,
                'leads_handled' => (clone $leadQuery)->count(),
                'quotes_sent' => (clone $leadQuery)->whereIn('stage', ['Quoted', 'Negotiation', 'Payment Pending', 'Ticket Issued', 'Completed'])->count(),
                'bookings_converted' => $bookings->filter(fn ($booking) => in_array($booking->status, ['Confirmed', 'Ticketed', 'Completed'], true))->count()
                    + (clone $leadQuery)->whereIn('stage', $convertedStages)->count(),
                'revenue_generated' => (int) $revenue,
                'response_time_minutes' => $this->averageResponseTimeMinutes((int) $agent->id),
            ];
        });

        return response()->json([
            'rows' => $rows,
            'totals' => [
                'leads_handled' => $rows->sum('leads_handled'),
                'quotes_sent' => $rows->sum('quotes_sent'),
                'bookings_converted' => $rows->sum('bookings_converted'),
                'revenue_generated' => $rows->sum('revenue_generated'),
            ],
        ]);
    }

    private function averageResponseTimeMinutes(int $agentId): ?int
    {
        $conversationIds = DB::table('whatsapp_conversations')
            ->where('assigned_to', $agentId)
            ->pluck('id');

        if ($conversationIds->isEmpty()) {
            return null;
        }

        $minutes = [];

        $messagesByConversation = DB::table('whatsapp_messages')
            ->whereIn('conversation_id', $conversationIds)
            ->orderBy('conversation_id')
            ->orderBy('created_at')
            ->get(['conversation_id', 'direction', 'created_at'])
            ->groupBy('conversation_id');

        foreach ($messagesByConversation as $messages) {
            foreach ($messages->values() as $index => $message) {
                if ($message->direction !== 'inbound') {
                    continue;
                }

                $reply = $messages->slice($index + 1)->first(fn ($reply) => str_starts_with((string) $reply->direction, 'outbound'));

                if ($reply) {
                    $minutes[] = max(0, Carbon::parse($message->created_at)->diffInMinutes(Carbon::parse($reply->created_at), false));
                }
            }
        }

        return count($minutes) > 0 ? (int) round(array_sum($minutes) / count($minutes)) : null;
    }

    private function agentRevenue(int $agentId, string $agentName, $leadNames): int
    {
        if (! Schema::hasColumn('payments', 'agent_id') && ! Schema::hasColumn('payments', 'agent_name') && $leadNames->isEmpty()) {
            return 0;
        }

        $query = DB::table('payments')->where('status', 'Paid');

        $query->where(function ($nested) use ($agentId, $agentName, $leadNames): void {
            if (Schema::hasColumn('payments', 'agent_id')) {
                $nested->where('agent_id', $agentId);
            }

            if (Schema::hasColumn('payments', 'agent_name')) {
                Schema::hasColumn('payments', 'agent_id')
                    ? $nested->orWhere('agent_name', $agentName)
                    : $nested->where('agent_name', $agentName);
            }

            if ($leadNames->isNotEmpty()) {
                (Schema::hasColumn('payments', 'agent_id') || Schema::hasColumn('payments', 'agent_name'))
                    ? $nested->orWhereIn('customer_name', $leadNames)
                    : $nested->whereIn('customer_name', $leadNames);
            }
        });

        return (int) $query->sum('amount');
    }
}
