(() => {
    'use strict';

    const bootstrapScript = document.currentScript;
    const primaryUrl = bootstrapScript?.dataset.telnyxSdkPrimary || '';
    const fallbackUrl = bootstrapScript?.dataset.telnyxSdkFallback || '';
    const phoneUrl = bootstrapScript?.dataset.telnyxPhoneSrc || '/js/telnyx-global-phone.js';
    const audioConstraints = {
        echoCancellation: true,
        noiseSuppression: true,
        autoGainControl: true,
        channelCount: 1,
    };

    const ensureAudioElement = (id, muted) => {
        let element = document.getElementById(id);
        if (!(element instanceof HTMLAudioElement)) {
            element = document.createElement('audio');
            element.id = id;
            element.autoplay = true;
            element.playsInline = true;
            element.preload = 'auto';
            element.style.display = 'none';
            document.body.appendChild(element);
        }

        element.muted = muted;
        element.defaultMuted = muted;
        element.volume = muted ? 0 : 1;

        return element;
    };

    const installAudioBridge = constructor => {
        if (constructor.__rrTravelsAudioWrapped) return constructor;

        const WrappedTelnyxRTC = function (...args) {
            const client = new constructor(...args);
            const remoteAudio = ensureAudioElement('rr-telnyx-remote-audio', false);
            const localAudio = ensureAudioElement('rr-telnyx-local-audio', true);

            client.remoteElement = remoteAudio;
            client.localElement = localAudio;
            window.__rrTelnyxClient = client;
            window.__rrTelnyxAudio = {remoteAudio, localAudio};

            client.on?.('telnyx.notification', notification => {
                const activeCall = notification?.call;
                if (!activeCall) return;

                if (!activeCall.__rrTravelsAudioPatched && typeof activeCall.answer === 'function') {
                    const originalAnswer = activeCall.answer.bind(activeCall);
                    activeCall.answer = params => {
                        remoteAudio.muted = false;
                        remoteAudio.volume = 1;
                        remoteAudio.play().catch(() => {});

                        return originalAnswer({
                            audio: audioConstraints,
                            remoteElement: remoteAudio,
                            localElement: localAudio,
                            ...(params && typeof params === 'object' ? params : {}),
                        });
                    };
                    activeCall.__rrTravelsAudioPatched = true;
                }

                const state = String(activeCall.state || '').toLowerCase();
                if (['active', 'answered', 'held', 'early'].includes(state)) {
                    remoteAudio.muted = false;
                    remoteAudio.volume = 1;
                    remoteAudio.play().catch(() => {});
                }
            });

            return client;
        };

        WrappedTelnyxRTC.prototype = constructor.prototype;
        Object.setPrototypeOf(WrappedTelnyxRTC, constructor);
        Object.defineProperty(WrappedTelnyxRTC, '__rrTravelsAudioWrapped', {value: true});
        Object.defineProperty(WrappedTelnyxRTC, '__rrTravelsOriginal', {value: constructor});

        return WrappedTelnyxRTC;
    };

    const resolveConstructor = () => {
        const candidates = [
            window.TelnyxRTC,
            window.TelnyxWebRTC?.TelnyxRTC,
            window.TelnyxWebRTC?.default,
            window.telnyxWebRTC?.TelnyxRTC,
            window.telnyx?.TelnyxRTC,
        ];

        return candidates.find(candidate => typeof candidate === 'function') || null;
    };

    const exposeConstructor = () => {
        const constructor = resolveConstructor();
        if (!constructor) return false;

        window.TelnyxRTC = installAudioBridge(constructor);
        return true;
    };

    const loadScript = src => new Promise((resolve, reject) => {
        if (!src) {
            reject(new Error('Missing script URL.'));
            return;
        }

        const element = document.createElement('script');
        element.src = src;
        element.async = true;
        element.referrerPolicy = 'strict-origin-when-cross-origin';
        element.onload = () => resolve();
        element.onerror = () => reject(new Error(`Unable to load ${src}`));
        document.head.appendChild(element);
    });

    const loadPhone = async () => {
        if (document.querySelector('script[data-rr-telnyx-phone-app="1"]')) return;

        const element = document.createElement('script');
        element.src = phoneUrl;
        element.async = true;
        element.dataset.rrTelnyxPhoneApp = '1';
        document.body.appendChild(element);
    };

    const boot = async () => {
        if (!exposeConstructor()) {
            const urls = [...new Set([primaryUrl, fallbackUrl].filter(Boolean))];

            for (const url of urls) {
                try {
                    await loadScript(url);
                    if (exposeConstructor()) break;
                } catch (_) {
                    // Try the next official CDN. The phone UI still loads if both fail.
                }
            }
        }

        await loadPhone();
    };

    boot().catch(() => loadPhone());
})();
