/* RR_FINANCE_INVOICE_NAVIGATION_V1 */
(() => {
    const invoicePath = '/finance/invoices';
    const nativePushState = window.history.pushState.bind(window.history);
    const nativeReplaceState = window.history.replaceState.bind(window.history);
    const nativeDispatchEvent = window.dispatchEvent.bind(window);
    let invoiceNavigationPending = false;
    let activationRunning = false;

    const isInvoiceButton = (button) => {
        if (!button || !button.matches('[data-testid="finance-sidebar"] .nav-item')) return false;
        return String(button.querySelector('span')?.textContent || button.textContent || '').trim() === 'Invoices';
    };

    document.addEventListener('click', (event) => {
        const button = event.target instanceof Element ? event.target.closest('.nav-item') : null;
        if (isInvoiceButton(button)) {
            invoiceNavigationPending = true;
        }
    }, true);

    window.history.pushState = function (state, unused, url) {
        if (invoiceNavigationPending && url !== null && url !== undefined) {
            const requested = new URL(String(url), window.location.href);
            if (requested.origin === window.location.origin && requested.pathname === '/') {
                const target = new URL(invoicePath, window.location.origin).href;
                return window.location.pathname === invoicePath
                    ? nativeReplaceState(state, unused, target)
                    : nativePushState(state, unused, target);
            }
        }

        return nativePushState(state, unused, url);
    };

    window.dispatchEvent = function (event) {
        if (invoiceNavigationPending && event?.type === 'crm-route-changed') {
            invoiceNavigationPending = false;
            return true;
        }

        return nativeDispatchEvent(event);
    };

    const activateInvoiceView = () => {
        if (window.location.pathname !== invoicePath || activationRunning) return;
        activationRunning = true;

        const activate = () => {
            const buttons = document.querySelectorAll('[data-testid="finance-sidebar"] .nav-item');
            const invoiceButton = Array.from(buttons).find(isInvoiceButton);
            if (!invoiceButton) return false;

            if (!invoiceButton.classList.contains('active')) {
                invoiceNavigationPending = true;
                invoiceButton.click();
            }

            activationRunning = false;
            return true;
        };

        if (activate()) return;

        const observer = new MutationObserver(() => {
            if (activate()) observer.disconnect();
        });
        observer.observe(document.documentElement, { childList: true, subtree: true });

        window.setTimeout(() => {
            observer.disconnect();
            activationRunning = false;
        }, 10000);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => window.setTimeout(activateInvoiceView, 0), { once: true });
    } else {
        window.setTimeout(activateInvoiceView, 0);
    }

    window.addEventListener('popstate', () => window.setTimeout(activateInvoiceView, 0));
})();
