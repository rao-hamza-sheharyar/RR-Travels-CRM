/* RR_FINANCE_CLIENT_BOOKINGS_GUARD_V2 */
(() => {
    const nativeFetch = window.fetch.bind(window);
    const baseBookingsPath = '/finance/bookings';
    const allBookingsPath = '/finance/bookings/all';
    let routeObserver = null;
    let activationTimer = null;

    const normalizeIssues = (value) => {
        if (Array.isArray(value)) {
            return value.filter((item) => item !== null && item !== undefined).map((item) => String(item));
        }

        if (typeof value === 'string' && value.trim() !== '') {
            try {
                const parsed = JSON.parse(value);
                if (Array.isArray(parsed)) {
                    return parsed.filter((item) => item !== null && item !== undefined).map((item) => String(item));
                }
            } catch {
                // Plain text is still a valid single reconciliation warning.
            }

            return [value];
        }

        return [];
    };

    const normalizeRow = (row, index) => {
        const safe = row && typeof row === 'object' && !Array.isArray(row) ? row : {};

        return {
            ...safe,
            id: safe.id ?? `finance-booking-${index}`,
            reconciliation_issues: normalizeIssues(safe.reconciliation_issues),
        };
    };

    const normalizePayload = (payload) => {
        const nested = payload && typeof payload === 'object' && !Array.isArray(payload) ? payload.data : null;
        const rawRows = Array.isArray(payload)
            ? payload
            : Array.isArray(nested)
                ? nested
                : Array.isArray(nested?.data)
                    ? nested.data
                    : [];
        const rawMeta = payload && typeof payload === 'object' && !Array.isArray(payload)
            ? (payload.meta || nested?.meta)
            : null;
        const rawQuality = payload && typeof payload === 'object' && !Array.isArray(payload)
            ? (payload.data_quality || nested?.data_quality)
            : null;
        const rows = rawRows.map(normalizeRow);

        return {
            data: rows,
            meta: rawMeta && typeof rawMeta === 'object' && !Array.isArray(rawMeta)
                ? rawMeta
                : { page: 1, per_page: rows.length || 25, total: rows.length, last_page: 1 },
            data_quality: rawQuality && typeof rawQuality === 'object' && !Array.isArray(rawQuality)
                ? rawQuality
                : null,
        };
    };

    window.fetch = async function (...args) {
        const response = await nativeFetch(...args);
        let requestUrl = '';

        try {
            const target = args[0] instanceof Request ? args[0].url : String(args[0] || '');
            requestUrl = new URL(target, window.location.origin).pathname;
        } catch {
            return response;
        }

        if (requestUrl !== '/api/finance/bookings' || !response.ok) {
            return response;
        }

        const contentType = response.headers.get('content-type') || '';
        if (!contentType.includes('application/json')) {
            return response;
        }

        try {
            const payload = await response.clone().json();
            const normalized = normalizePayload(payload);
            const headers = new Headers(response.headers);
            headers.delete('content-length');
            headers.delete('content-encoding');

            return new Response(JSON.stringify(normalized), {
                status: response.status,
                statusText: response.statusText,
                headers,
            });
        } catch {
            return response;
        }
    };

    const shouldDefaultToAll = () => {
        if (window.location.pathname !== baseBookingsPath) return false;

        const params = new URLSearchParams(window.location.search);
        return !params.has('booking_id') && params.get('new_booking') !== '1';
    };

    const findAllButton = () => Array.from(document.querySelectorAll('.inquiry-actions button'))
        .find((button) => String(button.textContent || '').trim().toLowerCase() === 'all');

    const activateAllBookings = () => {
        if (!shouldDefaultToAll()) return false;

        const allButton = findAllButton();
        if (!allButton) return false;

        if (allButton.classList.contains('active')) {
            window.history.replaceState({}, '', allBookingsPath);
            return true;
        }

        allButton.click();
        return true;
    };

    const stopRouteWatcher = () => {
        if (routeObserver) {
            routeObserver.disconnect();
            routeObserver = null;
        }
        if (activationTimer) {
            window.clearTimeout(activationTimer);
            activationTimer = null;
        }
    };

    const ensureAllBookingsDefault = () => {
        stopRouteWatcher();
        if (!shouldDefaultToAll()) return;

        if (activateAllBookings()) return;

        routeObserver = new MutationObserver(() => {
            if (activateAllBookings()) stopRouteWatcher();
        });
        routeObserver.observe(document.documentElement, { childList: true, subtree: true });
        activationTimer = window.setTimeout(stopRouteWatcher, 10000);
    };

    const scheduleDefault = () => window.setTimeout(ensureAllBookingsDefault, 0);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', scheduleDefault, { once: true });
    } else {
        scheduleDefault();
    }

    window.addEventListener('popstate', scheduleDefault);
    window.addEventListener('crm-route-changed', scheduleDefault);
})();
