<?php

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class StripePaymentLinkReconciliationService
{
    public function __construct(private readonly StripePaymentLinkService $stripe) {}

    public function reconcile(object $request, bool $generatePdf = true): object
    {
        if (! Schema::hasTable('payment_link_requests')) {
            throw new RuntimeException('payment_link_requests table is not available.');
        }

        $details = [];
        $status = 'pending';
        $error = null;

        try {
            $details = $this->stripe->paymentIntentDetails((string) ($request->stripe_payment_intent_id ?? ''));
            $status = filled($details['balance_transaction_id'] ?? null) ? 'complete' : 'pending';
        } catch (Throwable $exception) {
            $status = 'failed';
            $error = mb_substr($exception->getMessage(), 0, 2000);
        }

        $updates = [
            'reconciliation_status' => $status,
            'reconciliation_error' => $error,
            'updated_at' => now(),
        ];

        foreach ([
            'stripe_charge_id' => $details['charge_id'] ?? null,
            'balance_transaction_id' => $details['balance_transaction_id'] ?? null,
            'gross_amount' => $details['gross_amount'] ?? null,
            'stripe_fee' => $details['stripe_fee'] ?? null,
            'net_amount' => $details['net_amount'] ?? null,
        ] as $column => $value) {
            if ($value !== null && Schema::hasColumn('payment_link_requests', $column)) {
                $updates[$column] = $value;
            }
        }

        DB::table('payment_link_requests')->where('id', $request->id)->update($updates);
        $fresh = $this->row((int) $request->id);

        if ($generatePdf && $fresh && $fresh->status === 'paid') {
            try {
                $path = $this->generateInvoicePdf($fresh);
                DB::table('payment_link_requests')->where('id', $fresh->id)->update([
                    'invoice_pdf_path' => $path,
                    'invoice_generated_at' => now(),
                    'reconciliation_error' => null,
                    'updated_at' => now(),
                ]);
                $fresh = $this->row((int) $fresh->id);
            } catch (Throwable $exception) {
                DB::table('payment_link_requests')->where('id', $fresh->id)->update([
                    'reconciliation_status' => $fresh->reconciliation_status ?: 'failed',
                    'reconciliation_error' => mb_substr($exception->getMessage(), 0, 2000),
                    'updated_at' => now(),
                ]);
                $fresh = $this->row((int) $fresh->id);
            }
        }

        return $fresh ?: $request;
    }

    public function generateInvoicePdf(object $request): string
    {
        $booking = $request->booking_id ? DB::table('bookings')->where('id', $request->booking_id)->first() : null;
        $agent = $request->agent_id ? DB::table('users')->where('id', $request->agent_id)->first() : null;
        $bookingTotal = $this->bookingTotal($booking);
        $bookingPaid = $request->booking_id ? $this->bookingPaid((int) $request->booking_id) : (float) ($request->paid_amount ?? 0);
        $remaining = max(0, $bookingTotal - $bookingPaid);
        $logo = $this->logoDataUri();
        $html = $this->invoiceHtml($request, $booking, $agent, $bookingTotal, $bookingPaid, $remaining, $logo);

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4');
        $dompdf->render();

        $safeNo = preg_replace('/[^A-Za-z0-9_-]/', '-', (string) ($request->request_no ?: $request->id));
        $path = 'stripe-payment-receipts/'.$safeNo.'.pdf';
        Storage::disk('local')->put($path, $dompdf->output());

        return $path;
    }

    private function row(int $id): ?object
    {
        return DB::table('payment_link_requests')
            ->leftJoin('bookings', 'bookings.id', '=', 'payment_link_requests.booking_id')
            ->leftJoin('users as agents', 'agents.id', '=', 'payment_link_requests.agent_id')
            ->select('payment_link_requests.*', 'bookings.booking_no', 'bookings.total_amount as booking_total_amount', 'bookings.sale_price as booking_sale_price', 'agents.name as agent_name')
            ->where('payment_link_requests.id', $id)
            ->first();
    }

    private function invoiceHtml(object $request, ?object $booking, ?object $agent, float $bookingTotal, float $bookingPaid, float $remaining, ?string $logo): string
    {
        $rows = [
            ['Booking No', $booking->booking_no ?? $request->booking_no ?? '-'],
            ['Customer Name', $request->customer_name ?? '-'],
            ['Customer Email', $request->customer_email ?? '-'],
            ['Agent Name', $agent->name ?? $request->agent_name ?? '-'],
            ['Payment Link Request No', $request->request_no ?? '-'],
            ['Installment Label', $request->installment_label ?? '-'],
            ['Gross Amount', $this->money($request->gross_amount ?? $request->paid_amount ?? $request->amount).' '.strtoupper((string) ($request->paid_currency ?? $request->currency ?? 'GBP'))],
            ['Stripe Fee', $this->money($request->stripe_fee ?? 0).' '.strtoupper((string) ($request->paid_currency ?? $request->currency ?? 'GBP'))],
            ['Net Amount', $this->money($request->net_amount ?? 0).' '.strtoupper((string) ($request->paid_currency ?? $request->currency ?? 'GBP'))],
            ['Stripe Checkout Session ID', $request->stripe_checkout_session_id ?? '-'],
            ['Stripe Payment Intent ID', $request->stripe_payment_intent_id ?? '-'],
            ['Stripe Charge ID', $request->stripe_charge_id ?? '-'],
            ['Balance Transaction ID', $request->balance_transaction_id ?? '-'],
            ['Paid Date', $request->paid_at ?? '-'],
            ['Booking Total', $this->money($bookingTotal).' '.strtoupper((string) ($request->currency ?? 'GBP'))],
            ['Total Paid', $this->money($bookingPaid).' '.strtoupper((string) ($request->currency ?? 'GBP'))],
            ['Remaining Balance', $this->money($remaining).' '.strtoupper((string) ($request->currency ?? 'GBP'))],
        ];

        if (filled($request->tax_label ?? null) || (float) ($request->tax_amount ?? 0) > 0) {
            $rows[] = ['Tax', trim((string) ($request->tax_label ?? 'Tax')).' '.$this->money($request->tax_amount ?? 0).(((float) ($request->tax_rate ?? 0) > 0) ? ' ('.$request->tax_rate.'%)' : '')];
        }

        $detailRows = collect($rows)->map(fn ($row) => '<tr><th>'.e($row[0]).'</th><td>'.e((string) $row[1]).'</td></tr>')->implode('');
        $logoHtml = $logo ? '<img src="'.$logo.'" alt="RR Travels" class="logo">' : '<div class="logo-text">RR</div>';

        return '<!doctype html><html><head><meta charset="utf-8"><style>
            body{font-family:DejaVu Sans,Arial,sans-serif;color:#102033;margin:0;padding:28px;background:#fff;font-size:12px;}
            .header{display:flex;align-items:center;gap:14px;border-bottom:3px solid #0f8f83;padding-bottom:16px;margin-bottom:22px;}
            .logo{width:62px;height:62px;object-fit:contain}.logo-text{width:62px;height:62px;border-radius:12px;background:#0f8f83;color:#fff;display:flex;align-items:center;justify-content:center;font-size:24px;font-weight:700}
            h1{font-size:24px;margin:0;color:#07182b}.subtitle{margin:4px 0 0;color:#58708a}.badge{display:inline-block;background:#e6fffb;color:#0f766e;border:1px solid #99f6e4;border-radius:999px;padding:6px 10px;font-weight:700;margin-top:8px;}
            table{width:100%;border-collapse:collapse;margin-top:18px}th,td{border:1px solid #dbe4ef;padding:9px 10px;text-align:left;vertical-align:top}th{width:34%;background:#f5f8fb;color:#334155}.footer{margin-top:24px;color:#64748b;font-size:11px;line-height:1.5}.totals{margin-top:16px;padding:14px;border-radius:12px;background:#f8fafc;border:1px solid #e2e8f0}
        </style></head><body><div class="header">'.$logoHtml.'<div><h1>RR Travels Payment Receipt</h1><p class="subtitle">Secure Stripe payment reconciliation document</p><span class="badge">Paid / '.e((string) ($request->reconciliation_status ?: 'pending')).'</span></div></div><div class="totals"><strong>Receipt generated:</strong> '.e(now('Asia/Karachi')->format('d M Y H:i')).'</div><table>'.$detailRows.'</table><div class="footer">This receipt was generated automatically by RR Travels CRM from Stripe payment records. Stripe fees and net amounts are based on Stripe balance transaction data when available.</div></body></html>';
    }

    private function logoDataUri(): ?string
    {
        $path = public_path('images/rr-travels-logo.jpeg');
        return is_file($path) ? 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents($path)) : null;
    }

    private function bookingTotal(?object $booking): float
    {
        if (! $booking) return 0.0;
        foreach ([$booking->total_amount ?? null, $booking->sale_price ?? null, $booking->total ?? null] as $value) {
            if ((float) $value > 0) return round((float) $value, 2);
        }
        return 0.0;
    }

    private function bookingPaid(int $bookingId): float
    {
        if (Schema::hasTable('booking_payment_rows')) {
            return round((float) DB::table('booking_payment_rows')->where('booking_id', $bookingId)->sum('amount'), 2);
        }
        return 0.0;
    }

    private function money(float|int|string|null $amount): string
    {
        return number_format((float) $amount, 2, '.', ',');
    }
}
