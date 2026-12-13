<?php

namespace App\Console\Commands;

use App\Models\EsignDocument;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class EsignSendEmail extends Command
{
    protected $signature = 'esign:send-email {--id= : E-Sign document ID}';

    protected $description = 'Send or resend one E-Sign email using the configured Laravel mailer.';

    public function handle(): int
    {
        $id = (int) $this->option('id');
        if ($id <= 0) {
            $this->error('Provide --id=ID');
            return self::FAILURE;
        }

        $document = EsignDocument::findOrFail($id);
        $mailer = (string) config('mail.default', config('mail.mailer', 'log'));
        $signingUrl = $document->signing_url ?: route('esign.public.sign', $document->signing_token);
        $this->line('mailer: '.$mailer);

        if ($mailer === 'log') {
            $document->update([
                'last_email_attempt_at' => now(),
                'last_email_error' => 'MAIL_MAILER is log. SMTP is not configured yet.',
            ]);
            $this->warn('E-Sign link created. Email is not configured yet, please copy link.');
            return self::SUCCESS;
        }

        try {
            Mail::send('emails.esign.signature-link', [
                'document' => $document,
                'signingUrl' => $signingUrl,
                'note' => $document->recipient_note,
            ], function ($mail) use ($document): void {
                $mail->to($document->recipient_email, $document->recipient_name)
                    ->subject('RR Travels document ready for your signature');
            });

            $document->update([
                'email_sent_at' => now(),
                'email_sent_count' => (int) ($document->email_sent_count ?? 0) + 1,
                'last_email_attempt_at' => now(),
                'last_email_error' => null,
            ]);

            $this->info('E-Sign email sent successfully.');
            return self::SUCCESS;
        } catch (\Throwable $exception) {
            $document->update([
                'last_email_attempt_at' => now(),
                'last_email_error' => mb_substr($exception->getMessage(), 0, 2000),
            ]);
            $this->error('Email failed: '.$exception->getMessage());
            return self::FAILURE;
        }
    }
}