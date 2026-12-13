/* RR_FINANCE_LEDGER_SUITE_V2 */
(() => {
    'use strict';

    const ID = 'rr-finance-ledger-suite';
    const STYLE_ID = `${ID}-css`;

    const DASHBOARD_PATH = '/finance/dashboard';
    const LEDGER_PATH = '/finance/accounts';

    // FINANCE_LEDGER_LEGACY_INJECTION_DISABLED_V1
    // Dashboard legacy controls remain active.
    // Finance Ledger is now handled entirely by React CP/CR V3.
    const ACTIVE_PATHS = [
        // FINANCE_DASHBOARD_LEGACY_INJECTION_DISABLED_V71_20261009
    ];

    const gbp = new Intl.NumberFormat(
        'en-GB',
        {
            style: 'currency',
            currency: 'GBP',
        }
    );

    const londonDate = () =>
        new Intl.DateTimeFormat(
            'en-CA',
            {
                timeZone: 'Europe/London',
            }
        ).format(new Date());

    const initialDate = londonDate();

    const state = {
        from: `${initialDate.slice(0, 8)}01`,
        to: initialDate,
        view: 'overview',
        data: null,
        error: '',
        notice: '',
        loading: false,
    };

    let observer = null;
    let observerTimer = null;
    let lastPath = null;

    const currentPath = () =>
        (
            window.location.pathname
                .replace(/\/+$/, '')
            || '/'
        );

    const isActive = () =>
        ACTIVE_PATHS.includes(
            currentPath()
        );

    const isDashboard = () =>
        currentPath() === DASHBOARD_PATH;

    const isLedgerPage = () =>
        currentPath() === LEDGER_PATH;

    const root = () =>
        document.getElementById(ID);

    const csrf = () =>
        document.querySelector(
            'meta[name="csrf-token"]'
        )?.content || '';

    const escapeHtml = (value) =>
        String(value ?? '')
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');

    const request = async (
        url,
        options = {}
    ) => {
        const headers = new Headers(
            options.headers || {}
        );

        headers.set(
            'Accept',
            'application/json'
        );

        if (options.body) {
            headers.set(
                'Content-Type',
                'application/json'
            );
        }

        if (
            options.method
            && options.method !== 'GET'
        ) {
            headers.set(
                'X-CSRF-TOKEN',
                csrf()
            );
        }

        const response = await fetch(
            url,
            {
                credentials: 'same-origin',
                ...options,
                headers,
            }
        );

        const text = await response.text();

        let payload = {};

        try {
            payload = text
                ? JSON.parse(text)
                : {};
        } catch {
            payload = {};
        }

        if (!response.ok) {
            const validationMessage =
                payload.errors
                    ? Object.values(
                        payload.errors
                    )
                        .flat()
                        .join(' ')
                    : '';

            throw new Error(
                validationMessage
                || payload.message
                || `Request failed (${response.status})`
            );
        }

        return payload;
    };

    const installStyles = () => {
        if (
            document.getElementById(
                STYLE_ID
            )
        ) {
            return;
        }

        const style =
            document.createElement('style');

        style.id = STYLE_ID;

        style.textContent = `
#${ID} {
    width: 100%;
    min-width: 0;
    margin: 0 0 18px;
    color: #0f172a;
    font-family: inherit;
    box-sizing: border-box;
}

#${ID} * {
    box-sizing: border-box;
}

#${ID} .rr-finance-toolbar {
    display: flex;
    width: 100%;
    align-items: end;
    justify-content: space-between;
    gap: 14px;
    margin: 0 0 14px;
    padding: 13px 14px;
    border: 1px solid #dbe4ed;
    border-radius: 14px;
    background: #ffffff;
    box-shadow: 0 7px 18px rgba(15, 23, 42, .035);
}

#${ID} .rr-finance-tabs,
#${ID} .rr-finance-period,
#${ID} .rr-finance-actions {
    display: flex;
    align-items: end;
    flex-wrap: wrap;
    gap: 8px;
}

#${ID} .rr-finance-tabs button,
#${ID} .rr-finance-period button,
#${ID} .rr-finance-actions button {
    min-height: 40px;
    padding: 8px 15px;
    border: 1px solid #d8e2ec;
    border-radius: 9px;
    background: #f4f7fa;
    color: #334155;
    font: inherit;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
}

#${ID} .rr-finance-tabs button.is-active {
    border-color: #0b304b;
    background: #0b304b;
    color: #ffffff;
}

#${ID} .rr-finance-period button {
    border-color: #0f766e;
    background: #0f766e;
    color: #ffffff;
}

#${ID} label {
    display: grid;
    gap: 4px;
    color: #64748b;
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
}

#${ID} input,
#${ID} select,
#${ID} textarea {
    width: 100%;
    min-height: 40px;
    padding: 8px 10px;
    border: 1px solid #cbd5e1;
    border-radius: 9px;
    background: #ffffff;
    color: #0f172a;
    font: inherit;
}

#${ID} textarea {
    min-height: 86px;
    resize: vertical;
}

#${ID} .rr-finance-kpis {
    display: grid;
    width: 100%;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 11px;
}

#${ID} .rr-finance-kpi {
    min-width: 0;
    min-height: 96px;
    padding: 16px;
    border: 1px solid #dbe4ed;
    border-radius: 14px;
    background: #ffffff;
    box-shadow: 0 6px 17px rgba(15, 23, 42, .035);
}

#${ID} .rr-finance-kpi span {
    display: block;
    color: #64748b;
    font-size: 10px;
    font-weight: 700;
    letter-spacing: .035em;
    line-height: 1.35;
    text-transform: uppercase;
}

#${ID} .rr-finance-kpi strong {
    display: block;
    margin-top: 10px;
    color: #0f172a;
    font-size: clamp(20px, 1.7vw, 27px);
    font-weight: 600;
    line-height: 1.12;
    overflow-wrap: anywhere;
}

#${ID} .rr-finance-card {
    width: 100%;
    margin-top: 12px;
    overflow: hidden;
    border: 1px solid #dbe4ed;
    border-radius: 14px;
    background: #ffffff;
    box-shadow: 0 7px 18px rgba(15, 23, 42, .035);
}

#${ID} .rr-finance-card-head {
    padding: 14px 16px;
    border-bottom: 1px solid #e5eaf1;
}

#${ID} .rr-finance-card-head h3 {
    margin: 0;
    color: #0f172a;
    font-size: 17px;
    font-weight: 600;
}

#${ID} .rr-finance-card-head p {
    margin: 5px 0 0;
    color: #64748b;
    font-size: 12px;
}

#${ID} .rr-finance-card-body {
    padding: 15px;
}

#${ID} .rr-finance-table {
    width: 100%;
    overflow: auto;
}

#${ID} table {
    width: 100%;
    min-width: 850px;
    border-collapse: collapse;
    font-size: 12px;
}

#${ID} th {
    padding: 11px 12px;
    border-bottom: 1px solid #dbe4ed;
    background: #f8fafc;
    color: #475569;
    font-size: 10px;
    font-weight: 700;
    text-align: left;
    text-transform: uppercase;
    white-space: nowrap;
}

#${ID} td {
    padding: 12px;
    border-bottom: 1px solid #edf2f7;
    color: #334155;
    vertical-align: middle;
    white-space: nowrap;
}

#${ID} tbody tr:last-child td {
    border-bottom: 0;
}

#${ID} .rr-finance-status {
    display: inline-flex;
    padding: 4px 8px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 700;
    text-transform: capitalize;
}

#${ID} .rr-finance-status.approved {
    background: #e8f8f1;
    color: #0e725c;
}

#${ID} .rr-finance-status.pending {
    background: #fff6dc;
    color: #8a6510;
}

#${ID} .rr-finance-status.voided {
    background: #f1f5f9;
    color: #64748b;
}

#${ID} .rr-finance-actions button {
    min-height: 32px;
    padding: 6px 9px;
}

#${ID} .rr-finance-actions .approve {
    border-color: #0f766e;
    background: #0f766e;
    color: #ffffff;
}

#${ID} .rr-finance-actions .void {
    border-color: #fecaca;
    background: #fff1f2;
    color: #b42318;
}

#${ID} .rr-finance-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 13px;
}

#${ID} .rr-finance-form {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}

#${ID} .rr-finance-wide {
    grid-column: 1 / -1;
}

#${ID} .rr-finance-save {
    min-height: 42px;
    border: 1px solid #0f766e;
    border-radius: 9px;
    background: #0f766e;
    color: #ffffff;
    font: inherit;
    font-weight: 700;
    cursor: pointer;
}

#${ID} .rr-finance-message,
#${ID} .rr-finance-loading {
    width: 100%;
    margin: 0 0 12px;
    padding: 12px 14px;
    border-radius: 11px;
    font-size: 12px;
}

#${ID} .rr-finance-message.error {
    border: 1px solid #fecaca;
    background: #fff1f2;
    color: #9f1239;
}

#${ID} .rr-finance-message.success {
    border: 1px solid #a7f3d0;
    background: #ecfdf5;
    color: #065f46;
}

#${ID} .rr-finance-loading {
    border: 1px solid #dbe4ed;
    background: #ffffff;
    color: #64748b;
}

@media (max-width: 1200px) {
    #${ID} .rr-finance-kpis {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

@media (max-width: 800px) {
    #${ID} .rr-finance-toolbar {
        align-items: stretch;
        flex-direction: column;
    }

    #${ID} .rr-finance-period {
        width: 100%;
    }

    #${ID} .rr-finance-period label {
        flex: 1 1 180px;
    }

    #${ID} .rr-finance-grid {
        grid-template-columns: 1fr;
    }
}

@media (max-width: 560px) {
    #${ID} .rr-finance-kpis {
        grid-template-columns: 1fr;
    }

    #${ID} .rr-finance-form {
        grid-template-columns: 1fr;
    }

    #${ID} .rr-finance-wide {
        grid-column: auto;
    }
}
`;

        document.head.appendChild(style);
    };

    const dashboardAnchor = () =>
        document.querySelector(
            '.finance-dashboard-unified-v10 .finance-hero-v3'
        )
        || document.querySelector(
            '.finance-route-finance-dashboard .finance-hero-v3'
        )
        || [
            ...document.querySelectorAll(
                '.finance-hero-v3 h1'
            ),
        ]
            .find(
                (heading) =>
                    heading.textContent
                        .trim()
                    === 'Finance Dashboard'
            )
            ?.closest('.finance-hero-v3')
        || null;

    const ledgerAnchor = () =>
        document.querySelector(
            '.finance-route-shell-v10.finance-route-finance-accounts'
        )
        || document.querySelector(
            '.finance-route-finance-accounts'
        )
        || null;

    const mountAnchor = () =>
        isDashboard()
            ? dashboardAnchor()
            : ledgerAnchor();

    const hideRepeatedDashboardMessages = () => {
        if (!isDashboard()) {
            return;
        }

        document
            .querySelectorAll(
                '.finance-dashboard-unified-v10 '
                + '.finance-note-v3, '
                + '.finance-dashboard-unified-v10 '
                + '.finance-warning-v3'
            )
            .forEach((element) => {
                element.style.display = 'none';
            });
    };

    const summaryCards = (summary = {}) => {
        const cards = [
            [
                'Receipts',
                summary.customer_receipts,
                true,
            ],
            [
                'Sales',
                summary.sales_booked,
                true,
            ],
            [
                'Cost of sales',
                summary.cost_of_sales,
                true,
            ],
            [
                'Gross profit',
                summary.gross_profit,
                true,
            ],
            [
                'Expenses',
                summary.approved_expenses,
                true,
            ],
            [
                'Net profit',
                summary.net_profit,
                true,
            ],
            [
                'Supplier paid',
                summary.supplier_payments,
                true,
            ],
            [
                'Supplier due',
                summary.supplier_outstanding,
                true,
            ],
            [
                'Pending approvals',
                Number(
                    summary.pending_supplier_payments
                    || 0
                )
                + Number(
                    summary.pending_expenses
                    || 0
                ),
                false,
            ],
            [
                'Reconciliation',
                summary.unreconciled_bookings_count,
                false,
            ],
        ];

        return cards
            .map(
                ([
                    label,
                    value,
                    monetary,
                ]) => `
                    <article class="rr-finance-kpi">
                        <span>${escapeHtml(label)}</span>
                        <strong>
                            ${
                                monetary
                                    ? gbp.format(
                                        Number(
                                            value || 0
                                        )
                                    )
                                    : Number(
                                        value || 0
                                    )
                            }
                        </strong>
                    </article>
                `
            )
            .join('');
    };

    const supplierRows = (
        suppliers = []
    ) =>
        suppliers
            .map(
                (supplier) => `
                    <tr>
                        <td>${escapeHtml(supplier.name)}</td>
                        <td>${Number(supplier.bookings_count || 0)}</td>
                        <td>${gbp.format(Number(supplier.recorded_ticket_cost || 0))}</td>
                        <td>${gbp.format(Number(supplier.recorded_supplier_payable || 0))}</td>
                        <td>${gbp.format(Number(supplier.net_paid || 0))}</td>
                        <td><strong>${gbp.format(Number(supplier.outstanding || 0))}</strong></td>
                    </tr>
                `
            )
            .join('')
        || `
            <tr>
                <td colspan="6">
                    No supplier records.
                </td>
            </tr>
        `;

    const ledgerRows = (
        entries = [],
        permissions = {}
    ) =>
        entries
            .map(
                (entry) => `
                    <tr>
                        <td>${escapeHtml(entry.date)}</td>

                        <td>
                            <span class="rr-finance-status ${escapeHtml(entry.status)}">
                                ${escapeHtml(entry.status)}
                            </span>
                        </td>

                        <td>${escapeHtml(entry.kind)}</td>
                        <td>${escapeHtml(entry.category)}</td>

                        <td>
                            ${escapeHtml(
                                entry.party
                                || entry.description
                                || '—'
                            )}
                        </td>

                        <td>
                            ${gbp.format(
                                Number(entry.amount || 0)
                            )}
                        </td>

                        <td>
                            ${escapeHtml(
                                entry.reference || '—'
                            )}
                        </td>

                        <td>
                            ${escapeHtml(
                                entry.created_by_name
                                || '—'
                            )}
                        </td>

                        <td>
                            <div class="rr-finance-actions">
                                ${
                                    permissions.can_approve
                                    && entry.status
                                        === 'pending'
                                        ? `
                                            <button
                                                type="button"
                                                class="approve"
                                                data-kind="${escapeHtml(entry.kind)}"
                                                data-id="${Number(entry.id)}"
                                            >
                                                Approve
                                            </button>
                                        `
                                        : ''
                                }

                                ${
                                    permissions.can_void
                                    && entry.status
                                        !== 'voided'
                                        ? `
                                            <button
                                                type="button"
                                                class="void"
                                                data-kind="${escapeHtml(entry.kind)}"
                                                data-id="${Number(entry.id)}"
                                            >
                                                Void
                                            </button>
                                        `
                                        : ''
                                }
                            </div>
                        </td>
                    </tr>
                `
            )
            .join('')
        || `
            <tr>
                <td colspan="9">
                    No ledger entries.
                </td>
            </tr>
        `;

    const optionRows = (items = []) =>
        items
            .map(
                (item) => `
                    <option value="${escapeHtml(item)}">
                        ${escapeHtml(item)}
                    </option>
                `
            )
            .join('');

    const supplierOptions = (
        suppliers = []
    ) =>
        suppliers
            .map(
                (supplier) => `
                    <option value="${escapeHtml(supplier.name)}">
                        ${escapeHtml(supplier.name)}
                    </option>
                `
            )
            .join('');

    const supplierIdOptions = (
        suppliers = []
    ) =>
        suppliers
            .filter(
                (supplier) =>
                    supplier.supplier_id
            )
            .map(
                (supplier) => `
                    <option value="${Number(supplier.supplier_id)}">
                        ${escapeHtml(supplier.name)}
                    </option>
                `
            )
            .join('');

    const entryForms = (data) => {
        if (
            !data.permissions
                ?.can_create
        ) {
            return `
                <div class="rr-finance-message error">
                    Your role cannot create finance entries.
                </div>
            `;
        }

        return `
            <div class="rr-finance-grid">
                <section class="rr-finance-card">
                    <header class="rr-finance-card-head">
                        <h3>Supplier payment</h3>
                        <p>
                            Finance Team entries remain pending until approval.
                        </p>
                    </header>

                    <div class="rr-finance-card-body">
                        <div
                            class="rr-finance-form"
                            id="rr-finance-payment-form"
                        >
                            <label>
                                Supplier
                                <select name="supplier_name">
                                    <option value="">Select supplier</option>
                                    ${supplierOptions(data.suppliers)}
                                </select>
                            </label>

                            <label>
                                Type
                                <select name="entry_type">
                                    <option value="payment">Payment</option>
                                    <option value="refund">Refund</option>
                                </select>
                            </label>

                            <label>
                                Amount
                                <input
                                    name="amount"
                                    type="number"
                                    min="0.01"
                                    step="0.01"
                                >
                            </label>

                            <label>
                                Date
                                <input
                                    name="transaction_date"
                                    type="date"
                                    value="${londonDate()}"
                                >
                            </label>

                            <label>
                                Method
                                <select name="payment_method">
                                    ${optionRows(data.payment_methods)}
                                </select>
                            </label>

                            <label>
                                Booking ID
                                <input
                                    name="booking_id"
                                    type="number"
                                >
                            </label>

                            <label class="rr-finance-wide">
                                Reference
                                <input name="reference">
                            </label>

                            <label class="rr-finance-wide">
                                Notes
                                <textarea name="notes"></textarea>
                            </label>

                            <button
                                type="button"
                                class="rr-finance-save rr-finance-wide"
                                id="rr-save-supplier-payment"
                            >
                                Save supplier entry
                            </button>
                        </div>
                    </div>
                </section>

                <section class="rr-finance-card">
                    <header class="rr-finance-card-head">
                        <h3>Operating expense</h3>
                        <p>
                            Only approved expenses affect net profit.
                        </p>
                    </header>

                    <div class="rr-finance-card-body">
                        <div
                            class="rr-finance-form"
                            id="rr-finance-expense-form"
                        >
                            <label>
                                Category
                                <select name="category">
                                    ${optionRows(data.expense_categories)}
                                </select>
                            </label>

                            <label>
                                Date
                                <input
                                    name="expense_date"
                                    type="date"
                                    value="${londonDate()}"
                                >
                            </label>

                            <label class="rr-finance-wide">
                                Description
                                <input name="description">
                            </label>

                            <label>
                                Amount
                                <input
                                    name="amount"
                                    type="number"
                                    min="0.01"
                                    step="0.01"
                                >
                            </label>

                            <label>
                                Method
                                <select name="payment_method">
                                    ${optionRows(data.payment_methods)}
                                </select>
                            </label>

                            <label>
                                Reference
                                <input name="reference">
                            </label>

                            <label>
                                Booking ID
                                <input
                                    name="booking_id"
                                    type="number"
                                >
                            </label>

                            <label class="rr-finance-wide">
                                Supplier
                                <select name="supplier_id">
                                    <option value="">None</option>
                                    ${supplierIdOptions(data.suppliers)}
                                </select>
                            </label>

                            <label class="rr-finance-wide">
                                Notes
                                <textarea name="notes"></textarea>
                            </label>

                            <button
                                type="button"
                                class="rr-finance-save rr-finance-wide"
                                id="rr-save-expense"
                            >
                                Save expense
                            </button>
                        </div>
                    </div>
                </section>
            </div>

            <section class="rr-finance-card">
                <header class="rr-finance-card-head">
                    <h3>Add supplier</h3>
                </header>

                <div class="rr-finance-card-body">
                    <div
                        class="rr-finance-form"
                        id="rr-finance-supplier-form"
                    >
                        <label>
                            Supplier name
                            <input name="name">
                        </label>

                        <label>
                            Account reference
                            <input name="account_reference">
                        </label>

                        <label>
                            Email
                            <input
                                name="email"
                                type="email"
                            >
                        </label>

                        <label>
                            Phone
                            <input name="phone">
                        </label>

                        <label>
                            Opening balance
                            <input
                                name="opening_balance"
                                type="number"
                                value="0"
                                min="0"
                                step="0.01"
                            >
                        </label>

                        <label>
                            Currency
                            <input
                                name="currency"
                                value="GBP"
                            >
                        </label>

                        <button
                            type="button"
                            class="rr-finance-save rr-finance-wide"
                            id="rr-save-supplier"
                        >
                            Add supplier
                        </button>
                    </div>
                </div>
            </section>
        `;
    };

    const toolbar = (
        includeTabs = true
    ) => `
        <div class="rr-finance-toolbar">
            ${
                includeTabs
                    ? `
                        <nav
                            class="rr-finance-tabs"
                            aria-label="Finance Dashboard views"
                        >
                            ${[
                                [
                                    'overview',
                                    'Overview',
                                ],
                                [
                                    'ledger',
                                    'Ledger',
                                ],
                                [
                                    'suppliers',
                                    'Suppliers',
                                ],
                                [
                                    'entries',
                                    'New entries',
                                ],
                            ]
                                .map(
                                    ([
                                        key,
                                        label,
                                    ]) => `
                                        <button
                                            type="button"
                                            data-finance-view="${key}"
                                            class="${
                                                state.view === key
                                                    ? 'is-active'
                                                    : ''
                                            }"
                                        >
                                            ${label}
                                        </button>
                                    `
                                )
                                .join('')}
                        </nav>
                    `
                    : ''
            }

            <div class="rr-finance-period">
                <label>
                    From
                    <input
                        id="rr-finance-from"
                        type="date"
                        value="${state.from}"
                    >
                </label>

                <label>
                    To
                    <input
                        id="rr-finance-to"
                        type="date"
                        value="${state.to}"
                    >
                </label>

                <button
                    type="button"
                    id="rr-finance-refresh"
                >
                    Refresh
                </button>
            </div>
        </div>
    `;

    const ledgerTable = (data) => `
        <section class="rr-finance-card">
            <header class="rr-finance-card-head">
                <h3>Supplier and expense ledger</h3>
                <p>
                    Pending, approved and voided finance entries.
                </p>
            </header>

            <div class="rr-finance-table">
                <table>
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Status</th>
                            <th>Type</th>
                            <th>Category</th>
                            <th>Party</th>
                            <th>Amount</th>
                            <th>Reference</th>
                            <th>Created by</th>
                            <th>Actions</th>
                        </tr>
                    </thead>

                    <tbody>
                        ${ledgerRows(
                            data.ledger,
                            data.permissions
                        )}
                    </tbody>
                </table>
            </div>
        </section>
    `;

    const suppliersTable = (data) => `
        <section class="rr-finance-card">
            <header class="rr-finance-card-head">
                <h3>Supplier balances</h3>
                <p>
                    Recorded ticket cost, payable, paid and outstanding values.
                </p>
            </header>

            <div class="rr-finance-table">
                <table>
                    <thead>
                        <tr>
                            <th>Supplier</th>
                            <th>Bookings</th>
                            <th>Ticket cost</th>
                            <th>Payable</th>
                            <th>Net paid</th>
                            <th>Outstanding</th>
                        </tr>
                    </thead>

                    <tbody>
                        ${supplierRows(data.suppliers)}
                    </tbody>
                </table>
            </div>
        </section>
    `;

    const currentView = (data) => {
        if (state.view === 'ledger') {
            return ledgerTable(data);
        }

        if (state.view === 'suppliers') {
            return suppliersTable(data);
        }

        if (state.view === 'entries') {
            return entryForms(data);
        }

        return `
            <div class="rr-finance-kpis">
                ${summaryCards(data.summary)}
            </div>
        `;
    };

    const render = () => {
        const element = root();

        if (!element) {
            return;
        }

        if (
            state.loading
            && !state.data
        ) {
            element.innerHTML = `
                <div class="rr-finance-loading">
                    Loading live Finance records…
                </div>
            `;

            return;
        }

        const data = state.data || {
            summary: {},
            suppliers: [],
            ledger: [],
            permissions: {},
            payment_methods: [],
            expense_categories: [],
        };

        const error = state.error
            ? `
                <div class="rr-finance-message error">
                    ${escapeHtml(state.error)}
                </div>
            `
            : '';

        const notice = state.notice
            ? `
                <div class="rr-finance-message success">
                    ${escapeHtml(state.notice)}
                </div>
            `
            : '';

        if (isLedgerPage()) {
            element.innerHTML = `
                ${toolbar(false)}
                ${error}
                ${notice}
                ${ledgerTable(data)}
            `;
        } else {
            element.innerHTML = `
                ${toolbar(true)}
                ${error}
                ${notice}
                ${currentView(data)}
            `;
        }

        bindEvents();
    };

    const formValues = (formId) => {
        const form = root()
            ?.querySelector(
                `#${formId}`
            );

        if (!form) {
            return {};
        }

        return Object.fromEntries(
            [
                ...form.querySelectorAll(
                    'input, select, textarea'
                ),
            ]
                .map(
                    (input) => [
                        input.name,
                        input.value,
                    ]
                )
                .filter(
                    ([, value]) =>
                        value !== ''
                )
        );
    };

    const save = async (
        url,
        payload,
        successMessage
    ) => {
        try {
            await request(
                url,
                {
                    method: 'POST',
                    body: JSON.stringify(
                        payload
                    ),
                }
            );

            state.notice =
                successMessage;

            state.error = '';

            await load(false);
        } catch (error) {
            state.error =
                error.message;

            render();
        }
    };

    const changeEntryStatus = async (
        kind,
        id,
        action
    ) => {
        try {
            let body = '{}';

            if (action === 'void') {
                const reason =
                    window.prompt(
                        'Reason for voiding:'
                    );

                if (!reason) {
                    return;
                }

                body = JSON.stringify({
                    reason,
                });
            }

            await request(
                `/api/finance/advanced/entries/${kind}/${id}/${action}`,
                {
                    method: 'PATCH',
                    body,
                }
            );

            state.notice =
                action === 'approve'
                    ? 'Entry approved.'
                    : 'Entry voided.';

            await load(false);
        } catch (error) {
            state.error =
                error.message;

            render();
        }
    };

    const bindEvents = () => {
        const element = root();

        if (!element) {
            return;
        }

        element
            .querySelector(
                '#rr-finance-refresh'
            )
            ?.addEventListener(
                'click',
                () => {
                    state.from =
                        element.querySelector(
                            '#rr-finance-from'
                        )?.value
                        || state.from;

                    state.to =
                        element.querySelector(
                            '#rr-finance-to'
                        )?.value
                        || state.to;

                    load();
                }
            );

        element
            .querySelectorAll(
                '[data-finance-view]'
            )
            .forEach(
                (button) => {
                    button.addEventListener(
                        'click',
                        () => {
                            state.view =
                                button.dataset
                                    .financeView;

                            render();
                        }
                    );
                }
            );

        element
            .querySelector(
                '#rr-save-supplier-payment'
            )
            ?.addEventListener(
                'click',
                () => save(
                    '/api/finance/advanced/supplier-transactions',
                    formValues(
                        'rr-finance-payment-form'
                    ),
                    'Supplier entry saved.'
                )
            );

        element
            .querySelector(
                '#rr-save-expense'
            )
            ?.addEventListener(
                'click',
                () => save(
                    '/api/finance/advanced/expenses',
                    formValues(
                        'rr-finance-expense-form'
                    ),
                    'Expense saved.'
                )
            );

        element
            .querySelector(
                '#rr-save-supplier'
            )
            ?.addEventListener(
                'click',
                () => save(
                    '/api/finance/advanced/suppliers',
                    formValues(
                        'rr-finance-supplier-form'
                    ),
                    'Supplier created.'
                )
            );

        element
            .querySelectorAll(
                '.approve'
            )
            .forEach(
                (button) => {
                    button.addEventListener(
                        'click',
                        () =>
                            changeEntryStatus(
                                button.dataset.kind,
                                button.dataset.id,
                                'approve'
                            )
                    );
                }
            );

        element
            .querySelectorAll(
                '.void'
            )
            .forEach(
                (button) => {
                    button.addEventListener(
                        'click',
                        () =>
                            changeEntryStatus(
                                button.dataset.kind,
                                button.dataset.id,
                                'void'
                            )
                    );
                }
            );
    };

    const load = async (
        showLoading = true
    ) => {
        if (!isActive()) {
            return;
        }

        state.loading =
            showLoading;

        render();

        try {
            state.data =
                await request(
                    '/api/finance/advanced/overview'
                    + `?from=${encodeURIComponent(state.from)}`
                    + `&to=${encodeURIComponent(state.to)}`
                );

            state.error = '';
        } catch (error) {
            state.error =
                error.message;
        }

        state.loading = false;

        render();
    };

    const removeInjectedPanel = () => {
        root()?.remove();
    };

    const mount = () => {
        if (!isActive()) {
            removeInjectedPanel();
            lastPath = null;
            return;
        }

        const path = currentPath();
        const anchor = mountAnchor();

        if (!anchor) {
            return;
        }

        installStyles();

        let element = root();
        const isNewElement = !element;
        const pathChanged =
            lastPath !== path;

        if (!element) {
            element =
                document.createElement(
                    'section'
                );

            element.id = ID;
            element.setAttribute(
                'aria-label',
                'Live Finance controls'
            );
        }

        if (isDashboard()) {
            if (
                element.previousElementSibling
                !== anchor
            ) {
                anchor.insertAdjacentElement(
                    'afterend',
                    element
                );
            }

            hideRepeatedDashboardMessages();

            if (pathChanged) {
                state.view = 'overview';
            }
        } else {
            if (
                element.parentElement
                !== anchor
            ) {
                anchor.appendChild(
                    element
                );
            }

            state.view = 'ledger';
        }

        lastPath = path;

        if (
            isNewElement
            || pathChanged
        ) {
            render();
            load();
        }
    };

    const scheduleMount = () => {
        window.clearTimeout(
            observerTimer
        );

        observerTimer =
            window.setTimeout(
                mount,
                100
            );
    };

    const start = () => {
        mount();

        observer =
            new MutationObserver(
                scheduleMount
            );

        observer.observe(
            document.documentElement,
            {
                childList: true,
                subtree: true,
            }
        );

        window.addEventListener(
            'popstate',
            scheduleMount
        );

        window.addEventListener(
            'crm-route-changed',
            scheduleMount
        );

        window.setInterval(
            () => {
                if (
                    isActive()
                    && document.visibilityState
                        === 'visible'
                ) {
                    load(false);
                }
            },
            30000
        );
    };

    if (
        document.readyState
        === 'loading'
    ) {
        document.addEventListener(
            'DOMContentLoaded',
            start,
            {
                once: true,
            }
        );
    } else {
        start();
    }
})();
