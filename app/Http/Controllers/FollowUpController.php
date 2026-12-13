<?php

namespace App\Http\Controllers;

use App\Models\RealtimeNotification;
use App\Services\AuditLogger;
use App\Services\SocketIoBroadcaster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FollowUpController extends Controller
{
    public function __construct(private AuditLogger $audit, private SocketIoBroadcaster $broadcaster) {}

    public function store(Request $request, int $customerId): JsonResponse
    {
        $customer = DB::table('crm_customers')->find($customerId);

        abort_if(! $customer, 404, 'Customer not found.');

        $data = $request->validate([
            'type' => ['required', Rule::in(['call_tomorrow', 'visa_documents', 'payment_follow_up', 'ticket_confirmation'])],
        ]);

        $template = $this->template($data['type'], (string) $customer->name);
        $id = DB::table('crm_tasks')->insertGetId([
            'title' => $template['title'],
            'related_to' => $customer->name,
            'assignee' => $request->user()?->name,
            'due_date' => $template['due_date'],
            'priority' => $template['priority'],
            'status' => 'Open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $task = (array) DB::table('crm_tasks')->find($id);
        $notification = RealtimeNotification::create([
            'user_id' => $request->user()?->id,
            'type' => 'system',
            'title' => 'Follow-up reminder created',
            'body' => $task['title'],
            'link' => 'tasks',
        ]);

        $this->audit->log($request, 'follow_up.created', 'crm_tasks', $id, null, $task);
        $this->broadcaster->broadcast('notification', $notification->toArray(), 'user:'.$request->user()?->id);

        return response()->json($task, 201);
    }

    private function template(string $type, string $customerName): array
    {
        return match ($type) {
            'call_tomorrow' => [
                'title' => "Call {$customerName} tomorrow",
                'due_date' => now()->addDay()->toDateString(),
                'priority' => 'High',
            ],
            'visa_documents' => [
                'title' => "Send visa documents to {$customerName}",
                'due_date' => now()->addDay()->toDateString(),
                'priority' => 'High',
            ],
            'payment_follow_up' => [
                'title' => "Payment follow-up for {$customerName}",
                'due_date' => now()->addDay()->toDateString(),
                'priority' => 'High',
            ],
            'ticket_confirmation' => [
                'title' => "Confirm ticket with {$customerName}",
                'due_date' => now()->addDay()->toDateString(),
                'priority' => 'Medium',
            ],
        };
    }
}
