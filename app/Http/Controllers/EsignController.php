<?php

namespace App\Http\Controllers;

use App\Models\EsignDocument;
use App\Models\EsignDocumentAttachment;
use App\Services\AuditLogger;
use App\Services\DocuSignService;
use App\Services\EsignPdfService;
use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class EsignController extends Controller
{
    public function __construct(
        private DocuSignService $docuSign,
        private EsignPdfService $pdfs,
        private AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'esign', 'read'), 403);

        $rows = EsignDocument::query()
            ->leftJoin('bookings', 'bookings.id', '=', 'esign_documents.booking_id')
            ->leftJoin('crm_customers', 'crm_customers.id', '=', 'esign_documents.customer_id')
            ->leftJoin('users', 'users.id', '=', 'esign_documents.sent_by')
            ->select([
                'esign_documents.*',
                'bookings.booking_no',
                'bookings.customer_name as booking_customer_name',
                'crm_customers.name as customer_name',
                'users.name as sent_by_name',
            ])
            ->when($request->user()?->role === 'Agent', function ($query) use ($request): void {
                $query->where(function ($inner) use ($request): void {
                    $inner->where('bookings.agent_name', $request->user()?->name)
                        ->orWhereExists(function ($lead) use ($request): void {
                            $lead->selectRaw('1')
                                ->from('crm_leads')
                                ->whereColumn('crm_leads.id', 'bookings.lead_id')
                                ->where('crm_leads.assigned_agent_id', $request->user()?->id);
                        });
                });
            })
            ->latest('esign_documents.created_at')
            ->limit(500)
            ->get()
            ->map(fn ($row) => $this->format($row, $request));

        return response()->json([
            'documents' => $rows,
            'settings' => $this->publicSettings($request),
            'can_send' => RbacService::can($request->user()?->role, 'esign', 'create'),
            'can_manage' => RbacService::can($request->user()?->role, 'esign', 'update'),
        ]);
    }

    public function settings(Request $request): JsonResponse
    {
        abort_unless($request->user()?->role === 'Super Admin', 403);

        return response()->json(array_merge($this->docuSign->configurationStatus(), [
            'provider' => 'internal_crm',
            'internal_enabled' => true,
            'configured' => true,
            'message' => 'Built-in CRM e-signature is active. DocuSign is optional and can remain disabled.',
        ]));
    }

    public function bookings(Request $request): JsonResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'esign', 'create'), 403);
        $search = trim((string) $request->query('search', ''));
        $digits = preg_replace('/\D+/', '', $search) ?: '';
        $query = DB::table('bookings')
            ->select(['id', 'booking_no', 'customer_name', 'customer_email', 'customer_phone', 'phone_no', 'created_at'])
            ->when(RbacService::normalizeRole($request->user()?->role) === 'Agent', function ($bookings) use ($request): void {
                $bookings->where(function ($owned) use ($request): void {
                    $owned->where('bookings.agent_name', $request->user()?->name)
                        ->orWhereExists(function ($lead) use ($request): void {
                            $lead->selectRaw('1')
                                ->from('crm_leads')
                                ->whereColumn('crm_leads.id', 'bookings.lead_id')
                                ->where('crm_leads.assigned_agent_id', $request->user()?->id);
                        });
                });
            })
            ->when($search !== '', function ($bookings) use ($search, $digits): void {
                $like = '%'.strtolower($search).'%';
                $bookings->where(function ($nested) use ($like, $digits): void {
                    $nested->whereRaw('LOWER(booking_no) like ?', [$like])
                        ->orWhereRaw('LOWER(customer_name) like ?', [$like])
                        ->orWhereRaw('LOWER(customer_email) like ?', [$like])
                        ->orWhereRaw('LOWER(customer_phone) like ?', [$like])
                        ->orWhereRaw('LOWER(phone_no) like ?', [$like]);

                    if ($digits !== '') {
                        $nested->orWhere('id', (int) $digits)
                            ->orWhere('booking_no', 'like', '%'.$digits.'%');
                    }
                });
            })
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn ($booking): array => [
                'id' => $booking->id,
                'booking_no' => $booking->booking_no,
                'customer_name' => $booking->customer_name,
                'customer_email' => $booking->customer_email,
                'customer_phone' => $booking->customer_phone ?: $booking->phone_no,
                'label' => trim(($booking->booking_no ?: '#'.$booking->id).' - '.($booking->customer_name ?: 'Customer')),
            ]);

        return response()->json(['bookings' => $query]);
    }

    public function preview(Request $request)
    {
        abort_unless(
            RbacService::can(
                $request->user()?->role,
                'esign',
                'create'
            ),
            403
        );

        $data = $request->validate([
            'document_type' => [
                'required',
                Rule::in([
                    'booking_confirmation',
                    'payment_receipt',
                    'invoice',
                    'travel_agreement',
                ]),
            ],
            'booking_id' => [
                'nullable',
                'integer',
            ],
            'booking_ref' => [
                'nullable',
                'string',
                'max:80',
            ],
            'payment_id' => [
                'nullable',
                'integer',
                'exists:payments,id',
            ],
            'booking_receipt_id' => [
                'nullable',
                'integer',
                'exists:booking_receipts,id',
            ],
        ]);

        if (
            in_array(
                $request->user()?->role,
                [
                    'Finance',
                    'Finance Team',
                ],
                true
            )
        ) {
            abort_unless(
                in_array(
                    $data['document_type'],
                    [
                        'payment_receipt',
                        'invoice',
                        'booking_confirmation',
                    ],
                    true
                ),
                403
            );
        }

        $data['booking_id'] =
            $this->resolveBookingId(
                $data['booking_id'] ?? null,
                $data['booking_ref'] ?? null
            );

        if (
            RbacService::normalizeRole(
                $request->user()?->role
            ) === 'Agent'
        ) {
            abort_unless(
                in_array(
                    $data['document_type'],
                    [
                        'booking_confirmation',
                        'travel_agreement',
                    ],
                    true
                ),
                403,
                'Agents can preview only booking confirmations or travel agreements.'
            );

            abort_if(
                filled(
                    $data['payment_id']
                    ?? null
                )
                || filled(
                    $data['booking_receipt_id']
                    ?? null
                ),
                403,
                'Agents cannot preview finance E-Sign documents.'
            );

            abort_unless(
                filled(
                    $data['booking_id']
                    ?? null
                ),
                422,
                'Please select one of your assigned bookings.'
            );

            abort_unless(
                $this->bookingBelongsToViewer(
                    $request,
                    (int) $data['booking_id']
                ),
                403,
                'Agents can preview E-Sign only for their assigned bookings.'
            );
        }

        if (
            blank(
                $data['booking_id']
                ?? null
            )
            && blank(
                $data['payment_id']
                ?? null
            )
            && blank(
                $data['booking_receipt_id']
                ?? null
            )
        ) {
            throw ValidationException::withMessages([
                'booking_id' =>
                    'Please select a booking or payment before previewing E-Sign.',
            ]);
        }

        $pdf = $this->pdfs->previewPdf(
            $this->label(
                $data['document_type']
            ),
            $data['booking_id']
                ?? null,
            $data['payment_id']
                ?? null,
            $data['booking_receipt_id']
                ?? null
        );

        return response(
            $pdf,
            200,
            [
                'Content-Type' =>
                    'application/pdf',

                'Content-Disposition' =>
                    'inline; filename="rr-travels-esign-preview.pdf"',

                'Cache-Control' =>
                    'no-store, private',
            ]
        );
    }

    public function send(Request $request): JsonResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'esign', 'create'), 403);

        // ESIGN_SEND_EMAIL_BOOLEAN_NORMALIZATION_V2
        //
        // Multipart FormData converts JavaScript booleans
        // into the strings "true" and "false".
        // Normalize only these two known values before
        // applying Laravel's existing boolean validation.
        $sendEmailInput =
            $request->input('send_email');

        if (
            is_string($sendEmailInput)
            && in_array(
                strtolower(
                    trim($sendEmailInput)
                ),
                [
                    'true',
                    'false',
                ],
                true
            )
        ) {
            $request->merge([
                'send_email' =>
                    strtolower(
                        trim($sendEmailInput)
                    ) === 'true',
            ]);
        }

        $data = $request->validate([
            'document_type' => ['required', Rule::in(['booking_confirmation', 'payment_receipt', 'invoice', 'travel_agreement'])],
            'booking_id' => ['nullable', 'integer'],
            'booking_ref' => ['nullable', 'string', 'max:80'],
            'payment_id' => ['nullable', 'integer', 'exists:payments,id'],
            'booking_receipt_id' => ['nullable', 'integer', 'exists:booking_receipts,id'],
            'recipient_name' => ['nullable', 'string', 'max:255'],
            'recipient_email' => ['nullable', 'email', 'max:255'],
            'recipient_note' => ['nullable', 'string', 'max:2000'],
            'send_email' => ['nullable', 'boolean'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);

        if (in_array($request->user()?->role, ['Finance', 'Finance Team'], true)) {
            abort_unless(in_array($data['document_type'], ['payment_receipt', 'invoice', 'booking_confirmation'], true), 403);
        }

        $data['booking_id'] = $this->resolveBookingId($data['booking_id'] ?? null, $data['booking_ref'] ?? null);

        // AGENT_ESIGN_OWN_BOOKING_CREATE_V1
        //
        // Agents may create signing requests only for
        // their own assigned bookings. Finance documents,
        // unrelated payments and other agents' bookings
        // remain unavailable.
        if (RbacService::normalizeRole($request->user()?->role) === 'Agent') {
            abort_unless(
                in_array(
                    $data['document_type'],
                    [
                        'booking_confirmation',
                        'travel_agreement',
                    ],
                    true
                ),
                403,
                'Agents can create only booking confirmations or travel agreements.'
            );

            abort_if(
                filled($data['payment_id'] ?? null)
                || filled($data['booking_receipt_id'] ?? null),
                403,
                'Agents cannot create finance E-Sign documents.'
            );

            abort_unless(
                filled($data['booking_id'] ?? null),
                422,
                'Please select one of your assigned bookings.'
            );

            abort_unless(
                $this->bookingBelongsToViewer(
                    $request,
                    (int) $data['booking_id']
                ),
                403,
                'Agents can create E-Sign only for their assigned bookings.'
            );
        }

        if (blank($data['booking_id'] ?? null) && blank($data['payment_id'] ?? null) && blank($data['booking_receipt_id'] ?? null)) {
            throw ValidationException::withMessages([
                'booking_id' => 'Please select a booking or payment before creating E-Sign.',
            ]);
        }

        $context = $this->pdfs->ensurePdf($this->label($data['document_type']), $data['booking_id'] ?? null, $data['payment_id'] ?? null, $data['booking_receipt_id'] ?? null);
        $booking = $context['booking'];
        $payment = $context['payment'];
        $receipt = $context['receipt'];
        $customerId = $booking->customer_id ?? $payment->customer_id ?? $receipt->customer_id ?? null;
        $recipient = [
            'name' => ($data['recipient_name'] ?? null) ?: ($booking->customer_name ?? $payment->customer_name ?? 'Customer'),
            'email' => ($data['recipient_email'] ?? null) ?: ($booking->customer_email ?? $payment->customer_email ?? null),
        ];
        abort_if(blank($recipient['email']), 422, 'Customer email is required before sending for signature.');

        $document = EsignDocument::create([
            'booking_id' => $booking->id ?? $data['booking_id'] ?? null,
            'customer_id' => $customerId,
            'payment_id' => $payment->id ?? $data['payment_id'] ?? null,
            'booking_receipt_id' => $receipt->id ?? $data['booking_receipt_id'] ?? null,
            'document_type' => $data['document_type'],
            'recipient_name' => $recipient['name'],
            'recipient_email' => $recipient['email'],
            'recipient_note' => $data['recipient_note'] ?? null,
            'status' => 'sent',
            'provider' => 'internal',
            'signing_token' => Str::random(64),
            'token_expires_at' => now()->addDays(14),
            'sent_by' => $request->user()?->id,
            'sent_at' => now(),
            'source_pdf_path' => $context['path'],
        ]);
        $document->update([
            'signing_url' => route('esign.public.sign', $document->signing_token),
            'provider_payload' => ['provider' => 'internal_crm', 'created_at' => now()->toISOString()],
        ]);
        $this->storeAttachments($request, $document);

        $emailResult = null;
        if ((bool) ($data['send_email'] ?? false)) {
            $emailResult = $this->sendDocumentEmail($document->fresh(), $request);
        }

        $this->audit->log($request, 'esign.document.sent', EsignDocument::class, $document->id, null, $document->fresh()->toArray());

        return response()->json([
            'document' => $this->format($document->fresh(), $request),
            'copy_message' => $emailResult['message'] ?? 'Dear '.$recipient['name'].', please review and sign your RR Travels document here: '.route('esign.public.sign', $document->signing_token),
            'email' => $emailResult,
        ], 201);
    }


    public function email(Request $request, EsignDocument $document): JsonResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'esign', 'create'), 403);
        $this->authorizeDocumentAccess($request, $document);

        $result = $this->sendDocumentEmail($document, $request);

        return response()->json([
            'document' => $this->format($document->fresh(), $request),
            'email' => $result,
            'message' => $result['message'],
        ]);
    }

    public function destroy(Request $request, EsignDocument $document): JsonResponse
    {
        abort_unless(in_array($request->user()?->role, ['Super Admin', 'Admin'], true), 403, 'Only Admin and Super Admin can delete e-sign records.');
        $this->authorizeDocumentAccess($request, $document);

        $old = $document->toArray();
        foreach ($document->attachments()->get() as $attachment) {
            if ($attachment->file_path && Storage::disk('local')->exists($attachment->file_path)) {
                Storage::disk('local')->delete($attachment->file_path);
            }
            $attachment->delete();
        }
        foreach ([$document->source_pdf_path, $document->signed_pdf_path] as $path) {
            if ($path && Storage::disk('local')->exists($path)) {
                Storage::disk('local')->delete($path);
            }
        }
        $document->delete();
        $this->audit->log($request, 'esign.document.deleted', EsignDocument::class, $old['id'] ?? null, $old, null);

        return response()->json(['message' => 'E-sign record deleted successfully.']);
    }
    public function void(Request $request, EsignDocument $document): JsonResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'esign', 'update'), 403);
        $this->authorizeDocumentAccess($request, $document);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        $old = $document->toArray();
        $payload = array_merge($document->provider_payload ?? [], ['void' => [
            'reason' => $data['reason'] ?? 'Voided from RR Travels CRM',
            'voided_at' => now()->toISOString(),
            'provider' => $document->provider ?: 'internal',
        ]]);

        if (($document->provider ?? 'internal') === 'docusign' && filled($document->envelope_id)) {
            $payload['void']['docusign'] = $this->docuSign->void($document->envelope_id, $data['reason'] ?? 'Voided from RR Travels CRM');
        }

        $document->update(['status' => 'voided', 'provider_payload' => $payload]);
        $this->audit->log($request, 'esign.document.voided', EsignDocument::class, $document->id, $old, $document->fresh()->toArray());

        return response()->json($this->format($document->fresh(), $request));
    }

    public function publicSign(string $token)
    {
        $document = $this->documentFromToken($token)->load('attachments');
        $completed = in_array($document->status, ['completed', 'signed'], true);

        return view('esign.sign', compact('document', 'completed'));
    }

    public function publicSource(string $token): BinaryFileResponse
    {
        $document = $this->documentFromToken($token);
        abort_if(! $document->source_pdf_path || ! Storage::disk('local')->exists($document->source_pdf_path), 404, 'Document PDF is not available.');

        return response()->file(Storage::disk('local')->path($document->source_pdf_path), ['Content-Type' => 'application/pdf']);
    }

    public function publicDownload(string $token): BinaryFileResponse
    {
        $document = $this->documentFromToken($token, allowCompleted: true);
        abort_if(! $document->signed_pdf_path || ! Storage::disk('local')->exists($document->signed_pdf_path), 404, 'Signed PDF is not available yet.');

        return response()->download(Storage::disk('local')->path($document->signed_pdf_path), 'signed-rr-travels-document.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function publicAttachment(string $token, EsignDocumentAttachment $attachment): BinaryFileResponse
    {
        $document = $this->documentFromToken($token, allowCompleted: true);
        abort_unless((int) $attachment->esign_document_id === (int) $document->id, 404);

        return $this->attachmentResponse($attachment);
    }

    public function publicSubmit(Request $request, string $token)
    {
        $document = $this->documentFromToken($token);
        abort_if(in_array($document->status, ['completed', 'signed'], true), 422, 'This document is already signed.');

        $data = $request->validate([
            'signed_name' => ['required', 'string', 'max:255'],
            'signature_data' => ['required', 'string', 'max:200000'],
            'terms_accepted' => ['accepted'],
        ]);

        $old = $document->toArray();
        $signedPdfPath = $this->pdfs->createSignedPdf($document, $data['signature_data'], $data['signed_name'], (string) $request->ip());
        $document->update([
            'status' => 'completed',
            'completed_at' => now(),
            'signed_name' => $data['signed_name'],
            'signed_ip' => $request->ip(),
            'signed_user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
            'signed_pdf_path' => $signedPdfPath,
            'provider_payload' => array_merge($document->provider_payload ?? [], ['signed' => [
                'provider' => 'internal_crm',
                'signed_at' => now()->toISOString(),
                'ip' => $request->ip(),
            ]]),
        ]);
        $this->audit->log($request, 'esign.document.completed', EsignDocument::class, $document->id, $old, $document->fresh()->toArray());

        return redirect()->route('esign.public.sign', $token);
    }

    public function download(Request $request, EsignDocument $document): BinaryFileResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'esign', 'read'), 403);
        $this->authorizeDocumentAccess($request, $document);

        $path = $document->signed_pdf_path ?: $document->source_pdf_path;
        abort_if(! $path || ! Storage::disk('local')->exists($path), 404, 'Signed document is not available yet.');

        return response()->download(Storage::disk('local')->path($path), 'esign-'.$document->id.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function attachment(Request $request, EsignDocument $document, EsignDocumentAttachment $attachment): BinaryFileResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'esign', 'read'), 403);
        $this->authorizeDocumentAccess($request, $document);
        abort_unless((int) $attachment->esign_document_id === (int) $document->id, 404);

        return $this->attachmentResponse($attachment);
    }

    public function deleteAttachment(Request $request, EsignDocument $document, EsignDocumentAttachment $attachment): JsonResponse
    {
        abort_unless(in_array($request->user()?->role, ['Super Admin', 'Admin'], true), 403, 'Only Admin and Super Admin can delete e-sign attachments.');
        $this->authorizeDocumentAccess($request, $document);
        abort_unless((int) $attachment->esign_document_id === (int) $document->id, 404);

        $old = $attachment->toArray();
        if ($attachment->file_path && Storage::disk('local')->exists($attachment->file_path)) {
            Storage::disk('local')->delete($attachment->file_path);
        }
        $attachment->delete();
        $this->audit->log($request, 'esign.attachment.deleted', EsignDocumentAttachment::class, $old['id'] ?? null, $old, null);

        return response()->json(['message' => 'E-sign attachment deleted successfully.']);
    }

    public function webhook(Request $request): JsonResponse
    {
        $this->verifyWebhook($request);
        $payload = $request->json()->all() ?: $request->all();
        $envelopeId = (string) (data_get($payload, 'data.envelopeId') ?? data_get($payload, 'envelopeId') ?? data_get($payload, 'envelopeSummary.envelopeId'));
        if ($envelopeId === '') {
            return response()->json(['ok' => true, 'message' => 'No envelope id in webhook.'], 202);
        }

        $document = EsignDocument::where('envelope_id', $envelopeId)->first();
        if (! $document) {
            return response()->json(['ok' => true, 'message' => 'Envelope not tracked in CRM.'], 202);
        }

        $status = strtolower((string) (data_get($payload, 'data.envelopeSummary.status') ?? data_get($payload, 'status') ?? 'sent'));
        $updates = ['status' => $status, 'provider_payload' => array_merge($document->provider_payload ?? [], ['webhook' => $payload])];

        if (in_array($status, ['completed', 'signed'], true)) {
            $updates['completed_at'] = now();
            try {
                $updates['signed_pdf_path'] = $this->docuSign->downloadCompletedPdf($envelopeId, 'esign/signed/'.$envelopeId.'.pdf');
            } catch (Throwable $exception) {
                $updates['error_message'] = mb_substr($exception->getMessage(), 0, 2000);
            }
        }

        $document->update($updates);

        return response()->json(['ok' => true]);
    }


    private function sendDocumentEmail(EsignDocument $document, Request $request): array
    {
        $document = $document->fresh();
        $mailer = (string) config('mail.default', config('mail.mailer', 'log'));
        $signingUrl = $document->signing_url ?: route('esign.public.sign', $document->signing_token);
        $message = 'E-Sign link created. Email is not configured yet, please copy link.';
        $updates = [
            'last_email_attempt_at' => now(),
            'last_email_error' => null,
        ];

        if ($mailer === 'log') {
            $updates['last_email_error'] = 'MAIL_MAILER is log. SMTP is not configured yet.';
            $document->update($updates);

            return ['sent' => false, 'mailer' => $mailer, 'message' => $message, 'error' => $updates['last_email_error']];
        }

        try {
            $attachments = $document->attachments()->get();
            Mail::send('emails.esign.signature-link', [
                'document' => $document,
                'signingUrl' => $signingUrl,
                'note' => $document->recipient_note,
                'attachments' => $attachments,
            ], function ($mail) use ($document, $attachments): void {
                $mail->to($document->recipient_email, $document->recipient_name)
                    ->subject('RR Travels document ready for your signature');

                foreach ($attachments as $attachment) {
                    if ($attachment->file_path && Storage::disk('local')->exists($attachment->file_path)) {
                        $mail->attach(Storage::disk('local')->path($attachment->file_path), [
                            'as' => $attachment->original_name,
                            'mime' => $attachment->mime_type ?: null,
                        ]);
                    }
                }
            });

            $document->update([
                'email_sent_at' => now(),
                'email_sent_count' => (int) ($document->email_sent_count ?? 0) + 1,
                'last_email_attempt_at' => now(),
                'last_email_error' => null,
            ]);

            $this->audit->log($request, 'esign.document.email_sent', EsignDocument::class, $document->id, null, $document->fresh()->toArray());

            return ['sent' => true, 'mailer' => $mailer, 'message' => 'E-Sign email sent successfully.'];
        } catch (Throwable $exception) {
            $error = mb_substr($exception->getMessage(), 0, 2000);
            $document->update(array_merge($updates, ['last_email_error' => $error]));

            return ['sent' => false, 'mailer' => $mailer, 'message' => $message, 'error' => $error];
        }
    }

    private function storeAttachments(Request $request, EsignDocument $document): void
    {
        if (! $request->hasFile('attachments') || ! Schema::hasTable('esign_document_attachments')) {
            return;
        }

        foreach ($request->file('attachments', []) as $file) {
            if (! $file || ! $file->isValid()) {
                continue;
            }

            $extension = strtolower((string) $file->getClientOriginalExtension());
            $safeName = Str::slug(pathinfo((string) $file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'attachment';
            $path = $file->storeAs(
                'esign-attachments/'.$document->id,
                $safeName.'-'.Str::random(10).'.'.$extension,
                'local'
            );

            EsignDocumentAttachment::create([
                'esign_document_id' => $document->id,
                'original_name' => mb_substr((string) $file->getClientOriginalName(), 0, 255),
                'file_path' => $path,
                'mime_type' => $file->getMimeType(),
                'file_size' => $file->getSize() ?: 0,
                'uploaded_by' => $request->user()?->id,
            ]);
        }
    }

    private function formattedAttachments(int $documentId, Request $request, ?object $document = null): array
    {
        if (! Schema::hasTable('esign_document_attachments')) {
            return [];
        }

        return EsignDocumentAttachment::query()
            ->where('esign_document_id', $documentId)
            ->oldest('id')
            ->get()
            ->map(function (EsignDocumentAttachment $attachment) use ($documentId, $document, $request): array {
                $token = $document?->signing_token ?? null;
                return [
                    'id' => $attachment->id,
                    'original_name' => $attachment->original_name,
                    'mime_type' => $attachment->mime_type,
                    'file_size' => $attachment->file_size,
                    'download_url' => url('/api/esign/documents/'.$documentId.'/attachments/'.$attachment->id),
                    'public_url' => $token ? route('esign.public.attachment', [$token, $attachment->id]) : null,
                    'can_delete' => in_array($request->user()?->role, ['Super Admin', 'Admin'], true),
                ];
            })
            ->all();
    }

    private function attachmentResponse(EsignDocumentAttachment $attachment): BinaryFileResponse
    {
        abort_if(! $attachment->file_path || ! Storage::disk('local')->exists($attachment->file_path), 404, 'Attachment is not available.');

        $headers = ['Content-Type' => $attachment->mime_type ?: 'application/octet-stream'];
        $disposition = str_starts_with((string) $attachment->mime_type, 'image/') || $attachment->mime_type === 'application/pdf'
            ? 'inline'
            : 'attachment';

        return response()->file(Storage::disk('local')->path($attachment->file_path), array_merge($headers, [
            'Content-Disposition' => $disposition.'; filename="'.str_replace('"', '', $attachment->original_name).'"',
        ]));
    }

    private function publicSettings(Request $request): array
    {
        $settings = array_merge($this->docuSign->configurationStatus(), [
            'provider' => 'internal_crm',
            'internal_enabled' => true,
            'configured' => true,
        ]);
        if ($request->user()?->role !== 'Super Admin') {
            unset($settings['base_url']);
        }

        return $settings;
    }

    private function format(object $document, Request $request): array
    {
        $row = method_exists($document, 'toArray') ? $document->toArray() : (array) $document;
        $row['document_label'] = $this->label((string) $document->document_type);
        $row['download_url'] = url('/api/esign/documents/'.$document->id.'/download');
        $row['signing_url'] = $document->signing_url ?: ($document->signing_token ? route('esign.public.sign', $document->signing_token) : null);
        $row['can_void'] = RbacService::can($request->user()?->role, 'esign', 'update') && ! in_array($document->status, ['completed', 'voided'], true);
        $row['can_delete'] = in_array($request->user()?->role, ['Super Admin', 'Admin'], true);
        $row['can_email'] = RbacService::can($request->user()?->role, 'esign', 'create') && $this->documentBelongsToViewer($request, $document);
        $row['email_status'] = $document->email_sent_at ? 'sent' : (($document->last_email_error ?? null) ? 'not_configured' : 'not_sent');
        $attachments = $this->formattedAttachments((int) $document->id, $request, $document);
        $row['attachment_count'] = count($attachments);
        $row['attachments'] = $attachments;
        $row['can_download'] = filled($document->signed_pdf_path ?? null) || filled($document->source_pdf_path ?? null);
        unset($row['provider_payload']);

        return $row;
    }

    private function authorizeDocumentAccess(Request $request, EsignDocument $document): void
    {
        abort_unless($this->documentBelongsToViewer($request, $document), 403);
    }

    private function bookingBelongsToViewer(Request $request, int $bookingId): bool
    {
        if (RbacService::normalizeRole($request->user()?->role) !== 'Agent') {
            return true;
        }

        return DB::table('bookings')
            ->where('id', $bookingId)
            ->where(function ($owned) use ($request): void {
                $owned
                    ->where(
                        'bookings.agent_name',
                        $request->user()?->name
                    )
                    ->orWhereExists(function ($lead) use ($request): void {
                        $lead
                            ->selectRaw('1')
                            ->from('crm_leads')
                            ->whereColumn(
                                'crm_leads.id',
                                'bookings.lead_id'
                            )
                            ->where(
                                'crm_leads.assigned_agent_id',
                                $request->user()?->id
                            );
                    });
            })
            ->exists();
    }

    private function documentBelongsToViewer(Request $request, object $document): bool
    {
        if (RbacService::normalizeRole($request->user()?->role) !== 'Agent') {
            return true;
        }

        $booking = $document->booking_id
            ? DB::table('bookings')->where('id', $document->booking_id)->first(['id', 'agent_name', 'lead_id'])
            : null;

        if (! $booking) {
            return false;
        }

        if ((string) ($booking->agent_name ?? '') === (string) $request->user()?->name) {
            return true;
        }

        return $booking->lead_id
            ? DB::table('crm_leads')
                ->where('id', $booking->lead_id)
                ->where('assigned_agent_id', $request->user()?->id)
                ->exists()
            : false;
    }

    private function label(string $type): string
    {
        return [
            'booking_confirmation' => 'Booking Confirmation',
            'payment_receipt' => 'Payment Receipt',
            'invoice' => 'Invoice',
            'travel_agreement' => 'Travel Agreement / Terms & Conditions',
        ][$type] ?? ucfirst(str_replace('_', ' ', $type));
    }

    private function resolveBookingId(null|int|string $bookingId, ?string $bookingRef): ?int
    {
        $bookingId = filled($bookingId) ? (int) $bookingId : null;
        $bookingRef = trim((string) $bookingRef);

        if ($bookingId) {
            if (DB::table('bookings')->where('id', $bookingId)->exists()) {
                return $bookingId;
            }

            throw ValidationException::withMessages([
                'booking_id' => 'Booking not found. Please select a booking from the list.',
            ]);
        }

        if ($bookingRef === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $bookingRef) ?: '';
        $normalized = strtoupper($bookingRef);
        $booking = DB::table('bookings')
            ->whereRaw('UPPER(booking_no) = ?', [$normalized])
            ->orWhereRaw('UPPER(booking_no) = ?', ['RR-'.$digits])
            ->when($digits !== '', fn ($query) => $query->orWhere('id', (int) $digits)->orWhere('booking_no', 'like', '%'.$digits.'%'))
            ->orderByDesc('id')
            ->first(['id']);

        if (! $booking) {
            throw ValidationException::withMessages([
                'booking_ref' => 'Booking not found. Please select a booking from the list.',
            ]);
        }

        return (int) $booking->id;
    }

    private function verifyWebhook(Request $request): void
    {
        $secret = config('services.docusign.webhook_secret');
        if (blank($secret)) {
            abort_if(app()->environment('production'), 401, 'DocuSign webhook verification is not configured.');
            return;
        }

        $expected = base64_encode(hash_hmac('sha256', $request->getContent(), (string) $secret, true));
        $given = (string) ($request->header('X-DocuSign-Signature-1') ?: $request->header('X-Docusign-Signature-1'));
        abort_unless(hash_equals($expected, $given), 401, 'Invalid DocuSign webhook signature.');
    }

    private function documentFromToken(string $token, bool $allowCompleted = false): EsignDocument
    {
        $document = EsignDocument::where('signing_token', $token)->firstOrFail();
        abort_if($document->status === 'voided', 410, 'This signing link has been voided.');
        abort_if(! $allowCompleted && $document->token_expires_at && $document->token_expires_at->isPast() && ! in_array($document->status, ['completed', 'signed'], true), 410, 'This signing link has expired.');

        return $document;
    }
}


