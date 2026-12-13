/* RR_FINANCE_CLIENT_BOOKINGS_RESCUE_V3 */
(() => {
    const errorText = 'Unable to load this finance section. Please refresh or contact admin.';
    const isListPage = () => {
        if (!window.location.pathname.startsWith('/finance/bookings')) return false;
        const params = new URLSearchParams(window.location.search);
        return !params.has('booking_id') && params.get('new_booking') !== '1';
    };

    const escapeHtml = (value) => String(value ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');

    const money = new Intl.NumberFormat('en-GB', {
        style: 'currency',
        currency: 'GBP',
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

    const normalizeRows = (payload) => {
        if (Array.isArray(payload)) return payload;
        if (Array.isArray(payload?.data)) return payload.data;
        if (Array.isArray(payload?.data?.data)) return payload.data.data;
        return [];
    };

    const normalizeMeta = (payload, rows) => {
        const meta = payload?.meta || payload?.data?.meta;
        if (meta && typeof meta === 'object' && !Array.isArray(meta)) return meta;
        return { page: 1, last_page: 1, total: rows.length };
    };

    const findFailureNode = () => Array.from(document.querySelectorAll('div, p, span'))
        .find((node) => String(node.textContent || '').trim() === errorText);

    const state = {
        status: 'all',
        page: 1,
        search: '',
        loading: false,
        rows: [],
        meta: { page: 1, last_page: 1, total: 0 },
        error: '',
        root: null,
    };

    const listUrl = () => {
        const params = new URLSearchParams({
            status: state.search.trim() ? 'search' : state.status,
            page: String(state.page),
            per_page: '25',
        });
        if (state.search.trim()) params.set('search', state.search.trim());
        return `/api/finance/bookings?${params.toString()}`;
    };

    const openEditor = (bookingId = null) => {
        const params = new URLSearchParams();
        if (bookingId) params.set('booking_id', String(bookingId));
        else params.set('new_booking', '1');
        params.set('status', state.status || 'all');
        const editor = window.open(`/finance/bookings?${params.toString()}`, '_blank', 'noopener');
        if (editor) editor.opener = null;
    };

    const rowHtml = (row) => {
        const id = Number(row?.id || 0);
        const bookingNo = row?.booking_no || (id ? `#${id}` : '-');
        const customer = row?.customer_name || '-';
        const contact = row?.customer_phone || row?.phone_no || row?.customer_email || '-';
        const supplier = row?.flight_supplier || row?.visa_supplier || row?.hotel_supplier || row?.transport_supplier || '-';
        const status = row?.status || 'Pending';
        const total = Number(row?.finance_total ?? row?.total_amount ?? row?.sale_price ?? 0);
        const paid = Number(row?.customer_paid ?? row?.paid_amount ?? 0);
        const balance = Number(row?.customer_balance ?? row?.recorded_receipt_balance ?? Math.max(0, total - paid));
        const bookingDate = row?.booking_date || row?.created_at || '-';

        return `<tr>
            <td><strong>${escapeHtml(bookingNo)}</strong><small>${escapeHtml(bookingDate)}</small></td>
            <td><strong>${escapeHtml(customer)}</strong><small>${escapeHtml(contact)}</small></td>
            <td>${escapeHtml(supplier)}</td>
            <td>${escapeHtml(status)}</td>
            <td>${escapeHtml(money.format(total || 0))}</td>
            <td>${escapeHtml(money.format(paid || 0))}</td>
            <td>${escapeHtml(money.format(balance || 0))}</td>
            <td><button class="ghost-button rr-finance-open-booking" type="button" data-booking-id="${id}">Open Booking</button></td>
        </tr>`;
    };

    const render = () => {
        if (!state.root) return;
        const page = Number(state.meta?.page || state.page || 1);
        const lastPage = Number(state.meta?.last_page || 1);
        const total = Number(state.meta?.total || state.rows.length || 0);
        const tabs = [
            ['all', 'All'],
            ['pending', 'Pending'],
            ['issued', 'Issued'],
            ['cancelled', 'Cancelled'],
            ['hold', 'Hold Bookings'],
        ];

        state.root.innerHTML = `
            <section class="resource-layout finance-client-bookings-v2" data-testid="finance-client-bookings-rescue">
                <div class="resource-main">
                    <div class="section-title">
                        <div>
                            <p>All real CRM bookings including agent-created and admin-created records.</p>
                            <h2>Client Bookings</h2>
                        </div>
                        <button class="primary-button" id="rr-finance-add-booking" type="button">Add Booking</button>
                    </div>
                    <div class="inquiry-actions" id="rr-finance-rescue-actions">
                        ${tabs.map(([key, label]) => `<button type="button" data-status="${key}" class="${state.status === key && !state.search.trim() ? 'active' : ''}">${label}</button>`).join('')}
                        <label class="search-box">
                            <span aria-hidden="true">⌕</span>
                            <input id="rr-finance-rescue-search" value="${escapeHtml(state.search)}" placeholder="Booking, customer, phone, email, PNR or supplier" />
                        </label>
                    </div>
                    ${state.error ? `<div class="form-error">${escapeHtml(state.error)}</div>` : ''}
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Booking</th><th>Customer</th><th>Supplier</th><th>Status</th><th>Total</th><th>Customer Paid</th><th>Receipt Balance</th><th>Actions</th></tr></thead>
                            <tbody>
                                ${state.loading ? '<tr><td colspan="8">Loading real booking finance records...</td></tr>' : ''}
                                ${!state.loading && state.rows.length === 0 ? '<tr><td colspan="8">No booking finance records found for this filter.</td></tr>' : ''}
                                ${!state.loading ? state.rows.map(rowHtml).join('') : ''}
                            </tbody>
                        </table>
                    </div>
                    <div class="pagination-row">
                        <button id="rr-finance-prev" type="button" ${page <= 1 || state.loading ? 'disabled' : ''}>Previous</button>
                        <span>Page ${page} of ${lastPage} · ${total} bookings</span>
                        <button id="rr-finance-next" type="button" ${page >= lastPage || state.loading ? 'disabled' : ''}>Next</button>
                    </div>
                </div>
            </section>`;

        state.root.querySelector('#rr-finance-add-booking')?.addEventListener('click', () => openEditor());
        state.root.querySelectorAll('[data-status]').forEach((button) => {
            button.addEventListener('click', () => {
                state.status = button.dataset.status || 'all';
                state.search = '';
                state.page = 1;
                load();
            });
        });
        state.root.querySelectorAll('.rr-finance-open-booking').forEach((button) => {
            button.addEventListener('click', () => openEditor(Number(button.dataset.bookingId || 0)));
        });
        state.root.querySelector('#rr-finance-prev')?.addEventListener('click', () => {
            state.page = Math.max(1, state.page - 1);
            load();
        });
        state.root.querySelector('#rr-finance-next')?.addEventListener('click', () => {
            state.page += 1;
            load();
        });

        let searchTimer = null;
        state.root.querySelector('#rr-finance-rescue-search')?.addEventListener('input', (event) => {
            state.search = event.target.value || '';
            state.page = 1;
            window.clearTimeout(searchTimer);
            searchTimer = window.setTimeout(load, 300);
        });
    };

    const load = async () => {
        if (!state.root || state.loading) return;
        state.loading = true;
        state.error = '';
        render();

        try {
            const response = await fetch(listUrl(), {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(payload?.message || `Finance bookings request failed (${response.status})`);
            }
            state.rows = normalizeRows(payload).filter((row) => row && typeof row === 'object' && !Array.isArray(row));
            state.meta = normalizeMeta(payload, state.rows);
        } catch (error) {
            state.rows = [];
            state.meta = { page: 1, last_page: 1, total: 0 };
            state.error = error?.message || 'Finance bookings could not be loaded.';
        } finally {
            state.loading = false;
            render();
        }
    };

    const mount = () => {
        if (!isListPage() || document.querySelector('[data-testid="finance-client-bookings-rescue"]')) return true;
        const failure = findFailureNode();
        if (!failure) return false;

        const target = failure.closest('section') || failure.parentElement?.parentElement || failure.parentElement;
        if (!target) return false;

        state.root = target;
        state.status = 'all';
        state.page = 1;
        state.search = '';
        state.rows = [];
        state.meta = { page: 1, last_page: 1, total: 0 };
        state.error = '';
        render();
        load();
        return true;
    };

    const start = () => {
        if (mount()) return;
        const observer = new MutationObserver(() => {
            if (mount()) observer.disconnect();
        });
        observer.observe(document.documentElement, { childList: true, subtree: true });
        window.setTimeout(() => observer.disconnect(), 15000);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }
})();
