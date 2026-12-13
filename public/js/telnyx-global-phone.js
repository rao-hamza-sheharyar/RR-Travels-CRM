(() => {
    'use strict';

    const rootId = 'rr-global-phone';
    if (document.getElementById(rootId)) return;

    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const tabId = (crypto.randomUUID?.() || `${Date.now()}-${Math.random()}`);
    const channel = 'rr-travels-telnyx-phone-v1';
    const bus = 'BroadcastChannel' in window ? new BroadcastChannel(channel) : null;
    const enabledKey = 'rr_telnyx_phone_enabled';
    const desiredKey = 'rr_telnyx_phone_presence';
    const leaseKey = 'rr_telnyx_phone_owner';
    const originalTitle = document.title;

    let payload = null;
    let rtc = null;
    let call = null;
    let owner = false;
    let lockRelease = null;
    let leaseTimer = null;
    let heartbeatTimer = null;
    let pollTimer = null;
    let titleTimer = null;
    let toneTimer = null;
    let audioContext = null;
    let muted = false;
    let connecting = false;
    let authenticated = false;
    let lastState = 'offline';

    const html = `
      <div id="${rootId}">
        <div class="rr-phone-panel" id="rr-phone-panel" aria-live="polite">
          <div class="rr-phone-head">
            <div><div class="rr-phone-title">RR Travels Phone</div><div class="rr-phone-sub" id="rr-phone-sub">Checking CRM session…</div></div>
            <button class="rr-phone-close" id="rr-phone-close" aria-label="Close">×</button>
          </div>
          <div class="rr-phone-status"><span class="rr-phone-dot" id="rr-phone-dot"></span><strong id="rr-phone-status">Offline</strong></div>
          <div class="rr-phone-enable" id="rr-phone-enable">
            Enable calling once and allow microphone plus desktop notifications. After that the phone reconnects automatically whenever this CRM is open.
            <div class="rr-phone-row"><button class="rr-phone-btn good" id="rr-phone-enable-button">Enable calling</button></div>
          </div>
          <div class="rr-phone-call" id="rr-phone-call">
            <div class="rr-phone-caller" id="rr-phone-caller">Incoming customer call</div>
            <div class="rr-phone-meta" id="rr-phone-meta"></div>
            <div class="rr-phone-owner" id="rr-phone-owner"></div>
            <div class="rr-phone-row">
              <button class="rr-phone-btn good" id="rr-phone-answer">Answer</button>
              <button class="rr-phone-btn bad" id="rr-phone-reject">Reject</button>
              <button class="rr-phone-btn secondary" id="rr-phone-mute" disabled>Mute</button>
              <button class="rr-phone-btn bad" id="rr-phone-hangup" disabled>Hang up</button>
            </div>
          </div>
          <div id="rr-phone-controls" class="rr-phone-section rr-phone-hidden">
            <div class="rr-phone-row">
              <button class="rr-phone-btn good" id="rr-phone-available">Available</button>
              <button class="rr-phone-btn secondary" id="rr-phone-offline">Go offline</button>
            </div>
          </div>
          <div id="rr-phone-transfer-section" class="rr-phone-section rr-phone-hidden">
            <label class="rr-phone-label" for="rr-phone-transfer-target">Assisted transfer</label>
            <select class="rr-phone-select" id="rr-phone-transfer-target"><option value="">Select available agent</option></select>
            <div class="rr-phone-row"><button class="rr-phone-btn" id="rr-phone-transfer">Ring selected agent</button></div>
            <div class="rr-phone-note">Your customer stays connected to you while the other agent rings. Your leg ends only after the transfer succeeds.</div>
          </div>
          <div class="rr-phone-message" id="rr-phone-message"></div>
          <div class="rr-phone-note">Calls work while at least one CRM tab remains open and the computer is awake with internet connected.</div>
        </div>
        <button class="rr-phone-toggle" id="rr-phone-toggle" data-state="offline" aria-label="Open RR Travels phone">☎</button>
      </div>`;
    document.body.insertAdjacentHTML('beforeend', html);

    const $ = id => document.getElementById(id);
    const ui = {
        panel: $('rr-phone-panel'), toggle: $('rr-phone-toggle'), close: $('rr-phone-close'),
        sub: $('rr-phone-sub'), dot: $('rr-phone-dot'), status: $('rr-phone-status'),
        enable: $('rr-phone-enable'), enableButton: $('rr-phone-enable-button'), controls: $('rr-phone-controls'),
        call: $('rr-phone-call'), caller: $('rr-phone-caller'), meta: $('rr-phone-meta'), owner: $('rr-phone-owner'),
        answer: $('rr-phone-answer'), reject: $('rr-phone-reject'), mute: $('rr-phone-mute'), hangup: $('rr-phone-hangup'),
        available: $('rr-phone-available'), offline: $('rr-phone-offline'), transferSection: $('rr-phone-transfer-section'),
        transferTarget: $('rr-phone-transfer-target'), transfer: $('rr-phone-transfer'), message: $('rr-phone-message'),
    };

    const desiredPresence = () => localStorage.getItem(desiredKey) || 'available';
    const phoneEnabled = () => localStorage.getItem(enabledKey) === '1';

    const setMessage = (text = '', error = false) => {
        ui.message.textContent = text;
        ui.message.classList.toggle('error', error);
    };

    const api = async (url, options = {}) => {
        const response = await fetch(url, {
            credentials: 'same-origin',
            ...options,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf,
                ...(options.headers || {}),
            },
        });
        const body = await response.json().catch(() => ({}));
        if (!response.ok) {
            const error = new Error(body.message || `Request failed with HTTP ${response.status}`);
            error.status = response.status;
            throw error;
        }
        return body;
    };

    const broadcast = (type, detail = {}) => bus?.postMessage({type, detail, from: tabId, at: Date.now()});

    const callState = value => String(value || '').toLowerCase();
    const ringing = value => ['ringing', 'early', 'trying', 'requesting'].includes(callState(value));
    const active = value => ['active', 'answered', 'held'].includes(callState(value));
    const ended = value => ['hangup', 'destroy', 'purge', 'done', 'ended'].includes(callState(value));

    const render = (remote = null) => {
        const endpoint = payload?.endpoint;
        const state = remote?.callState || callState(call?.state) || endpoint?.status || 'offline';
        lastState = state;
        ui.toggle.dataset.state = ringing(state) ? 'ringing' : active(state) ? 'busy' : state;
        ui.dot.className = `rr-phone-dot ${ringing(state) ? 'ringing' : active(state) ? 'busy' : state}`;
        ui.status.textContent = ringing(state) ? 'Incoming call' : active(state) ? 'On call' : state.replaceAll('_', ' ');
        ui.sub.textContent = owner ? 'Phone connected in this tab' : authenticated ? 'Phone shared across CRM tabs' : 'Waiting for CRM login';

        const ready = !!endpoint && endpoint.active && endpoint.endpoint_type === 'webrtc';
        ui.enable.classList.toggle('rr-phone-hidden', phoneEnabled() && ready);
        ui.controls.classList.toggle('rr-phone-hidden', !phoneEnabled() || !ready);

        const context = remote?.context || payload?.current_call_context;
        const showCall = ringing(state) || active(state) || !!context;
        ui.call.classList.toggle('show', showCall);
        ui.answer.disabled = !ringing(state);
        ui.reject.disabled = !ringing(state);
        ui.mute.disabled = !active(state);
        ui.hangup.disabled = !active(state);
        ui.mute.textContent = muted ? 'Unmute' : 'Mute';

        if (showCall) {
            const customer = context?.customer;
            ui.caller.textContent = customer?.name || context?.customer_phone || 'Incoming customer call';
            ui.meta.textContent = [context?.customer_phone, customer?.destination, customer?.stage].filter(Boolean).join(' · ');
            ui.owner.textContent = context?.owner?.name
                ? `Customer owner: ${context.owner.name}`
                : 'Customer owner: Unassigned or caller not matched';
        }

        const canTransfer = active(state) && context?.session_uuid;
        ui.transferSection.classList.toggle('rr-phone-hidden', !canTransfer);
        if (payload?.transfer_targets) fillTargets(payload.transfer_targets);
    };

    const fillTargets = targets => {
        const selected = ui.transferTarget.value;
        ui.transferTarget.innerHTML = '<option value="">Select available agent</option>' + (targets || [])
            .filter(row => row.available)
            .map(row => `<option value="${Number(row.user_id)}">${escapeHtml(row.name)}</option>`).join('');
        if ([...ui.transferTarget.options].some(option => option.value === selected)) ui.transferTarget.value = selected;
    };

    const escapeHtml = value => String(value || '').replace(/[&<>'"]/g, character => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[character]));

    const startAlert = context => {
        ui.panel.classList.add('open');
        startTone();
        if (!titleTimer) {
            let flip = false;
            titleTimer = setInterval(() => { document.title = (flip = !flip) ? '☎ Incoming RR Travels call' : originalTitle; }, 750);
        }
        if ('Notification' in window && Notification.permission === 'granted') {
            const name = context?.customer?.name || context?.customer_phone || 'Customer';
            const notification = new Notification('Incoming RR Travels call', {body: `${name}${context?.owner?.name ? ` · Owner: ${context.owner.name}` : ''}`, tag: 'rr-travels-incoming-call', requireInteraction: true});
            notification.onclick = () => { window.focus(); ui.panel.classList.add('open'); notification.close(); };
        }
    };

    const stopAlert = () => {
        if (toneTimer) clearInterval(toneTimer);
        toneTimer = null;
        if (audioContext) audioContext.suspend().catch(() => {});
        if (titleTimer) clearInterval(titleTimer);
        titleTimer = null;
        document.title = originalTitle;
    };

    const beep = () => {
        try {
            audioContext ||= new (window.AudioContext || window.webkitAudioContext)();
            audioContext.resume();
            const oscillator = audioContext.createOscillator();
            const gain = audioContext.createGain();
            oscillator.frequency.value = 740;
            gain.gain.setValueAtTime(.0001, audioContext.currentTime);
            gain.gain.exponentialRampToValueAtTime(.14, audioContext.currentTime + .03);
            gain.gain.exponentialRampToValueAtTime(.0001, audioContext.currentTime + .45);
            oscillator.connect(gain).connect(audioContext.destination);
            oscillator.start(); oscillator.stop(audioContext.currentTime + .48);
        } catch (_) {}
    };
    const startTone = () => { if (!toneTimer) { beep(); toneTimer = setInterval(beep, 1500); } };

    const heartbeat = async status => {
        if (!authenticated || !payload?.endpoint) return;
        try {
            const result = await api('/api/telnyx/agent-phone/heartbeat', {method: 'POST', body: JSON.stringify({status})});
            payload.endpoint = result.endpoint;
            render();
            broadcast('status', {endpoint: result.endpoint, callState: call?.state || null, context: payload.current_call_context});
        } catch (error) {
            if (error.status !== 401) setMessage(error.message, true);
        }
    };

    const scheduleHeartbeat = () => {
        clearInterval(heartbeatTimer);
        const seconds = Math.max(15, Number(payload?.heartbeat_seconds || 25));
        heartbeatTimer = setInterval(() => { if (owner && rtc) heartbeat(desiredPresence()); }, seconds * 1000);
    };

    const disconnect = async (markOffline = false) => {
        stopAlert();
        if (markOffline && authenticated && payload?.endpoint) await heartbeat('offline');
        try { call?.hangup?.(); } catch (_) {}
        call = null;
        try { rtc?.disconnect?.(); } catch (_) {}
        rtc = null; connecting = false;
        clearInterval(heartbeatTimer); heartbeatTimer = null;
        render();
    };

    const connect = async () => {
        if (!owner || rtc || connecting || !phoneEnabled() || desiredPresence() === 'offline') return;
        if (!payload?.enabled || !payload?.endpoint?.active || payload.endpoint.endpoint_type !== 'webrtc') return;
        if (typeof window.TelnyxRTC !== 'function') { setMessage('Telnyx WebRTC SDK did not load.', true); return; }

        connecting = true;
        try {
            const token = await api('/api/telnyx/agent-phone/token', {method: 'POST', body: '{}'});
            rtc = new window.TelnyxRTC({login_token: token.token, debug: false, enableCallReports: true});
            rtc
                .on('telnyx.ready', async () => {
                    connecting = false;
                    setMessage('Browser phone connected.');
                    await heartbeat(desiredPresence());
                    scheduleHeartbeat();
                    broadcast('status', {endpoint: payload.endpoint, callState: null, context: payload.current_call_context});
                })
                .on('telnyx.error', error => { setMessage(error?.message || 'Telnyx WebRTC error.', true); })
                .on('telnyx.notification', async notification => {
                    if (notification?.type !== 'callUpdate' || !notification.call) return;
                    call = notification.call;
                    const state = callState(call.state);
                    await refreshStatus(false);
                    const detail = {callState: state, context: payload?.current_call_context};
                    broadcast('call', detail);
                    render(detail);
                    if (ringing(state)) startAlert(detail.context);
                    if (active(state) || ended(state)) stopAlert();
                    if (ended(state)) { call = null; muted = false; await heartbeat(desiredPresence()); }
                });
            rtc.connect();
            setMessage('Connecting browser phone…');
        } catch (error) {
            connecting = false; rtc = null;
            setMessage(error.message, true);
        }
    };

    const executeCallCommand = command => {
        try {
            if (!call) throw new Error('No active browser call in the owner tab.');
            if (command === 'answer') call.answer();
            if (command === 'reject' || command === 'hangup') call.hangup();
            if (command === 'mute') {
                if (typeof call.toggleAudioMute === 'function') call.toggleAudioMute();
                else if (muted && typeof call.unmuteAudio === 'function') call.unmuteAudio();
                else if (!muted && typeof call.muteAudio === 'function') call.muteAudio();
                muted = !muted;
            }
            if (command === 'answer' || command === 'reject') stopAlert();
            broadcast('call', {callState: call?.state || (command === 'hangup' ? 'ended' : lastState), context: payload?.current_call_context, muted});
            render();
        } catch (error) { broadcast('error', {message: error.message}); }
    };

    const command = name => owner ? executeCallCommand(name) : broadcast('command', {name});

    const refreshStatus = async (allowConnect = true) => {
        try {
            payload = await api('/api/telnyx/global-phone/status');
            authenticated = true;
            render();
            if (allowConnect && phoneEnabled()) { await ensureOwner(); await connect(); }
        } catch (error) {
            if (error.status === 401 || error.status === 419) {
                authenticated = false; payload = null;
                if (rtc) disconnect(false);
                render();
            } else {
                setMessage(error.message, true);
            }
        }
    };

    const acquireFallbackLease = () => {
        const now = Date.now();
        let lease = {};
        try { lease = JSON.parse(localStorage.getItem(leaseKey) || '{}'); } catch (_) {}
        if (lease.id && lease.id !== tabId && Number(lease.expires || 0) > now) return false;
        localStorage.setItem(leaseKey, JSON.stringify({id: tabId, expires: now + 12000}));
        try { lease = JSON.parse(localStorage.getItem(leaseKey) || '{}'); } catch (_) {}
        if (lease.id !== tabId) return false;
        owner = true;
        clearInterval(leaseTimer);
        leaseTimer = setInterval(() => localStorage.setItem(leaseKey, JSON.stringify({id: tabId, expires: Date.now() + 12000})), 4000);
        return true;
    };

    const ensureOwner = async () => {
        if (owner || !phoneEnabled() || !authenticated) return owner;
        if (navigator.locks?.request) {
            navigator.locks.request('rr-travels-telnyx-webrtc', {ifAvailable: true}, async lock => {
                if (!lock) return;
                owner = true; render(); await connect();
                await new Promise(resolve => { lockRelease = resolve; });
                owner = false; lockRelease = null; render();
            });
            await new Promise(resolve => setTimeout(resolve, 60));
            return owner;
        }
        return acquireFallbackLease();
    };

    const releaseOwner = () => {
        if (!owner) return;
        if (lockRelease) lockRelease();
        if (leaseTimer) clearInterval(leaseTimer);
        leaseTimer = null;
        try {
            const lease = JSON.parse(localStorage.getItem(leaseKey) || '{}');
            if (lease.id === tabId) localStorage.removeItem(leaseKey);
        } catch (_) {}
        owner = false;
    };

    const enableCalling = async () => {
        try {
            setMessage('Requesting browser permissions…');
            const stream = await navigator.mediaDevices.getUserMedia({audio: true});
            stream.getTracks().forEach(track => track.stop());
            if ('Notification' in window && Notification.permission === 'default') await Notification.requestPermission();
            localStorage.setItem(enabledKey, '1');
            localStorage.setItem(desiredKey, 'available');
            await refreshStatus(false);
            if (!payload?.endpoint) throw new Error('Your Telnyx WebRTC endpoint has not been provisioned yet.');
            await ensureOwner(); await connect();
            render();
        } catch (error) { setMessage(error.message, true); }
    };

    const setPresence = async status => {
        localStorage.setItem(desiredKey, status);
        if (status === 'offline') {
            await heartbeat('offline');
            if (owner) await disconnect(false);
            setMessage('Phone is offline.');
        } else {
            await ensureOwner(); await connect();
            if (owner && rtc) await heartbeat('available');
            setMessage('Phone is available.');
        }
        broadcast('presence', {status}); render();
    };

    const transfer = async () => {
        const target = Number(ui.transferTarget.value || 0);
        const session = payload?.current_call_context?.session_uuid;
        if (!target || !session) { setMessage('Select an available agent first.', true); return; }
        ui.transfer.disabled = true;
        try {
            await api('/api/telnyx/global-phone/transfer', {method: 'POST', body: JSON.stringify({session_uuid: session, target_user_id: target})});
            setMessage('Target agent is ringing. You remain connected until they answer.');
        } catch (error) { setMessage(error.message, true); }
        finally { ui.transfer.disabled = false; await refreshStatus(false); }
    };

    bus?.addEventListener('message', event => {
        const message = event.data || {};
        if (message.from === tabId) return;
        if (message.type === 'command' && owner) executeCallCommand(message.detail?.name);
        if (message.type === 'call' || message.type === 'status') {
            if (message.detail?.context && payload) payload.current_call_context = message.detail.context;
            if (message.detail?.endpoint && payload) payload.endpoint = message.detail.endpoint;
            render(message.detail);
            if (ringing(message.detail?.callState)) startAlert(message.detail.context);
            if (active(message.detail?.callState) || ended(message.detail?.callState)) stopAlert();
        }
        if (message.type === 'error') setMessage(message.detail?.message || 'Phone command failed.', true);
        if (message.type === 'presence') render();
    });

    ui.toggle.addEventListener('click', () => ui.panel.classList.toggle('open'));
    ui.close.addEventListener('click', () => ui.panel.classList.remove('open'));
    ui.enableButton.addEventListener('click', enableCalling);
    ui.answer.addEventListener('click', () => command('answer'));
    ui.reject.addEventListener('click', () => command('reject'));
    ui.mute.addEventListener('click', () => command('mute'));
    ui.hangup.addEventListener('click', () => command('hangup'));
    ui.available.addEventListener('click', () => setPresence('available'));
    ui.offline.addEventListener('click', () => setPresence('offline'));
    ui.transfer.addEventListener('click', transfer);

    window.addEventListener('storage', event => {
        if ([enabledKey, desiredKey, leaseKey].includes(event.key)) { render(); if (!owner) ensureOwner().then(connect); }
    });
    window.addEventListener('pagehide', () => { if (owner) { disconnect(false); releaseOwner(); } });
    window.addEventListener('online', () => refreshStatus());

    // GLOBAL_PHONE_POLLING_OPTIMIZATION_V1_1
    document.addEventListener(
        'visibilitychange',
        () => {
            if (
                document.visibilityState
                    === 'visible'
            ) {
                refreshStatus();
            }
        }
    );

    window.addEventListener('offline', () => { setMessage('Internet connection is offline.', true); render({callState: 'offline'}); });

    refreshStatus();

    pollTimer =
        setInterval(
            () => {
                if (
                    owner
                    || document.visibilityState
                        === 'visible'
                ) {
                    refreshStatus();
                }
            },
            15000
        );
})();
