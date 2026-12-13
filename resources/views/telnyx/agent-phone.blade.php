<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>RR Travels Agent Phone</title>
    <style>
        :root{color-scheme:dark;--bg:#07111f;--panel:#0f1c2e;--line:#263750;--text:#f3f7ff;--muted:#9aabc1;--good:#36d399;--warn:#fbbf24;--bad:#fb7185;--blue:#60a5fa}*{box-sizing:border-box}body{margin:0;background:linear-gradient(135deg,#07111f,#0a1730);font-family:Inter,ui-sans-serif,system-ui,sans-serif;color:var(--text)}main{width:min(1120px,94vw);margin:36px auto}.header{display:flex;justify-content:space-between;gap:16px;align-items:center;margin-bottom:24px}.header h1{margin:0;font-size:30px}.header p{margin:6px 0 0;color:var(--muted)}.grid{display:grid;grid-template-columns:repeat(12,1fr);gap:18px}.card{grid-column:span 6;background:rgba(15,28,46,.96);border:1px solid var(--line);border-radius:18px;padding:20px;box-shadow:0 18px 55px rgba(0,0,0,.25)}.card.full{grid-column:1/-1}.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}.status{display:inline-flex;align-items:center;gap:8px;border:1px solid var(--line);padding:7px 11px;border-radius:999px;color:var(--muted)}.dot{width:9px;height:9px;border-radius:50%;background:var(--warn)}.dot.good{background:var(--good)}.dot.bad{background:var(--bad)}button{border:0;border-radius:11px;padding:11px 15px;font-weight:700;cursor:pointer;background:var(--blue);color:#061121}button.secondary{background:#1d2d45;color:var(--text);border:1px solid var(--line)}button.good{background:var(--good)}button.bad{background:var(--bad);color:#2a0710}button:disabled{opacity:.45;cursor:not-allowed}.label{font-size:12px;text-transform:uppercase;letter-spacing:.1em;color:var(--muted);margin-bottom:6px}.value{font-size:18px;font-weight:700;word-break:break-word}.stack{display:grid;gap:15px}.notice{border:1px solid #5f4a12;background:#2a230b;padding:14px;border-radius:13px;color:#fde68a}.incoming{display:none;border:1px solid #2563eb;background:#0b2552;padding:16px;border-radius:14px}.incoming.show{display:block}.log{height:230px;overflow:auto;background:#07101d;border:1px solid var(--line);border-radius:12px;padding:12px;font-family:ui-monospace,monospace;font-size:12px;color:#cbd5e1;white-space:pre-wrap}.sessions{width:100%;border-collapse:collapse;font-size:13px}.sessions th,.sessions td{text-align:left;padding:10px;border-bottom:1px solid var(--line)}.sessions th{color:var(--muted)}a{color:#93c5fd}@media(max-width:760px){.card{grid-column:1/-1}.header{align-items:flex-start;flex-direction:column}}
    </style>
    <script src="{{ config('telnyx.contact_center.webrtc_sdk_url') }}"></script>
</head>
<body>
<main>
    <div class="header">
        <div>
            <h1>RR Travels Agent Phone</h1>
            <p>{{ auth()->user()->name }} · Telnyx WebRTC / SIP contact-centre console</p>
        </div>
        <a href="/">Return to CRM</a>
    </div>

    <div class="grid">
        <section class="card">
            <div class="stack">
                <div>
                    <div class="label">Phone status</div>
                    <span class="status"><span id="statusDot" class="dot"></span><span id="phoneStatus">Loading…</span></span>
                </div>
                <div>
                    <div class="label">Endpoint</div>
                    <div id="endpointValue" class="value">—</div>
                </div>
                <div class="row">
                    <button id="connectButton">Connect WebRTC</button>
                    <button id="availableButton" class="good">Go available</button>
                    <button id="offlineButton" class="secondary">Go offline</button>
                </div>
            </div>
        </section>

        <section class="card">
            <div class="stack">
                <div>
                    <div class="label">Recording policy</div>
                    <div id="policyStatus" class="value">Loading…</div>
                </div>
                <div class="notice">Customers hear the approved recording notice before recording. Pressing 9 continues the call without recording.</div>
                <button id="policyButton" class="secondary">Acknowledge staff recording policy</button>
            </div>
        </section>

        <!-- CRM_OUTBOUND_DIALER_V2 -->
        <section class="card full">
            <div class="stack">
                <div>
                    <div class="label">
                        Call customer from CRM
                    </div>

                    <div class="row">
                        <input
                            id="dialNumber"
                            type="tel"
                            autocomplete="tel"
                            placeholder="+447700900000"
                            style="flex:1;min-width:260px;border:1px solid var(--line);border-radius:11px;padding:12px 14px;background:#07101d;color:var(--text);font-size:16px"
                        >

                        <button
                            id="dialButton"
                            class="good"
                            type="button"
                            disabled
                        >
                            Call customer
                        </button>
                    </div>

                    <p
                        id="dialHint"
                        style="margin:10px 0 0;color:var(--muted)"
                    >
                        Connect WebRTC before calling.
                    </p>
                </div>
            </div>
        </section>

        <section class="card full">
            <div id="incomingPanel" class="incoming">
                <strong>Incoming RR Travels call</strong>
                <p id="incomingText">A customer call is ringing.</p>
                <div class="row">
                    <button id="answerButton" class="good">Answer</button>
                    <button id="rejectButton" class="bad">Reject</button>
                </div>
            </div>
            <div class="row" style="margin-top:16px">
                <button id="muteButton" class="secondary" disabled>Mute</button>
                <button id="hangupButton" class="bad" disabled>Hang up</button>
                <span id="callState" class="status">No active call</span>
            </div>
            <audio id="remoteMedia" autoplay playsinline></audio>
        </section>

        <section class="card full">
            <div class="label">Recent call sessions</div>
            <div style="overflow:auto">
                <table class="sessions">
                    <thead><tr><th>Time</th><th>Direction</th><th>Customer</th><th>Agent</th><th>Status</th><th>Recording</th></tr></thead>
                    <tbody id="sessionsBody"><tr><td colspan="6">Loading…</td></tr></tbody>
                </table>
            </div>
        </section>

        <section class="card full">
            <div class="label">Phone diagnostics</div>
            <div id="log" class="log"></div>
        </section>
    </div>
</main>
<script>
(() => {
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const elements = Object.fromEntries([
        'statusDot','phoneStatus','endpointValue','connectButton','availableButton','offlineButton',
        'policyStatus','policyButton','incomingPanel','incomingText','answerButton','rejectButton',
        'muteButton','hangupButton','callState','dialNumber','dialButton','dialHint','sessionsBody','log'
    ].map(id => [id, document.getElementById(id)]));

    let statusPayload = null;
    let rtcClient = null;
    let currentCall = null;
    let heartbeatTimer = null;
    let desiredPresence = 'offline';
    let muted = false;
    let rtcReady = false;

    const crmCallQuery =
        new URLSearchParams(window.location.search);

    const requestedNumber =
        crmCallQuery.get('number') || '';

    const requestedLeadId =
        crmCallQuery.get('lead_id') || '';

    const requestedConversationId =
        crmCallQuery.get('conversation_id') || '';

    if (requestedNumber) {
        elements.dialNumber.value =
            requestedNumber;

        elements.dialHint.textContent =
            `Ready to call ${requestedNumber} `
            + 'after WebRTC connects.';
    }

    const log = (message, detail = null) => {
        const time = new Date().toLocaleTimeString();
        elements.log.textContent += `[${time}] ${message}${detail ? ` ${JSON.stringify(detail)}` : ''}\n`;
        elements.log.scrollTop = elements.log.scrollHeight;
    };

    const api = async (url, options = {}) => {
        const response = await fetch(url, {
            credentials: 'same-origin',
            ...options,
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf,
                ...(options.headers || {}),
            },
        });
        const payload = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(payload.message || `Request failed with HTTP ${response.status}`);
        return payload;
    };

    const renderStatus = payload => {
        statusPayload = payload;
        const endpoint = payload.endpoint;
        elements.endpointValue.textContent = endpoint
            ? `${endpoint.endpoint_type.toUpperCase()} · ${endpoint.sip_uri || 'not provisioned'}`
            : 'No endpoint configured';
        const status = endpoint?.status || 'offline';
        elements.phoneStatus.textContent = status;
        elements.statusDot.className = `dot ${status === 'available' ? 'good' : status === 'offline' ? 'bad' : ''}`;
        elements.policyStatus.textContent = payload.recording_policy_acknowledged ? 'Acknowledged' : 'Acknowledgement required';
        elements.policyButton.disabled = !!payload.recording_policy_acknowledged || !endpoint;
        elements.connectButton.disabled = !endpoint || endpoint.endpoint_type !== 'webrtc' || !!rtcClient;
        elements.availableButton.disabled = !endpoint || (endpoint.endpoint_type === 'webrtc' && !rtcClient);
        elements.dialButton.disabled =
            !rtcReady
            || !payload.recording_policy_acknowledged
            || !elements.dialNumber.value.trim()
            || !!currentCall;
    };

    const loadStatus = async () => {
        try { renderStatus(await api('/api/telnyx/agent-phone/status')); }
        catch (error) { log(error.message); }
    };

    const loadSessions = async () => {
        try {
            const payload = await api('/api/telnyx/call-sessions?limit=30');
            elements.sessionsBody.innerHTML = payload.sessions.length ? payload.sessions.map(session => `
                <tr>
                    <td>${new Date(session.created_at).toLocaleString()}</td>
                    <td>${session.direction}</td>
                    <td>${session.customer_name || session.customer_phone || 'Unknown'}</td>
                    <td>${session.agent_name || 'Unassigned'}</td>
                    <td>${session.status}</td>
                    <td>${session.recording_requested ? (session.customer_opted_out ? 'Opted out' : 'Requested') : 'No'}</td>
                </tr>`).join('') : '<tr><td colspan="6">No call sessions yet.</td></tr>';
        } catch (error) { log(error.message); }
    };

    const heartbeat = async status => {
        desiredPresence = status;
        try {
            const payload = await api('/api/telnyx/agent-phone/heartbeat', {
                method: 'POST', body: JSON.stringify({status}),
            });
            renderStatus({...statusPayload, endpoint: payload.endpoint});
        } catch (error) { log(error.message); }
    };

    const scheduleHeartbeat = () => {
        clearInterval(heartbeatTimer);
        const seconds = Math.max(15, statusPayload?.heartbeat_seconds || 25);
        heartbeatTimer = setInterval(() => heartbeat(desiredPresence), seconds * 1000);
    };

    const updateCallUi = call => {
        const state = call?.state || 'unknown';
        elements.callState.textContent = state;
        const direction = String(
            call?.direction || ''
        ).toLowerCase();

        const ringing =
            state === 'ringing'
            && direction !== 'outbound';
        elements.incomingPanel.classList.toggle('show', ringing);
        elements.answerButton.disabled = !ringing;
        elements.rejectButton.disabled = !ringing;
        elements.muteButton.disabled = !call || ringing;
        elements.hangupButton.disabled = !call;
        if (['hangup','destroy','purge','done'].includes(state)) {
            currentCall = null;
            elements.incomingPanel.classList.remove('show');
            elements.muteButton.disabled = true;
            elements.hangupButton.disabled = true;
            elements.callState.textContent = 'No active call';
            elements.dialButton.disabled =
                !rtcReady
                || !statusPayload
                    ?.recording_policy_acknowledged
                || !elements.dialNumber
                    .value.trim();

            elements.dialHint.textContent =
                rtcReady
                    ? 'Ready for another call.'
                    : 'Connect WebRTC before calling.';
            muted = false;
            elements.muteButton.textContent = 'Mute';
            loadSessions();
        }
    };

    const connectWebrtc = async () => {
        try {
            const TelnyxRTC = window.TelnyxWebRTC?.TelnyxRTC || window.TelnyxRTC;
            if (typeof TelnyxRTC !== 'function') throw new Error('Telnyx WebRTC SDK did not load.');
            const tokenPayload = await api('/api/telnyx/agent-phone/token', {method:'POST', body:'{}'});
            rtcClient = new TelnyxRTC({
                login_token: tokenPayload.token,
                debug: false,
                enableCallReports: true,
            });
            rtcClient.remoteElement = 'remoteMedia';
            rtcClient
                .on('telnyx.ready', async () => {
                    log('WebRTC phone connected.');
                    await heartbeat('available');
                    scheduleHeartbeat();
                    elements.connectButton.disabled = true;
                    rtcReady = true;

                    elements.dialButton.disabled =
                        !statusPayload
                            ?.recording_policy_acknowledged
                        || !elements.dialNumber
                            .value.trim();

                    elements.dialHint.textContent =
                        statusPayload
                            ?.recording_policy_acknowledged
                            ? (
                                elements.dialNumber
                                    .value.trim()
                                    ? 'WebRTC connected. Ready to call.'
                                    : 'Enter a customer phone number.'
                            )
                            : (
                                'Acknowledge the recording '
                                + 'policy before calling.'
                            );
                })
                .on('telnyx.error', error => log('Telnyx WebRTC error', error))
                .on('telnyx.notification', notification => {
                    if (notification?.type !== 'callUpdate' || !notification.call) return;
                    currentCall = notification.call;
                    elements.incomingText.textContent = `Call state: ${currentCall.state}`;
                    updateCallUi(currentCall);
                    log('Call update', {state: currentCall.state, direction: currentCall.direction});
                });
            rtcClient.connect();
            log('Connecting WebRTC phone…');
        } catch (error) {
            rtcClient = null;
            log(error.message);
        }
    };

    const normaliseE164 = value => {
        const raw = String(value || '').trim();
        const digits = raw.replace(/\D+/g, '');

        if (!digits) {
            throw new Error(
                'Enter a valid customer phone number.'
            );
        }

        return `+${digits}`;
    };

    const makeOutboundCall = () => {
        try {
            if (!rtcClient || !rtcReady) {
                throw new Error(
                    'Connect WebRTC before calling.'
                );
            }

            if (
                !statusPayload
                    ?.recording_policy_acknowledged
            ) {
                throw new Error(
                    'Acknowledge the recording policy '
                    + 'before calling.'
                );
            }

            if (currentCall) {
                throw new Error(
                    'Finish the current call before '
                    + 'starting another.'
                );
            }

            const destinationNumber =
                normaliseE164(
                    elements.dialNumber.value
                );

            const callerNumber =
                normaliseE164(
                    statusPayload
                        ?.outbound_caller_number
                    || '+442046206160'
                );

            const customHeaders = [];

            if (requestedLeadId) {
                customHeaders.push({
                    name: 'X-CRM-Lead-ID',
                    value: String(requestedLeadId),
                });
            }

            if (requestedConversationId) {
                customHeaders.push({
                    name: 'X-CRM-Conversation-ID',
                    value: String(
                        requestedConversationId
                    ),
                });
            }

            currentCall = rtcClient.newCall({
                destinationNumber,
                callerNumber,
                callerName: 'RR Travels',
                audio: true,
                trickleIce: true,
                prefetchIceCandidates: true,
                customHeaders,
            });

            elements.dialButton.disabled = true;

            elements.dialHint.textContent =
                `Calling ${destinationNumber}...`;

            updateCallUi(currentCall);

            log('Outbound CRM call started.', {
                destinationNumber,
                callerNumber,

                leadId:
                    requestedLeadId || null,

                conversationId:
                    requestedConversationId || null,
            });
        } catch (error) {
            elements.dialHint.textContent =
                error?.message
                || 'Call could not be started.';

            log(elements.dialHint.textContent);
        }
    };

    elements.dialNumber.addEventListener(
        'input',
        () => {
            elements.dialButton.disabled =
                !rtcReady
                || !statusPayload
                    ?.recording_policy_acknowledged
                || !elements.dialNumber
                    .value.trim()
                || !!currentCall;
        }
    );

    elements.dialButton.addEventListener(
        'click',
        makeOutboundCall
    );

    elements.connectButton.addEventListener('click', connectWebrtc);
    elements.availableButton.addEventListener('click', () => heartbeat('available').then(scheduleHeartbeat));
    elements.offlineButton.addEventListener('click', () => heartbeat('offline'));
    elements.policyButton.addEventListener('click', async () => {
        try {
            await api('/api/telnyx/agent-phone/recording-policy', {
                method:'POST', body:JSON.stringify({accepted:true}),
            });
            log('Recording policy acknowledged.');
            await loadStatus();
        } catch (error) { log(error.message); }
    });
    elements.answerButton.addEventListener('click', () => {
        try { currentCall?.answer(); elements.incomingPanel.classList.remove('show'); }
        catch (error) { log(error.message); }
    });
    elements.rejectButton.addEventListener('click', () => {
        try { currentCall?.hangup(); }
        catch (error) { log(error.message); }
    });
    elements.hangupButton.addEventListener('click', () => {
        try { currentCall?.hangup(); }
        catch (error) { log(error.message); }
    });
    elements.muteButton.addEventListener('click', () => {
        try {
            if (typeof currentCall?.toggleAudioMute === 'function') currentCall.toggleAudioMute();
            else if (muted) currentCall?.unmuteAudio?.();
            else currentCall?.muteAudio?.();
            muted = !muted;
            elements.muteButton.textContent = muted ? 'Unmute' : 'Mute';
        } catch (error) { log(error.message); }
    });

    window.addEventListener('beforeunload', () => {
        try { rtcClient?.disconnect(); } catch (_) {}
    });

    Promise.all([loadStatus(), loadSessions()]).then(() => log('Agent phone console ready.'));
    setInterval(loadSessions, 30000);
})();
</script>
</body>
</html>
