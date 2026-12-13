<?php

namespace App\Http\Controllers;

use App\Services\StripePaymentLinkReconciliationService;
use App\Services\StripePaymentLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentLinkRequestController extends Controller
{
    private const STATUSES = ['pending', 'approved', 'link_generated', 'sent_to_agent', 'paid', 'failed', 'expired', 'cancelled', 'voided', 'rejected'];

    public function __construct(private readonly StripePaymentLinkService $stripe, private readonly StripePaymentLinkReconciliationService $reconciliation) {}

    public function index(Request $request): JsonResponse
    {
        $this->ensureAvailable();
        $finance = $this->canManage($request->user());
        $status = strtolower(trim((string) $request->query('status', 'all')));
        $query = $this->baseQuery();

        if (! $finance) {
            $query->where('payment_link_requests.agent_id', $request->user()->id);
        }
        $this->applyFilters($query, $request, $status);

        $rows = $query->orderByDesc('payment_link_requests.created_at')->limit(300)->get()
            ->map(fn (object $row): array => $this->serialize($row, $finance))->values();

        return response()->json([
            'data' => $rows,
            'can_manage' => $finance,
            'stripe_configured' => filled(config('services.stripe.secret_key')),
            'summary' => $finance ? $this->summary($request) : null,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->ensureAvailable();
        abort_unless($this->canManage($request->user()), 403, 'Finance access required.');
        $status = strtolower(trim((string) $request->query('status', 'all')));
        $query = $this->baseQuery();
        $this->applyFilters($query, $request, $status);
        $rows = $query->orderByDesc('payment_link_requests.created_at')->get();
        $filename = 'payment-link-requests-'.now('Asia/Karachi')->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['request_no','booking_no','agent','customer','amount','currency','gross_amount','stripe_fee','net_amount','status','session_id','payment_intent_id','paid_at','expires_at','failure_reason','created_at']);
            foreach ($rows as $row) {
                fputcsv($handle, [
                    $row->request_no,
                    $row->booking_no,
                    $row->agent_name,
                    $row->customer_name,
                    $row->amount,
                    strtoupper((string) $row->currency),
                    $row->gross_amount,
                    $row->stripe_fee,
                    $row->net_amount,
                    $row->status,
                    $row->stripe_checkout_session_id,
                    $row->stripe_payment_intent_id,
                    $row->paid_at,
                    $row->expires_at,
                    $row->failure_reason,
                    $row->created_at,
                ]);
            }
            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureAvailable();

        // PRIVILEGED_PAYMENT_LINK_AUTO_APPROVAL_V1
        // PRIVILEGED_PAYMENT_LINK_EXACT_ROLE_SCOPE_V1
        $autoApprove = in_array(
            trim((string) $request->user()->role),
            [
                'Super Admin',
                'Finance',
                'Finance Team',
            ],
            true
        );
        $validated = $request->validate([
            'booking_id' => ['nullable', 'integer', Rule::exists('bookings', 'id')],
            'customer_id' => ['nullable', 'integer', Rule::exists('crm_customers', 'id')],
            'lead_id' => ['nullable', 'integer', Rule::exists('crm_leads', 'id')],
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:80'],
            'amount' => ['required', 'numeric', 'min:0.5', 'max:999999.99'],
            'currency' => ['nullable', 'string', 'size:3'],
            'description' => ['nullable', 'string', 'max:2000'],
            'agent_note' => ['nullable', 'string', 'max:2000'],
            'installment_label' => ['nullable', 'string', 'max:120'],
        ]);

        if (! empty($validated['booking_id'])) {
            $booking = DB::table('bookings')->where('id', $validated['booking_id'])->first();
            abort_unless(
                $this->canManage($request->user())
                || $this->isTeamLead($request->user())
                || $this->bookingBelongsToAgent($booking, $request->user()),
                403,
                'This booking belongs to another agent.'
            );
            if ($booking) {
                $validated['customer_id'] ??= $booking->customer_id ?? null;
                $validated['customer_name'] = $validated['customer_name'] ?: ($booking->customer_name ?? 'Customer');
                $validated['customer_email'] ??= $booking->customer_email ?? $booking->email ?? null;
                $validated['customer_phone'] ??= $booking->customer_phone ?? $booking->phone_no ?? null;
            }
        }

        $id = DB::table('payment_link_requests')->insertGetId([
            ...$validated,
            'request_no' => $this->nextRequestNumber(),
            'agent_id' => $request->user()->id,
            'currency' => strtolower($validated['currency'] ?? config('services.stripe.currency', 'gbp')),
            'status' => 'pending',
            'metadata' => json_encode([
                'created_from' =>
                    $autoApprove
                        ? 'privileged_panel'
                        : 'agent_panel',
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($autoApprove) {
            $this->event(
                $id,
                $request->user()->id,
                'requested',
                'Privileged user created a Stripe payment link for immediate approval.',
                [
                    'request' => $validated,
                    'auto_approved' => true,
                    'created_from' => 'privileged_panel',
                ]
            );

            return $this->generate(
                $request,
                $id
            );
        }

        $this->event($id, $request->user()->id, 'requested', 'Agent requested a Stripe payment link.', ['request' => $validated]);

        return response()->json($this->serialize($this->findRequest($id), $this->canManage($request->user())), 201);
    }

    public function updateAmount(Request $request, int $id): JsonResponse
    {
        $this->ensureAvailable();
        abort_unless($this->canManage($request->user()), 403, 'Finance access required.');
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.5', 'max:999999.99'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $row = $this->findRequest($id);
        abort_unless($row, 404, 'Payment link request not found.');
        abort_unless(
            $row->status === 'pending'
            && blank($row->stripe_checkout_session_id)
            && blank($row->stripe_payment_link_id),
            422,
            'Amount can only be edited before link generation.'
        );
        $old = (float) $row->amount;
        $new = round((float) $validated['amount'], 2);
        DB::table('payment_link_requests')->where('id', $id)->update(['amount' => $new, 'updated_at' => now()]);
        $this->event($id, $request->user()->id, 'amount_changed', $validated['reason'], [
            'old_amount' => $old,
            'new_amount' => $new,
            'changed_by' => $request->user()->id,
            'changed_at' => now()->toDateTimeString(),
        ]);

        return response()->json($this->serialize($this->findRequest($id), true));
    }

    public function generate(Request $request, int $id): JsonResponse
    {
        $this->ensureAvailable();
        abort_unless($this->canManage($request->user()), 403, 'Finance access required.');
        $rules = [
            'finance_note' => ['nullable', 'string', 'max:2000'],
            'tax_label' => ['nullable', 'string', 'max:120'],
            'tax_amount' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
        if (! Schema::hasColumn('payment_link_requests', 'tax_label')) {
            unset($rules['tax_label'], $rules['tax_amount'], $rules['tax_rate']);
        }
        $validated = $request->validate($rules);
        $row = $this->findRequest($id);
        abort_unless($row, 404, 'Payment link request not found.');
        abort_if(in_array($row->status, ['paid', 'cancelled', 'voided', 'rejected'], true), 422, 'This request cannot generate a new link.');

        // PAYMENT_LINK_7_DAY_VALIDITY_V1
        $expiryHours = 168;

        try {
            $link = $this->stripe->createCheckoutSession($row);
            DB::table('payment_link_requests')->where('id', $id)->update([
                'finance_user_id' => $request->user()->id,
                'finance_note' => $validated['finance_note'] ?? $row->finance_note,
                'status' => 'approved',
                'stripe_payment_link_id' => $link['id'] ?? null,
                'stripe_checkout_session_id' => null,
                'stripe_payment_link_url' => $link['url'] ?? null,
                'stripe_payment_status' => $link['payment_status'] ?? 'unpaid',
                'expiry_hours' => $expiryHours,
                'tax_label' => $validated['tax_label'] ?? $row->tax_label ?? null,
                'tax_amount' => array_key_exists('tax_amount', $validated) ? $validated['tax_amount'] : ($row->tax_amount ?? null),
                'tax_rate' => array_key_exists('tax_rate', $validated) ? $validated['tax_rate'] : ($row->tax_rate ?? null),
                'expires_at' => now()->addDays(7),
                'metadata' => json_encode(['stripe_payment_link' => $link]),
                'updated_at' => now(),
            ]);
            $this->event($id, $request->user()->id, 'link_generated', 'Finance generated a one-time Stripe Payment Link valid for 7 days.', $link);
        } catch (\Throwable $exception) {
            DB::table('payment_link_requests')->where('id', $id)->update([
                'finance_user_id' => $request->user()->id,
                'status' => 'failed',
                'finance_note' => $validated['finance_note'] ?? $row->finance_note,
                'failure_reason' => $exception->getMessage(),
                'metadata' => json_encode(['stripe_error' => $exception->getMessage()]),
                'updated_at' => now(),
            ]);
            $this->event($id, $request->user()->id, 'failed', $exception->getMessage());

            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json($this->serialize($this->findRequest($id), true));
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $this->ensureAvailable();
        abort_unless($this->canManage($request->user()), 403, 'Finance access required.');
        $validated = $request->validate(['rejection_reason' => ['required', 'string', 'max:2000']]);
        $row = $this->findRequest($id);
        abort_unless($row, 404, 'Payment link request not found.');
        abort_if($row->status === 'paid', 422, 'Paid requests cannot be rejected.');
        DB::table('payment_link_requests')->where('id', $id)->update([
            'status' => 'rejected',
            'finance_user_id' => $request->user()->id,
            'rejection_reason' => $validated['rejection_reason'],
            'finance_note' => $validated['rejection_reason'],
            'updated_at' => now(),
        ]);
        $this->event($id, $request->user()->id, 'rejected', $validated['rejection_reason']);

        return response()->json($this->serialize($this->findRequest($id), true));
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->ensureAvailable();
        $row = $this->findRequest($id);
        abort_unless($row, 404, 'Payment link request not found.');
        $finance = $this->canManage($request->user());
        $canCancel = $finance || ((int) $row->agent_id === (int) $request->user()->id && $row->status === 'pending');
        abort_unless($canCancel, 403, 'Only pending own requests can be cancelled.');
        abort_if($row->status === 'paid', 422, 'Paid requests cannot be cancelled.');
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        if ($finance && filled($row->stripe_payment_link_id)) {
            try { $this->stripe->deactivatePaymentLink($row->stripe_payment_link_id); } catch (\Throwable $exception) { Log::warning('Stripe Payment Link deactivation failed.', ['request_id' => $id, 'message' => $exception->getMessage()]); }
        } elseif ($finance && filled($row->stripe_checkout_session_id)) {
            try { $this->stripe->expireCheckoutSession($row->stripe_checkout_session_id); } catch (\Throwable $exception) { Log::warning('Stripe session expire failed.', ['request_id' => $id, 'message' => $exception->getMessage()]); }
        }

        DB::table('payment_link_requests')->where('id', $id)->update([
            'status' => $finance ? 'voided' : 'cancelled',
            'cancelled_at' => now(),
            'cancellation_reason' => $validated['reason'] ?? null,
            'updated_at' => now(),
        ]);
        $this->event($id, $request->user()->id, $finance ? 'voided' : 'cancelled', $validated['reason'] ?? 'Payment link request cancelled.');

        return response()->json($this->serialize($this->findRequest($id), $finance));
    }

    public function resync(Request $request, int $id): JsonResponse
    {
        $this->ensureAvailable();
        abort_unless($this->canManage($request->user()), 403, 'Finance access required.');
        $row = DB::table('payment_link_requests')->where('id', $id)->first();
        abort_unless($row, 404, 'Payment link request not found.');
        abort_unless($row->status === 'paid', 422, 'Only paid requests can be reconciled.');

        $fresh = $this->reconciliation->reconcile($row, true);
        $this->event($id, $request->user()->id, 'reconciled', 'Finance re-synced Stripe payment data.', [
            'reconciliation_status' => $fresh->reconciliation_status ?? null,
            'stripe_charge_id' => $fresh->stripe_charge_id ?? null,
            'balance_transaction_id' => $fresh->balance_transaction_id ?? null,
        ]);

        return response()->json($this->serialize($this->findRequest($id), true));
    }

    public function downloadInvoice(Request $request, int $id): BinaryFileResponse
    {
        $this->ensureAvailable();
        $row = $this->findRequest($id);
        abort_unless($row, 404, 'Payment link request not found.');
        $finance = $this->canManage($request->user());
        abort_unless($finance || (int) $row->agent_id === (int) $request->user()->id, 403, 'Payment receipt access denied.');
        abort_unless($row->invoice_pdf_path && Storage::disk('local')->exists($row->invoice_pdf_path), 404, 'Payment receipt PDF is not available yet.');

        $name = 'rr-travels-payment-'.$row->request_no.'.pdf';
        return response()->download(Storage::disk('local')->path($row->invoice_pdf_path), $name, ['Content-Type' => 'application/pdf']);
    }
    public function webhook(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        if (! $this->stripe->verifyWebhookSignature($payload, $request->header('Stripe-Signature'))) {
            return response()->json(['message' => 'Invalid Stripe signature.'], 400);
        }
        $event = json_decode($payload, true);
        if (! is_array($event)) return response()->json(['message' => 'Invalid Stripe payload.'], 400);
        $type = (string) ($event['type'] ?? '');
        $object = (array) data_get($event, 'data.object', []);

        if ($type === 'checkout.session.completed') $this->markPaid($object, $event);
        elseif ($type === 'checkout.session.expired') $this->markFromStripe($object, 'expired', $event, 'Checkout session expired.');
        elseif ($type === 'payment_intent.payment_failed') $this->markPaymentIntentFailed($object, $event);

        return response()->json(['received' => true]);
    }

    private function markPaid(array $session, array $event): void
    {
        if (($session['payment_status'] ?? null) !== 'paid') return;
        $row = $this->findByStripeSession($session);
        if (! $row) { Log::warning('Stripe webhook could not match payment link request.', ['session' => $session['id'] ?? null]); return; }
        $paidAmount = isset($session['amount_total']) ? round(((float) $session['amount_total']) / 100, 2) : (float) $row->amount;
        $details = [];
        try { $details = $this->stripe->paymentIntentDetails((string) ($session['payment_intent'] ?? '')); } catch (\Throwable $exception) { Log::warning('Stripe fee lookup failed.', ['request_id' => $row->id, 'message' => $exception->getMessage()]); }

        DB::table('payment_link_requests')->where('id', $row->id)->update([
            'status' => 'paid',
            'stripe_payment_status' => 'paid',
            'stripe_checkout_session_id' => $session['id'] ?? $row->stripe_checkout_session_id,
            'stripe_payment_intent_id' => $session['payment_intent'] ?? $row->stripe_payment_intent_id,
            'stripe_charge_id' => $details['charge_id'] ?? null,
            'balance_transaction_id' => $details['balance_transaction_id'] ?? null,
            'gross_amount' => $details['gross_amount'] ?? $paidAmount,
            'stripe_fee' => $details['stripe_fee'] ?? null,
            'net_amount' => $details['net_amount'] ?? null,
            'paid_amount' => $paidAmount,
            'paid_currency' => strtolower((string) ($session['currency'] ?? $row->currency)),
            'paid_at' => now(),
            'metadata' => json_encode(['stripe_webhook' => $event, 'stripe_details' => $details]),
            'updated_at' => now(),
        ]);

        try {
            $paymentLinkId = $session['payment_link'] ?? $row->stripe_payment_link_id;

            if (filled($paymentLinkId)) {
                $this->stripe->deactivatePaymentLink($paymentLinkId);
            } else {
                $this->stripe->expireCheckoutSession($session['id'] ?? $row->stripe_checkout_session_id);
            }
        } catch (\Throwable $exception) {
            Log::warning('Stripe paid link deactivation failed.', ['request_id' => $row->id, 'message' => $exception->getMessage()]);
        }
        $this->recordBookingPayment($row, $paidAmount, (string) ($session['payment_intent'] ?? $session['id'] ?? $row->request_no));
        $fresh = DB::table('payment_link_requests')->where('id', $row->id)->first();
        if ($fresh) {
            $this->reconciliation->reconcile($fresh, true);
        }
        $this->event((int) $row->id, null, 'paid', 'Stripe reported checkout.session.completed.', $event);
    }

    private function markFromStripe(array $session, string $status, array $event, ?string $reason = null): void
    {
        $row = $this->findByStripeSession($session);
        if (! $row || $row->status === 'paid') return;
        DB::table('payment_link_requests')->where('id', $row->id)->update([
            'status' => $status,
            'stripe_payment_status' => $session['payment_status'] ?? $status,
            'failure_reason' => $reason,
            'metadata' => json_encode(['stripe_webhook' => $event]),
            'updated_at' => now(),
        ]);
        $this->event((int) $row->id, null, $status, $reason ?: "Stripe marked request {$status}.", $event);
    }

    private function markPaymentIntentFailed(array $intent, array $event): void
    {
        $paymentIntent = (string) ($intent['id'] ?? '');
        if ($paymentIntent === '') return;
        $row = DB::table('payment_link_requests')->where('stripe_payment_intent_id', $paymentIntent)->first();
        if (! $row || $row->status === 'paid') return;
        $lastError = (array) ($intent['last_payment_error'] ?? []);
        $reason = $lastError['message'] ?? 'Payment failed.';
        DB::table('payment_link_requests')->where('id', $row->id)->update([
            'status' => 'failed',
            'stripe_payment_status' => 'failed',
            'failure_reason' => $reason,
            'decline_code' => $lastError['decline_code'] ?? null,
            'metadata' => json_encode(['stripe_webhook' => $event]),
            'updated_at' => now(),
        ]);
        $this->event((int) $row->id, null, 'failed', $reason, $event);
    }

    private function recordBookingPayment(object $row, float $amount, string $reference): void
    {
        if (! $row->booking_id || ! Schema::hasTable('booking_payment_rows')) return;
        $exists = DB::table('booking_payment_rows')->where('booking_id', $row->booking_id)->where('payment_reference', $reference)->exists();
        if ($exists) {
            // PAYMENT_LINK_DOCUMENT_SYNC_V1
            app(
                \App\Services\BookingPaymentStateService::class
            )->syncTotals(
                (int) $row->booking_id
            );

            app(
                \App\Services\BookingDocumentService::class
            )->ensureForBooking(
                (int) $row->booking_id
            );

            return;
        }
        DB::table('booking_payment_rows')->insert([
            'booking_id' => $row->booking_id,
            'method' => 'Stripe',
            'amount' => $amount,
            'payment_date' => now('Asia/Karachi')->toDateString(),
            'reference_note' => $row->request_no,
            'payment_reference' => $reference,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        // PAYMENT_WORKFLOW_STATUS_SEPARATION_V2
        app(
            \App\Services\BookingPaymentStateService::class
        )->syncTotals(
            (int) $row->booking_id
        );

        app(
            \App\Services\BookingDocumentService::class
        )->ensureForBooking(
            (int) $row->booking_id
        );
    }

    private function baseQuery()
    {
        return DB::table('payment_link_requests')
            ->leftJoin('bookings', 'bookings.id', '=', 'payment_link_requests.booking_id')
            ->leftJoin('users as agents', 'agents.id', '=', 'payment_link_requests.agent_id')
            ->leftJoin('users as finance_users', 'finance_users.id', '=', 'payment_link_requests.finance_user_id')
            ->select('payment_link_requests.*', 'bookings.booking_no', 'bookings.status as booking_status', 'agents.name as agent_name', 'finance_users.name as finance_user_name');
    }

    private function applyFilters($query, Request $request, string $status): void
    {
        if ($status !== 'all' && in_array($status, self::STATUSES, true)) $query->where('payment_link_requests.status', $status);
        if (filled($request->query('date_from'))) $query->whereDate('payment_link_requests.created_at', '>=', $request->query('date_from'));
        if (filled($request->query('date_to'))) $query->whereDate('payment_link_requests.created_at', '<=', $request->query('date_to'));
        if (filled($request->query('agent_id'))) $query->where('payment_link_requests.agent_id', (int) $request->query('agent_id'));
        if (filled($request->query('booking_no'))) $query->where('bookings.booking_no', 'like', '%'.$request->query('booking_no').'%');
    }

    private function summary(Request $request): array
    {
        $query = DB::table('payment_link_requests');
        if (filled($request->query('date_from'))) $query->whereDate('created_at', '>=', $request->query('date_from'));
        if (filled($request->query('date_to'))) $query->whereDate('created_at', '<=', $request->query('date_to'));
        $rows = $query->get();
        $agents = DB::table('payment_link_requests')->leftJoin('users', 'users.id', '=', 'payment_link_requests.agent_id')
            ->selectRaw('users.name as agent_name, COUNT(*) as requested, SUM(CASE WHEN payment_link_requests.status = "paid" THEN 1 ELSE 0 END) as paid')
            ->groupBy('users.name')->orderBy('users.name')->get()->map(fn ($row) => [
                'agent_name' => $row->agent_name ?: 'Unknown',
                'requested' => (int) $row->requested,
                'paid' => (int) $row->paid,
                'conversion_rate' => (int) $row->requested > 0 ? round(((int) $row->paid / (int) $row->requested) * 100, 1) : 0,
            ])->values();
        $counts = $rows->countBy('status');
        $counts['generated'] = (int) ($counts['approved'] ?? 0) + (int) ($counts['link_generated'] ?? 0) + (int) ($counts['sent_to_agent'] ?? 0);
        $today = now()->toDateString();
        $monthStart = now()->startOfMonth()->toDateString();
        $paidRows = $rows->where('status', 'paid');
        $todayRows = $paidRows->filter(fn ($row) => $row->paid_at && Carbon::parse($row->paid_at)->toDateString() === $today);
        $monthRows = $paidRows->filter(fn ($row) => $row->paid_at && Carbon::parse($row->paid_at)->toDateString() >= $monthStart);

        return [
            'counts' => $counts,
            'gross_total' => round((float) $rows->sum(fn ($row) => (float) ($row->gross_amount ?? $row->paid_amount ?? 0)), 2),
            'stripe_fee_total' => round((float) $rows->sum('stripe_fee'), 2),
            'net_total' => round((float) $rows->sum('net_amount'), 2),
            'today_gross' => round((float) $todayRows->sum(fn ($row) => (float) ($row->gross_amount ?? $row->paid_amount ?? 0)), 2),
            'today_stripe_fee' => round((float) $todayRows->sum('stripe_fee'), 2),
            'today_net' => round((float) $todayRows->sum('net_amount'), 2),
            'month_gross' => round((float) $monthRows->sum(fn ($row) => (float) ($row->gross_amount ?? $row->paid_amount ?? 0)), 2),
            'month_stripe_fee' => round((float) $monthRows->sum('stripe_fee'), 2),
            'month_net' => round((float) $monthRows->sum('net_amount'), 2),
            'pending_reconciliation_count' => (int) $rows->where('reconciliation_status', 'pending')->count(),
            'agent_performance' => $agents,
        ];
    }

    private function findByStripeSession(array $session): ?object
    {
        $id = (int) data_get($session, 'metadata.payment_link_request_id', 0);
        if ($id > 0) return DB::table('payment_link_requests')->where('id', $id)->first();
        if (filled($session['client_reference_id'] ?? null)) return DB::table('payment_link_requests')->where('id', (int) $session['client_reference_id'])->first();
        if (filled($session['payment_link'] ?? null)) return DB::table('payment_link_requests')->where('stripe_payment_link_id', $session['payment_link'])->first();
        if (filled($session['id'] ?? null)) return DB::table('payment_link_requests')->where('stripe_checkout_session_id', $session['id'])->first();
        return null;
    }

    private function findRequest(int $id): ?object
    {
        return $this->baseQuery()->where('payment_link_requests.id', $id)->first();
    }

    private function bookingBelongsToAgent(?object $booking, $user): bool
    {
        if (! $booking || ! $user) return false;
        if (($booking->agent_name ?? null) && (string) $booking->agent_name === (string) $user->name) return true;
        foreach (['agent_id', 'created_by', 'created_by_id', 'user_id'] as $column) {
            if (property_exists($booking, $column) && (int) ($booking->{$column} ?? 0) === (int) $user->id) return true;
        }
        if (! empty($booking->lead_id)) {
            return DB::table('crm_leads')->where('id', $booking->lead_id)->where('assigned_agent_id', $user->id)->exists();
        }

        return false;
    }

    private function serialize(object $row, bool $finance): array
    {
        return [
            ...(array) $row,
            'amount' => number_format((float) $row->amount, 2, '.', ''),
            'paid_amount' => $row->paid_amount === null ? null : number_format((float) $row->paid_amount, 2, '.', ''),
            'can_generate' => $finance && $row->status === 'pending',
            'can_edit_amount' => $finance && $row->status === 'pending' && blank($row->stripe_checkout_session_id) && blank($row->stripe_payment_link_id),
            'can_reject' => $finance && $row->status === 'pending',
            'can_cancel' => ! in_array($row->status, ['paid', 'cancelled', 'voided', 'rejected', 'expired'], true),
            'can_resync' => $finance && $row->status === 'paid',
            'invoice_pdf_available' => filled($row->invoice_pdf_path ?? null),
            'invoice_pdf_url' => filled($row->invoice_pdf_path ?? null) ? url('/api/payment-link-requests/'.$row->id.'/invoice') : null,
            'copy_message' => "Hi, please use the secure payment link below to complete your payment for your booking with RR Travels.\n\n".($row->stripe_payment_link_url ?? '')."\n\nThank you.",
        ];
    }

    private function canManage($user): bool
    {
        return in_array($user?->role, ['Super Admin', 'Admin', 'Finance', 'Finance Team'], true);
    }

    private function isTeamLead($user): bool
    {
        return $user?->role === 'Team Lead';
    }

    private function ensureAvailable(): void
    {
        abort_unless(Schema::hasTable('payment_link_requests'), 503, 'Payment link request table is not migrated yet.');
    }

// PAYMENT_LINK_BOOKING_LOG_V3_20260813
    public function bookingEvents(
        Request $request,
        int $bookingId
    ): JsonResponse {
        $this->ensureAvailable();

        $user = $request->user();

        abort_unless(
            $user,
            401,
            'Authentication required.'
        );

        $booking = DB::table('bookings')
            ->where('id', $bookingId)
            ->first();

        abort_unless(
            $booking,
            404,
            'Booking not found.'
        );

        $finance =
            $this->canManage($user);

        abort_unless(
            $finance
            || $this->isTeamLead($user)
            || $this->bookingBelongsToAgent(
                $booking,
                $user
            ),
            403,
            'You cannot view this booking log.'
        );

        if (
            ! Schema::hasTable(
                'payment_link_request_events'
            )
        ) {
            return response()->json([
                'booking_id' => $bookingId,
                'viewer_scope' =>
                    $finance
                        ? 'finance'
                        : 'agent',
                'count' => 0,
                'data' => [],
            ]);
        }

        $query = DB::table(
            'payment_link_request_events as event'
        )
            ->join(
                'payment_link_requests as payment_request',
                'payment_request.id',
                '=',
                'event.payment_link_request_id'
            )
            ->leftJoin(
                'users as actor',
                'actor.id',
                '=',
                'event.user_id'
            )
            ->leftJoin(
                'users as agent',
                'agent.id',
                '=',
                'payment_request.agent_id'
            )
            ->leftJoin(
                'users as finance_user',
                'finance_user.id',
                '=',
                'payment_request.finance_user_id'
            )
            ->where(
                'payment_request.booking_id',
                $bookingId
            );

        if (! $finance) {
            $query->where(
                'payment_request.agent_id',
                $user->id
            );
        }

        $rows = $query
            ->orderByDesc('event.created_at')
            ->orderByDesc('event.id')
            ->get([
                'event.id',
                'event.event_type',
                'event.message',
                'event.payload',
                'event.created_at',

                'payment_request.id as request_id',
                'payment_request.request_no',
                'payment_request.amount',
                'payment_request.currency',
                'payment_request.status',
                'payment_request.agent_id',
                'payment_request.finance_user_id',
                'payment_request.paid_amount',
                'payment_request.paid_currency',

                'actor.name as actor_name',
                'agent.name as agent_name',
                'finance_user.name as finance_name',
            ]);

        $data = $rows
            ->map(
                function ($row) use (
                    $finance,
                    $user
                ): array {
                    $payload = json_decode(
                        (string) ($row->payload ?? ''),
                        true
                    );

                    if (! is_array($payload)) {
                        $payload = [];
                    }

                    $currency = strtolower(
                        (string) (
                            $row->currency
                            ?? 'gbp'
                        )
                    );

                    $amount = (float) (
                        $row->amount
                        ?? 0
                    );

                    if (
                        $row->event_type
                        === 'requested'
                    ) {
                        $amount = (float) data_get(
                            $payload,
                            'request.amount',
                            $amount
                        );
                    }

                    if (
                        $row->event_type
                        === 'link_generated'
                        && is_numeric(
                            $payload['amount_total']
                            ?? null
                        )
                    ) {
                        $amount =
                            ((float) $payload['amount_total'])
                            / 100;
                    }

                    if (
                        $row->event_type === 'paid'
                        && is_numeric(
                            $row->paid_amount
                            ?? null
                        )
                    ) {
                        $amount =
                            (float) $row->paid_amount;

                        if (
                            filled(
                                $row->paid_currency
                                ?? null
                            )
                        ) {
                            $currency =
                                strtolower(
                                    $row->paid_currency
                                );
                        }
                    }

                    $symbol = match ($currency) {
                        'gbp' => '£',
                        'usd' => '$',
                        'eur' => '€',
                        default =>
                            strtoupper($currency).' ',
                    };

                    $money =
                        $symbol
                        .number_format(
                            $amount,
                            2
                        );

                    $agentName =
                        trim(
                            (string) (
                                $row->agent_name
                                ?? 'Agent'
                            )
                        )
                        ?: 'Agent';

                    $financeName =
                        trim(
                            (string) (
                                $row->finance_name
                                ?? 'Finance Team'
                            )
                        )
                        ?: 'Finance Team';

                    $actorName =
                        trim(
                            (string) (
                                $row->actor_name
                                ?? ''
                            )
                        );

                    $ownAgent =
                        ! $finance
                        && (int) $row->agent_id
                        === (int) $user->id;

                    $rawMessage =
                        trim(
                            (string) (
                                $row->message
                                ?? ''
                            )
                        );

                    switch ($row->event_type) {
                        case 'requested':
                            $message =
                                $ownAgent
                                    ? 'You requested a payment link of '
                                        .$money
                                        .' from Finance Team.'
                                    : $agentName
                                        .' requested a payment link of '
                                        .$money
                                        .' from Finance Team.';
                            break;

                        case 'link_generated':
                            $message =
                                $finance
                                    ? (
                                        $actorName
                                        ?: $financeName
                                    )
                                        .' created a payment link of '
                                        .$money
                                        .' for '
                                        .$agentName
                                        .'.'
                                    : 'Finance Team created a payment link of '
                                        .$money
                                        .'.';
                            break;

                        case 'amount_changed':
                            $oldAmount =
                                $symbol
                                .number_format(
                                    (float) (
                                        $payload['old_amount']
                                        ?? 0
                                    ),
                                    2
                                );

                            $newAmount =
                                $symbol
                                .number_format(
                                    (float) (
                                        $payload['new_amount']
                                        ?? $amount
                                    ),
                                    2
                                );

                            $message =
                                (
                                    $finance
                                        ? (
                                            $actorName
                                            ?: 'Finance Team'
                                        )
                                        : 'Finance Team'
                                )
                                .' changed payment link amount from '
                                .$oldAmount
                                .' to '
                                .$newAmount
                                .'.';

                            if ($rawMessage !== '') {
                                $message .=
                                    ' Reason: '
                                    .$rawMessage;
                            }
                            break;

                        case 'rejected':
                            $message =
                                'Finance Team rejected payment link '
                                .$money
                                .'.';

                            if ($rawMessage !== '') {
                                $message .=
                                    ' Reason: '
                                    .$rawMessage;
                            }
                            break;

                        case 'cancelled':
                            $message =
                                $ownAgent
                                    ? 'You cancelled payment link request '
                                        .$money
                                        .'.'
                                    : $agentName
                                        .' cancelled payment link request '
                                        .$money
                                        .'.';

                            if (
                                $rawMessage !== ''
                                && $rawMessage
                                !== 'Payment link request cancelled.'
                            ) {
                                $message .=
                                    ' Reason: '
                                    .$rawMessage;
                            }
                            break;

                        case 'voided':
                            $message =
                                'Finance Team voided payment link '
                                .$money
                                .'.';

                            if ($rawMessage !== '') {
                                $message .=
                                    ' Reason: '
                                    .$rawMessage;
                            }
                            break;

                        case 'paid':
                            $message =
                                'Payment link '
                                .$money
                                .' was paid successfully.';
                            break;

                        case 'failed':
                            $message =
                                'Payment link '
                                .$money
                                .' failed.';

                            if ($rawMessage !== '') {
                                $message .=
                                    ' '
                                    .$rawMessage;
                            }
                            break;

                        case 'reconciled':
                            $message =
                                'Finance Team re-synced payment link '
                                .$money
                                .' with Stripe.';
                            break;

                        default:
                            $message =
                                $rawMessage !== ''
                                    ? $rawMessage
                                    : ucfirst(
                                        str_replace(
                                            '_',
                                            ' ',
                                            (string)
                                                $row->event_type
                                        )
                                    );
                            break;
                    }

                    return [
                        'id' =>
                            (int) $row->id,

                        'request_id' =>
                            (int) $row->request_id,

                        'request_no' =>
                            $row->request_no,

                        'event_type' =>
                            $row->event_type,

                        'amount' =>
                            $amount,

                        'currency' =>
                            $currency,

                        'status' =>
                            $row->status,

                        'agent_name' =>
                            $agentName,

                        'finance_name' =>
                            $financeName,

                        'actor_name' =>
                            $actorName,

                        'display_message' =>
                            $message,

                        'created_at' =>
                            $row->created_at,
                    ];
                }
            )
            ->values();

        return response()->json([
            'booking_id' =>
                (int) $bookingId,

            'booking_no' =>
                $booking->booking_no
                ?? null,

            'viewer_scope' =>
                $finance
                    ? 'finance'
                    : 'agent',

            'count' =>
                $data->count(),

            'data' =>
                $data,
        ]);
    }

    private function event(int $requestId, ?int $userId, string $type, ?string $message = null, array $payload = []): void
    {
        if (! Schema::hasTable('payment_link_request_events')) return;
        DB::table('payment_link_request_events')->insert([
            'payment_link_request_id' => $requestId,
            'user_id' => $userId,
            'event_type' => $type,
            'message' => $message,
            'payload' => $payload === [] ? null : json_encode($payload),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function nextRequestNumber(): string
    {
        $max = DB::table('payment_link_requests')->where('request_no', 'like', 'PLR-%')->selectRaw('MAX(CAST(SUBSTRING(request_no, 5) AS UNSIGNED)) as max_number')->value('max_number');
        $next = max(1000, (int) $max) + 1;
        do { $requestNo = 'PLR-'.$next; $exists = DB::table('payment_link_requests')->where('request_no', $requestNo)->exists(); $next++; } while ($exists);
        return $requestNo;
    }
}
