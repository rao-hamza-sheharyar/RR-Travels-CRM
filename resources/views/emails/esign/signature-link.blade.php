@php
    $bookingNo = $document->booking_no ?? $document->booking?->booking_no ?? null;
    $documentLabel = $document->document_label ?? ucwords(str_replace('_', ' ', (string) $document->document_type));
    $termsUrl = config('document_terms.url', 'https://rrtravels.co.uk/terms-and-conditions/');
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>RR Travels document ready for signature</title>
</head>
<body style="margin:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f1f5f9;padding:28px 12px;">
        <tr><td align="center">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:640px;background:#ffffff;border:1px solid #dbe6ef;border-radius:18px;overflow:hidden;">
                <tr><td style="background:linear-gradient(135deg,#0f172a,#0f766e);padding:28px;color:#ffffff;">
                    <div style="font-size:13px;letter-spacing:.08em;text-transform:uppercase;color:#a7f3d0;">RR Travels E-Sign</div>
                    <h1 style="margin:8px 0 0;font-size:26px;line-height:1.25;">Your document is ready for signature</h1>
                </td></tr>
                <tr><td style="padding:28px;">
                    <p style="font-size:16px;line-height:1.6;margin:0 0 14px;">Dear {{ $document->recipient_name ?: 'Customer' }},</p>
                    <p style="font-size:15px;line-height:1.65;margin:0 0 18px;">Please review and sign your {{ $documentLabel }}{{ $bookingNo ? ' for booking '.$bookingNo : '' }} using the secure RR Travels signing link below.</p>
                    @if($note)
                        <div style="border-left:4px solid #0f766e;background:#ecfeff;padding:12px 14px;border-radius:10px;margin:0 0 18px;color:#155e75;">{{ $note }}</div>
                    @endif
                    <p style="margin:24px 0;text-align:center;">
                        <a href="{{ $signingUrl }}" style="display:inline-block;background:#0f766e;color:#ffffff;text-decoration:none;font-weight:700;padding:14px 22px;border-radius:12px;">Review & Sign Document</a>
                    </p>
                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border:1px solid #e2e8f0;border-radius:14px;margin:18px 0;">
                        <tr><td style="padding:12px 14px;color:#64748b;font-size:12px;text-transform:uppercase;">Document</td><td style="padding:12px 14px;font-weight:700;">{{ $documentLabel }}</td></tr>
                        @if($bookingNo)<tr><td style="padding:12px 14px;color:#64748b;font-size:12px;text-transform:uppercase;border-top:1px solid #e2e8f0;">Booking</td><td style="padding:12px 14px;font-weight:700;border-top:1px solid #e2e8f0;">{{ $bookingNo }}</td></tr>@endif
                    </table>
                    @if(isset($attachments) && $attachments->isNotEmpty())
                        <div style="border:1px solid #e2e8f0;border-radius:14px;margin:18px 0;padding:14px;background:#f8fafc;">
                            <div style="font-size:12px;color:#64748b;text-transform:uppercase;font-weight:700;margin-bottom:8px;">Supporting Documents</div>
                            @foreach($attachments as $attachment)
                                <div style="font-size:14px;line-height:1.6;color:#0f172a;">{{ $attachment->original_name }}</div>
                            @endforeach
                            <div style="font-size:12px;color:#64748b;margin-top:8px;">These files are attached to this email and are also available from the secure signing page.</div>
                        </div>
                    @endif
                    <p style="font-size:13px;line-height:1.6;color:#475569;">By signing, you confirm that you have reviewed the document and agree to RR Travels Terms & Conditions.</p>
                    <p style="font-size:13px;line-height:1.6;"><a href="{{ $termsUrl }}" style="color:#0f766e;font-weight:700;">View Terms & Conditions</a></p>
                    <p style="font-size:13px;color:#64748b;margin-top:24px;">If the button does not work, copy this link into your browser:<br><span style="word-break:break-all;color:#0f766e;">{{ $signingUrl }}</span></p>
                </td></tr>
                <tr><td style="padding:18px 28px;background:#f8fafc;border-top:1px solid #e2e8f0;color:#64748b;font-size:12px;line-height:1.5;">
                    RR Travels CRM • Secure travel document signing<br>
                    Please contact RR Travels if you did not expect this email.
                </td></tr>
            </table>
        </td></tr>
    </table>
</body>
</html>