<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Call Recordings - RR Travels CRM</title>
    <style>
        :root{font-family:Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;color:#0f172a;background:#f4f7fb}
        *{box-sizing:border-box}body{margin:0;background:#f4f7fb}a{color:inherit}.shell{max-width:1500px;margin:0 auto;padding:24px}.top{display:flex;justify-content:space-between;gap:16px;align-items:center;margin-bottom:20px}.title h1{margin:0;font-size:30px}.title p{margin:6px 0 0;color:#64748b}.back{display:inline-flex;padding:11px 16px;border-radius:12px;border:1px solid #cbd5e1;background:#fff;text-decoration:none;font-weight:700}.grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:18px}.card{background:#fff;border:1px solid #dbe4ef;border-radius:18px;padding:18px;box-shadow:0 12px 32px rgba(15,23,42,.06)}.card h2,.card h3{margin:0 0 12px}.metric{font-size:26px;font-weight:800}.muted{color:#64748b}.ok{color:#047857}.bad{color:#b91c1c}.warn{color:#b45309}.panel{display:grid;grid-template-columns:420px 1fr;gap:18px}.field{display:grid;gap:6px;margin-bottom:12px}.field label{font-size:13px;font-weight:800;color:#334155}.field input,.field textarea,.field select{width:100%;border:1px solid #cbd5e1;border-radius:11px;padding:11px 12px;font:inherit;background:#fff}.field textarea{min-height:90px;resize:vertical}.check{display:flex;gap:10px;align-items:flex-start;background:#f8fafc;border:1px solid #dbe4ef;border-radius:12px;padding:12px;margin:12px 0}.check input{margin-top:3px}.btn{border:0;border-radius:11px;padding:11px 15px;font-weight:800;cursor:pointer}.btn-primary{background:#0f766e;color:#fff}.btn-secondary{background:#e2e8f0;color:#0f172a}.btn-danger{background:#fee2e2;color:#991b1b}.btn-warn{background:#fef3c7;color:#92400e}.btn:disabled{opacity:.5;cursor:not-allowed}.notice{padding:13px 15px;border-radius:12px;margin-bottom:14px;display:none}.notice.show{display:block}.notice.info{background:#e0f2fe;color:#075985}.notice.error{background:#fee2e2;color:#991b1b}.toolbar{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px}.toolbar input,.toolbar select{border:1px solid #cbd5e1;border-radius:10px;padding:10px 12px}.table-wrap{overflow:auto;border:1px solid #dbe4ef;border-radius:14px}.table{width:100%;border-collapse:collapse;min-width:1100px}.table th{background:#0f172a;color:#fff;text-align:left;font-size:12px;letter-spacing:.04em;text-transform:uppercase;padding:12px}.table td{padding:12px;border-bottom:1px solid #e2e8f0;vertical-align:top;font-size:14px}.badge{display:inline-flex;border-radius:999px;padding:5px 9px;background:#e2e8f0;font-size:12px;font-weight:800}.badge.stored{background:#d1fae5;color:#065f46}.badge.recording{background:#fee2e2;color:#991b1b}.badge.customer_opted_out{background:#fef3c7;color:#92400e}.badge.privacy_review_required{background:#ede9fe;color:#5b21b6}.actions{display:flex;gap:7px;flex-wrap:wrap}.actions button,.actions a{font-size:12px;padding:7px 9px;border-radius:8px;border:0;text-decoration:none;font-weight:800;cursor:pointer}.privacy{font-size:13px;line-height:1.6;color:#475569}.code{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px;word-break:break-all;background:#f8fafc;padding:7px;border-radius:8px}.empty{text-align:center;padding:30px;color:#64748b}@media(max-width:1100px){.grid{grid-template-columns:repeat(2,1fr)}.panel{grid-template-columns:1fr}}@media(max-width:650px){.shell{padding:14px}.grid{grid-template-columns:1fr}.top{align-items:flex-start;flex-direction:column}}
    </style>
</head>
<body>
<div class="shell">
    <div class="top">
        <div class="title">
            <h1>Telnyx Call Recordings</h1>
            <p>Encrypted storage, caller notice, opt-out, access logging, retention and legal hold.</p>
        </div>
        <a class="back" href="/">Back to CRM</a>
    </div>

    <div id="notice" class="notice"></div>

    <div class="grid">
        <div class="card"><div class="muted">Telnyx</div><div id="telnyxStatus" class="metric">Loading</div></div>
        <div class="card"><div class="muted">Voice</div><div id="voiceStatus" class="metric">Loading</div></div>
        <div class="card"><div class="muted">Recording</div><div id="recordingStatus" class="metric">Loading</div></div>
        <div class="card"><div class="muted">Retention</div><div id="retention" class="metric">—</div></div>
    </div>

    <div class="panel">
        <div class="card">
            <h2>Start recorded call</h2>
            <p class="privacy">Recording starts only after the caller hears the configured notice. The caller can press the opt-out digit to continue without recording.</p>
            <form id="callForm">
                <div class="field"><label for="leadId">CRM Lead ID</label><input id="leadId" type="number" min="1" required placeholder="e.g. 123"></div>
                <div class="field"><label for="callNote">Internal note</label><textarea id="callNote" maxlength="1000" placeholder="Reason for the call"></textarea></div>
                <div class="check">
                    <input id="staffAck" type="checkbox" required>
                    <label for="staffAck">I have read the staff call-recording policy. I understand the customer notice must play before recording and that access is logged.</label>
                </div>
                <button id="startCall" class="btn btn-primary" type="submit">Start privacy-noticed call</button>
            </form>
            <hr style="border:0;border-top:1px solid #e2e8f0;margin:18px 0">
            <h3>Telnyx endpoints</h3>
            <div class="muted">Primary Voice Webhook</div><div id="voiceWebhook" class="code">—</div>
            <div class="muted" style="margin-top:10px">Recording Event Webhook</div><div id="recordingWebhook" class="code">—</div>
            <p class="privacy">Use the primary voice URL on the Voice API Application. The recording URL may be used as an event-specific destination for recording events.</p>
        </div>

        <div class="card">
            <div style="display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap">
                <div><h2 style="margin-bottom:4px">Stored recordings</h2><div id="count" class="muted">Loading</div></div>
                <button class="btn btn-secondary" id="refresh" type="button">Refresh</button>
            </div>
            <div class="toolbar">
                <input id="search" placeholder="Customer, phone or call ID">
                <select id="statusFilter">
                    <option value="">All statuses</option>
                    <option value="stored">Stored</option>
                    <option value="recording">Recording</option>
                    <option value="customer_opted_out">Customer opted out</option>
                    <option value="privacy_review_required">Privacy review required</option>
                    <option value="storage_failed">Storage failed</option>
                </select>
                <button class="btn btn-secondary" id="apply" type="button">Apply</button>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Customer</th><th>Agent</th><th>Status</th><th>Notice</th><th>Started</th><th>Retention</th><th>File</th><th>Actions</th></tr></thead>
                    <tbody id="rows"><tr><td colspan="8" class="empty">Loading recordings…</td></tr></tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<script>
(() => {
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const role = @json(strtolower(str_replace(['-', ' '], '_', (string) (auth()->user()?->role ?? ''))));
    const isAdmin = ['super_admin','admin'].includes(role);
    const q = (id) => document.getElementById(id);
    const esc = (value) => String(value ?? '').replace(/[&<>'"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));
    const date = (value) => value ? new Date(value).toLocaleString('en-GB') : '—';
    const bytes = (value) => !value ? '—' : value < 1048576 ? Math.round(value/1024)+' KB' : (value/1048576).toFixed(1)+' MB';
    const notify = (message, type='info') => { const el=q('notice'); el.className='notice show '+type; el.textContent=message; setTimeout(()=>el.classList.remove('show'),7000); };
    const request = async (url, options={}) => {
        const response = await fetch(url, {credentials:'same-origin',headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf,...(options.headers||{})},...options});
        const data = await response.json().catch(()=>({}));
        if (!response.ok) throw new Error(data.message || 'Request failed with HTTP '+response.status);
        return data;
    };

    async function loadSetup(){
        const data = await request('/api/telnyx/setup');
        q('telnyxStatus').textContent = data.telnyx_enabled ? 'Enabled' : 'Disabled';
        q('telnyxStatus').className = 'metric '+(data.telnyx_enabled?'ok':'warn');
        q('voiceStatus').textContent = data.voice_enabled && data.voice_connection_configured ? 'Ready' : 'Not ready';
        q('voiceStatus').className = 'metric '+(data.voice_enabled && data.voice_connection_configured?'ok':'warn');
        q('recordingStatus').textContent = data.recording_ready ? 'Ready' : 'Disabled';
        q('recordingStatus').className = 'metric '+(data.recording_ready?'ok':'warn');
        q('retention').textContent = data.retention_days+' days';
        q('voiceWebhook').textContent = data.voice_webhook_url;
        q('recordingWebhook').textContent = data.recording_webhook_url;
        q('startCall').disabled = !data.recording_ready;
    }

    async function loadRecordings(){
        const params = new URLSearchParams({per_page:'100'});
        if(q('search').value.trim()) params.set('search',q('search').value.trim());
        if(q('statusFilter').value) params.set('status',q('statusFilter').value);
        const data = await request('/api/call-recordings?'+params.toString());
        q('count').textContent = data.meta.total+' recording record(s)';
        q('rows').innerHTML = data.recordings.length ? data.recordings.map(row => {
            const actions = [];
            if(row.downloaded_at) actions.push(`<a class="btn-secondary" href="/api/call-recordings/${row.id}/download">Download</a>`);
            if(['recording','recording_starting'].includes(row.status)) actions.push(`<button class="btn-warn" data-action="stop" data-id="${row.id}">Stop</button>`);
            if(isAdmin) actions.push(`<button class="btn-secondary" data-action="hold" data-id="${row.id}" data-held="${row.legal_hold?1:0}">${row.legal_hold?'Release hold':'Legal hold'}</button>`);
            if(isAdmin && !row.legal_hold) actions.push(`<button class="btn-danger" data-action="delete" data-id="${row.id}">Delete</button>`);
            return `<tr>
                <td><strong>${esc(row.customer_name || 'Unlinked')}</strong><br><span class="muted">${esc(row.customer_phone || '')}</span></td>
                <td>${esc(row.agent_name || '—')}</td>
                <td><span class="badge ${esc(row.status)}">${esc(row.status)}</span>${row.processing_error?`<div class="bad" style="margin-top:6px;max-width:260px">${esc(row.processing_error)}</div>`:''}</td>
                <td>${row.staff_notice_acknowledged?'Staff acknowledged':'Not acknowledged'}<br>${row.customer_opted_out_at?'<span class="warn">Customer opted out</span>':(row.customer_notice_completed_at?'Customer notified':'Pending')}</td>
                <td>${date(row.recording_started_at || row.created_at)}</td>
                <td>${row.legal_hold?'<strong>Legal hold</strong>':date(row.retention_until)}</td>
                <td>${esc(row.format || '—')} · ${bytes(row.size_bytes)}${row.sha256?`<br><span class="muted">SHA ${esc(row.sha256.slice(0,12))}…</span>`:''}</td>
                <td><div class="actions">${actions.join('') || '—'}</div></td>
            </tr>`;
        }).join('') : '<tr><td colspan="8" class="empty">No recordings found.</td></tr>';
    }

    q('callForm').addEventListener('submit', async (event) => {
        event.preventDefault();
        if(!q('staffAck').checked) return notify('Staff policy acknowledgement is required.','error');
        q('startCall').disabled=true;
        try{
            const data=await request('/api/leads/'+encodeURIComponent(q('leadId').value)+'/recorded-call',{method:'POST',body:JSON.stringify({note:q('callNote').value,staff_notice_acknowledged:true})});
            notify(data.message || 'Recorded call initiated.');
            await loadRecordings();
        }catch(error){notify(error.message,'error');}
        finally{q('startCall').disabled=false;}
    });
    q('refresh').addEventListener('click',loadRecordings);
    q('apply').addEventListener('click',loadRecordings);
    q('rows').addEventListener('click',async(event)=>{
        const button=event.target.closest('button[data-action]'); if(!button)return;
        const id=button.dataset.id, action=button.dataset.action;
        try{
            if(action==='stop') await request(`/api/call-recordings/${id}/stop`,{method:'POST',body:'{}'});
            if(action==='hold'){
                const enabled=button.dataset.held!=='1';
                const reason=enabled?prompt('Reason for legal hold:'):'';
                if(enabled && !reason)return;
                await request(`/api/call-recordings/${id}/legal-hold`,{method:'PATCH',body:JSON.stringify({enabled,reason})});
            }
            if(action==='delete'){
                const reason=prompt('Deletion reason (required):'); if(!reason)return;
                if(!confirm('Permanently delete the local encrypted copy and request deletion of the Telnyx provider copy?'))return;
                await request(`/api/call-recordings/${id}`,{method:'DELETE',body:JSON.stringify({reason,delete_provider_copy:true})});
            }
            notify('Recording updated.'); await loadRecordings();
        }catch(error){notify(error.message,'error');}
    });

    Promise.all([loadSetup(),loadRecordings()]).catch(error=>notify(error.message,'error'));
    setInterval(()=>loadRecordings().catch(()=>{}),30000);
})();
</script>
</body>
</html>
