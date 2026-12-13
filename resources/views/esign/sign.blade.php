<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>RR Travels E-Sign</title>
    <style>
        :root { color-scheme: light; --navy:#0f172a; --teal:#0f766e; --cyan:#22d3ee; --gold:#f8c14a; --line:#d8e2ea; --muted:#64748b; }
        * { box-sizing: border-box; }
        body { margin:0; min-height:100vh; font-family:Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif; background: radial-gradient(circle at 15% 12%, rgba(34,211,238,.25), transparent 28%), radial-gradient(circle at 85% 10%, rgba(248,193,74,.18), transparent 26%), linear-gradient(135deg,#07111f,#0f766e 58%,#083344); color:#0f172a; padding:26px; }
        .shell { width:min(1080px,100%); margin:0 auto; animation: rise .45s ease-out both; }
        @keyframes rise { from { opacity:0; transform:translateY(16px); } to { opacity:1; transform:translateY(0); } }
        .hero { color:#fff; display:flex; align-items:center; justify-content:space-between; gap:18px; margin-bottom:18px; }
        .brand { display:flex; align-items:center; gap:14px; }
        .brand img { width:64px; height:64px; object-fit:contain; background:#fff; border-radius:16px; padding:6px; box-shadow:0 12px 30px rgba(2,6,23,.25); }
        .brand p { margin:0; color:#a7f3d0; font-size:13px; text-transform:uppercase; letter-spacing:.1em; font-weight:800; }
        .brand h1 { margin:4px 0 0; font-size:clamp(28px,4vw,42px); line-height:1.05; }
        .secure-badge { border:1px solid rgba(255,255,255,.25); background:rgba(255,255,255,.12); color:#fff; border-radius:999px; padding:10px 14px; font-weight:800; backdrop-filter:blur(10px); }
        .panel { background:rgba(255,255,255,.97); border:1px solid rgba(255,255,255,.55); border-radius:24px; box-shadow:0 28px 90px rgba(2,6,23,.34); overflow:hidden; }
        .panel-head { padding:24px; border-bottom:1px solid var(--line); display:flex; align-items:center; justify-content:space-between; gap:18px; background:linear-gradient(180deg,#fff,#f8fafc); }
        .panel-head h2 { margin:0; font-size:clamp(24px,3vw,34px); }
        .panel-head p { margin:6px 0 0; color:var(--muted); }
        main { padding:24px; display:grid; gap:18px; }
        .grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:14px; }
        .card { border:1px solid var(--line); border-radius:18px; padding:18px; background:#f8fafc; transition:transform .18s ease, box-shadow .18s ease; }
        .card:hover { transform:translateY(-2px); box-shadow:0 12px 30px rgba(15,23,42,.08); }
        .card span { display:block; font-size:12px; color:var(--muted); text-transform:uppercase; letter-spacing:.06em; margin-bottom:8px; font-weight:800; }
        .notice { padding:16px 18px; border-radius:16px; background:#ecfeff; border:1px solid #a5f3fc; color:#155e75; font-weight:700; }
        .error { padding:16px 18px; border-radius:16px; background:#fef2f2; border:1px solid #fecaca; color:#991b1b; font-weight:700; }
        .document-actions { display:flex; gap:10px; flex-wrap:wrap; }
        .supporting-documents { border:1px solid var(--line); border-radius:18px; padding:18px; background:#fff; display:grid; gap:12px; }
        .supporting-documents h2 { margin:0; color:var(--teal); font-size:20px; }
        .supporting-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); gap:12px; }
        .supporting-item { border:1px solid #e2e8f0; border-radius:16px; padding:13px; background:#f8fafc; display:grid; gap:8px; text-decoration:none; color:var(--navy); transition:transform .16s ease, box-shadow .16s ease; }
        .supporting-item:hover { transform:translateY(-2px); box-shadow:0 12px 28px rgba(15,23,42,.08); }
        .supporting-item img { width:100%; height:120px; object-fit:cover; border-radius:12px; background:#e2e8f0; }
        .supporting-item span { color:var(--muted); font-size:12px; overflow-wrap:anywhere; }
        .button, button { border:0; border-radius:14px; padding:13px 18px; font-weight:900; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; transition:transform .16s ease, box-shadow .16s ease; }
        .button:hover, button:hover { transform:translateY(-1px); }
        .primary { background:linear-gradient(135deg,var(--teal),#0891b2); color:#fff; box-shadow:0 12px 28px rgba(15,118,110,.24); }
        .secondary { background:#e2e8f0; color:var(--navy); }
        label { display:grid; gap:8px; font-weight:800; color:var(--navy); }
        input[type="text"] { width:100%; padding:14px 15px; border-radius:14px; border:1px solid var(--line); font:inherit; outline:none; transition:border-color .18s ease, box-shadow .18s ease; }
        input[type="text"]:focus { border-color:var(--teal); box-shadow:0 0 0 4px rgba(15,118,110,.12); }
        canvas { width:100%; height:240px; border:2px dashed #8bb8b4; border-radius:18px; background:#fff; touch-action:none; display:block; }
        .terms-check { display:flex; gap:10px; align-items:flex-start; padding:14px 16px; border:1px solid var(--line); border-radius:16px; background:#fff; font-weight:700; }
        .terms-check input { margin-top:3px; width:18px; height:18px; accent-color:var(--teal); }
        .terms-check a { color:var(--teal); font-weight:900; }
        .actions { display:flex; gap:10px; flex-wrap:wrap; justify-content:flex-end; }
        .done { text-align:center; padding:52px 24px; }
        .done h1 { margin:0 0 10px; font-size:clamp(28px,4vw,44px); }
        .document-terms { border:1px solid var(--line); border-radius:18px; padding:18px; background:#fff; }
        .document-terms h2 { margin:0 0 10px; color:var(--teal); font-size:20px; }
        .document-terms ol { margin:10px 0 0 20px; padding:0; }
        .document-terms li { margin-bottom:8px; color:#334155; font-size:13px; line-height:1.45; }
        .terms-complete a, .terms-complete span { color:var(--teal); font-weight:900; overflow-wrap:anywhere; }
        .submit-loading { opacity:.75; pointer-events:none; }
        @media (max-width:720px) { body { padding:14px; } .hero, .panel-head { align-items:flex-start; flex-direction:column; } main { padding:16px; } .actions { justify-content:stretch; } .button, button { width:100%; } }

        /* ESIGN_INLINE_DOCUMENT_V2 */
        .esign-inline-document {
            margin: 20px 0 28px;
            overflow: hidden;
            border: 1px solid #d7e1e8;
            border-radius: 16px;
            background: #fff;
        }

        .esign-inline-document-head {
            display: flex;
            flex-direction: column;
            gap: 5px;
            padding: 16px 18px;
            border-bottom: 1px solid #d7e1e8;
            background: #f8fafc;
        }

        .esign-inline-document-head strong {
            color: #17324a;
            font-size: 17px;
        }

        .esign-inline-document-head span {
            color: #64748b;
            font-size: 13px;
        }

        .esign-inline-document-frame {
            display: block;
            width: 100%;
            height: 1500px;
            border: 0;
            background: #fff;
        }

        @media (max-width: 720px) {
            .esign-inline-document-frame {
                height: 950px;
            }
        }

    </style>
</head>
<body>
    <section class="shell">
        <div class="hero">
            <div class="brand">
                <img src="/images/rr-travels-logo.jpeg" alt="RR Travels">
                <div><p>RR Travels E-Sign</p><h1>Secure Travel Documents</h1></div>
            </div>
            <div class="secure-badge">Secure CRM signing link</div>
        </div>
        <section class="panel">
            <div class="panel-head">
                <div>
                    <h2>{{ $completed ? 'Document Signed' : 'Review & Sign Document' }}</h2>
                    <p>{{ $document->document_type ? ucwords(str_replace('_', ' ', $document->document_type)) : 'Travel document' }} for {{ $document->recipient_name }}</p>
                </div>
            </div>
            @if($completed)
                <div class="done">
                    <h1>Thank you, {{ $document->signed_name ?? $document->recipient_name }}.</h1>
                    <p>Your signed document has been saved securely in RR Travels CRM.</p>
                    @if($document->signed_pdf_path)
                        <a class="button primary" href="{{ route('esign.public.download', $document->signing_token) }}">Download signed PDF</a>
                    @endif
                </div>
            @else
                <main>
                    @if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
                    <div class="grid">
                        <div class="card"><span>Recipient</span><strong>{{ $document->recipient_name }}</strong><br>{{ $document->recipient_email }}</div>
                        <div class="card"><span>Status</span><strong>{{ ucfirst($document->status) }}</strong><br>Awaiting customer signature</div>
                        <div class="card"><span>Expires</span><strong>{{ optional($document->token_expires_at)->format('d M Y H:i') }}</strong><br>Contact RR Travels if expired</div>
                    </div>
                    <div class="notice">Please review the document, accept the Terms & Conditions, then sign in the box using your finger or mouse.</div>
                    <div class="document-actions">{{-- ESIGN_INLINE_DOCUMENT_V2 --}}
<section class="esign-inline-document">
    <div class="esign-inline-document-head">
        <strong>Booking & Payment Details</strong>
        <span>Please review the complete document before signing below.</span>
    </div>

    <iframe
        class="esign-inline-document-frame"
        src="{{ route('esign.public.source', $document->signing_token) }}#toolbar=0&navpanes=0&view=FitH"
        title="RR Travels Booking Document"
        loading="eager"
    ></iframe>
</section></div>
                    @if($document->attachments->isNotEmpty())
                        <section class="supporting-documents">
                            <h2>Supporting Documents</h2>
                            <p style="margin:0;color:var(--muted);">Review attached flight itineraries, booking details, passport copies, or supplier documents before signing.</p>
                            <div class="supporting-grid">
                                @foreach($document->attachments as $attachment)
                                    @php($isImage = str_starts_with((string) $attachment->mime_type, 'image/'))
                                    <a class="supporting-item" href="{{ route('esign.public.attachment', [$document->signing_token, $attachment->id]) }}" target="_blank" rel="noreferrer">
                                        @if($isImage)<img src="{{ route('esign.public.attachment', [$document->signing_token, $attachment->id]) }}" alt="{{ $attachment->original_name }}">@endif
                                        <strong>{{ $attachment->original_name }}</strong>
                                        <span>{{ strtoupper(pathinfo($attachment->original_name, PATHINFO_EXTENSION)) }} - {{ number_format(($attachment->file_size ?? 0) / 1024, 1) }} KB</span>
                                    </a>
                                @endforeach
                            </div>
                        </section>
                    @endif
                    {{-- Terms are already included in the booking document above. --}}
                    <form method="POST" action="{{ route('esign.public.submit', $document->signing_token) }}" id="sign-form">
                        @csrf
                        <label>Customer full name<input type="text" name="signed_name" value="{{ old('signed_name', $document->recipient_name) }}" maxlength="255" required></label>
                        <label>Signature<canvas id="signature-pad" width="900" height="260" aria-label="Signature pad"></canvas></label>
                        <label class="terms-check"><input type="checkbox" name="terms_accepted" value="1" required><span>I have reviewed and agree to the <a href="https://rrtravels.co.uk/terms-and-conditions/" target="_blank" rel="noreferrer">RR Travels Terms & Conditions</a>.</span></label>
                        <input type="hidden" name="signature_data" id="signature-data">
                        <div class="actions"><button class="secondary" type="button" id="clear-signature">Clear signature</button><button class="primary" type="submit" id="submit-signature">I agree and sign</button></div>
                    </form>
                </main>
            @endif
        </section>
    </section>
    <script>
        const canvas = document.getElementById('signature-pad');
        if (canvas) {
            const ctx = canvas.getContext('2d');
            let drawing = false;
            let signed = false;
            ctx.lineWidth = 4; ctx.lineCap = 'round'; ctx.strokeStyle = '#0f172a';
            const point = (event) => { const rect = canvas.getBoundingClientRect(); const touch = event.touches && event.touches[0]; const source = touch || event; return { x:(source.clientX-rect.left)*(canvas.width/rect.width), y:(source.clientY-rect.top)*(canvas.height/rect.height) }; };
            const start = (event) => { event.preventDefault(); drawing = true; signed = true; const p = point(event); ctx.beginPath(); ctx.moveTo(p.x, p.y); };
            const move = (event) => { if (!drawing) return; event.preventDefault(); const p = point(event); ctx.lineTo(p.x, p.y); ctx.stroke(); };
            const end = () => { drawing = false; };
            ['mousedown','touchstart'].forEach((name) => canvas.addEventListener(name, start, { passive:false }));
            ['mousemove','touchmove'].forEach((name) => canvas.addEventListener(name, move, { passive:false }));
            ['mouseup','mouseleave','touchend','touchcancel'].forEach((name) => canvas.addEventListener(name, end));
            document.getElementById('clear-signature').addEventListener('click', () => { ctx.clearRect(0,0,canvas.width,canvas.height); signed = false; });
            document.getElementById('sign-form').addEventListener('submit', (event) => {
                if (!signed) { event.preventDefault(); alert('Please sign in the signature box before submitting.'); return; }
                document.getElementById('signature-data').value = canvas.toDataURL('image/png');
                document.getElementById('submit-signature').textContent = 'Submitting...';
                document.getElementById('sign-form').classList.add('submit-loading');
            });
        }
    </script>
</body>
</html>