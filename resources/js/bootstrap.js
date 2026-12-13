import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

/* RR_FINANCE_BOOKING_NEW_TAB_V3 */
(() => {
    const nativePushState = window.history.pushState.bind(window.history);

    const financeBookingEditorUrl = (url) => {
        if (url === null || url === undefined) return null;

        const target = new URL(String(url), window.location.href);
        const isFinanceBookingEditor = target.origin === window.location.origin
            && target.pathname === '/finance/bookings'
            && (
                target.searchParams.has('booking_id')
                || target.searchParams.get('new_booking') === '1'
            );

        return isFinanceBookingEditor ? target.href : null;
    };

    window.history.pushState = function (state, unused, url) {
        const editorUrl = financeBookingEditorUrl(url);

        if (!editorUrl) {
            return nativePushState(state, unused, url);
        }

        const newTab = window.open(editorUrl, '_blank');

        if (newTab) {
            try {
                newTab.opener = null;
                newTab.focus();
            } catch {
                // Browser opened and isolated the tab.
            }
        } else {
            window.setTimeout(() => {
                window.alert('Browser blocked the new booking tab. Allow pop-ups for crmrrtravels.co.uk and try again.');
            }, 0);
        }

        window.setTimeout(() => {
            window.dispatchEvent(new Event('popstate'));
        }, 0);

        return undefined;
    };
})();

/* RR_AIR_TRAFFIC_RADAR_LOADER_V2 */
(() => {
    const scriptId = 'rr-air-traffic-radar-v2-script';

    if (document.getElementById(scriptId)) return;

    const load = () => {
        if (document.getElementById(scriptId)) return;

        const script = document.createElement('script');
        script.id = scriptId;
        script.src = '/js/rr-air-traffic-radar-v2.js';
        script.defer = true;
        document.head.appendChild(script);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', load, { once: true });
    } else {
        load();
    }
})();

/* RR_ESIGN_RESPONSIVE_TABLE_LOADER_V1 */
(() => {
    const styleId = 'rr-esign-responsive-table-v1-style';

    if (document.getElementById(styleId)) return;

    const stylesheet = document.createElement('link');
    stylesheet.id = styleId;
    stylesheet.rel = 'stylesheet';
    stylesheet.href = '/css/rr-esign-responsive-v1.css';
    document.head.appendChild(stylesheet);
})();
