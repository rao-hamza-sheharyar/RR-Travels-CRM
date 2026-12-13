(() => {
    'use strict';

    if (window.__rrTelnyxCsrfRecoveryInstalled) return;
    window.__rrTelnyxCsrfRecoveryInstalled = true;

    const nativeFetch = window.fetch.bind(window);
    const telnyxApiPath = '/api/telnyx/';
    let refreshPromise = null;

    const requestUrl = input => {
        if (typeof input === 'string') return new URL(input, window.location.href);
        if (input instanceof URL) return input;
        if (input instanceof Request) return new URL(input.url, window.location.href);
        return null;
    };

    const currentToken = () => document.querySelector('meta[name="csrf-token"]')?.content?.trim() || '';

    const withFreshToken = (options = {}, token = currentToken()) => {
        const headers = new Headers(options.headers || {});
        if (token) headers.set('X-CSRF-TOKEN', token);
        headers.set('Accept', 'application/json');
        return {...options, headers};
    };

    const refreshToken = async () => {
        if (refreshPromise) return refreshPromise;

        refreshPromise = (async () => {
            const response = await nativeFetch(window.location.pathname + window.location.search, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    Accept: 'text/html,application/xhtml+xml',
                    'X-RR-CSRF-REFRESH': '1',
                },
            });

            if (response.status === 401 || response.redirected && /\/login(?:$|[?#])/.test(response.url)) {
                throw new Error('CRM session expired. Refresh the page and sign in again.');
            }

            if (!response.ok) {
                throw new Error(`Could not refresh CRM security token (HTTP ${response.status}).`);
            }

            const html = await response.text();
            const documentCopy = new DOMParser().parseFromString(html, 'text/html');
            const token = documentCopy.querySelector('meta[name="csrf-token"]')?.content?.trim() || '';
            if (!token) throw new Error('CRM security token was not returned. Refresh the page and sign in again.');

            const liveMeta = document.querySelector('meta[name="csrf-token"]');
            if (liveMeta) liveMeta.setAttribute('content', token);
            return token;
        })().finally(() => {
            refreshPromise = null;
        });

        return refreshPromise;
    };

    window.fetch = async (input, options = {}) => {
        const url = requestUrl(input);
        const isTelnyxRequest = url
            && url.origin === window.location.origin
            && url.pathname.startsWith(telnyxApiPath);

        if (!isTelnyxRequest) return nativeFetch(input, options);

        const firstResponse = await nativeFetch(input, withFreshToken(options));
        if (firstResponse.status !== 419 || options.__rrCsrfRetried) return firstResponse;

        const token = await refreshToken();
        return nativeFetch(input, withFreshToken({...options, __rrCsrfRetried: true}, token));
    };
})();
