<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class EsignEmailAudit extends Command
{
    protected $signature = 'esign:email-audit {--id= : Inspect one e-sign document}';

    protected $description = 'Audit E-Sign email delivery readiness and status.';

    public function handle(): int
    {
        $query = DB::table('esign_documents')
            ->leftJoin('bookings', 'bookings.id', '=', 'esign_documents.booking_id')
            ->select('esign_documents.*', 'bookings.booking_no')
            ->orderByDesc('esign_documents.id');

        if ($this->option('id')) {
            $query->where('esign_documents.id', (int) $this->option('id'));
        } else {
            $query->limit(25);
        }

        $rows = $query->get();
        $this->line('mailer: '.config('mail.default', config('mail.mailer', 'log')));
        $this->line('documents: '.$rows->count());

        $this->table(['id', 'booking', 'recipient', 'url', 'email_sent_at', 'count', 'last_attempt', 'last_error', 'status'], $rows->map(fn ($row) => [
            $row->id,
            $row->booking_no ?: '-',
            $row->recipient_email,
            $row->signing_url ? 'yes' : 'no',
            $row->email_sent_at ?: '-',
            $row->email_sent_count ?? 0,
            $row->last_email_attempt_at ?: '-',
            $row->last_email_error ? mb_substr($row->last_email_error, 0, 80) : '-',
            $row->status,
        ])->all());

        return self::SUCCESS;
    }
}