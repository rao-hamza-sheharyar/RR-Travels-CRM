window.__RR_BOOKING_HISTORY_V8__ = 'PAYTEST_BOOKING_HISTORY_V8_DIRECT_ID';
/*
 * PAYTEST_FINANCE_BOOKING_JOURNAL_SYNC_V6_DIRECT_HISTORY
 *
 * One Finance Journal.
 * One booking history.
 * No duplicate accounting system.
 */

window.__RR_FINANCE_BOOKING_SYNC__ =
    'PAYTEST_FINANCE_BOOKING_JOURNAL_SYNC_V6_DIRECT_HISTORY';

(() => {
    // BOOKING_ADDON_PRODUCTION_HOST_V1_20260817
    const allowedHosts = new Set([
        'crmrrtravels.co.uk',
        'demo.crmrrtravels.co.uk',
    ]);

    if (
        typeof window === 'undefined'
        || typeof document === 'undefined'
        || !allowedHosts.has(
            window.location.hostname
        )
    ) {
        return;
    }

    const ID = 'rr-finance-booking-sync-v3';

    const state = {
        journalBooking: null,
        bookingPanelBooking: null,
        heads: [],
        searchTimer: null,
        suggestionRequestId: 0,
        applyingReferences: false,
    };

    const money =
        new Intl.NumberFormat(
            'en-GB',
            {
                style: 'currency',
                currency: 'GBP',
            }
        );

    const escapeHtml = (value) =>
        String(value ?? '')
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');

    const csrf = () =>
        document
            .querySelector(
                'meta[name="csrf-token"]'
            )
            ?.getAttribute('content')
        || '';

    const today = () =>
        new Intl.DateTimeFormat(
            'en-CA',
            {
                timeZone: 'Europe/London',
            }
        ).format(new Date());

    async function api(
        url,
        options = {}
    ) {
        let response;

        try {
            response =
                await fetch(
                    url,
                    {
                        credentials:
                            'same-origin',

                        ...options,

                        headers: {
                            Accept:
                                'application/json',

                            ...(options.body
                                ? {
                                    'Content-Type':
                                        'application/json',
                                }
                                : {}),

                            ...(options.method
                                && options.method
                                    !== 'GET'
                                ? {
                                    'X-CSRF-TOKEN':
                                        csrf(),
                                }
                                : {}),

                            ...(options.headers
                                || {}),
                        },
                    }
                );
        } catch {
            throw new Error(
                'Connection failed. Please retry.'
            );
        }

        const contentType =
            response.headers.get(
                'content-type'
            ) || '';

        const payload =
            contentType.includes(
                'application/json'
            )
                ? await response
                    .json()
                    .catch(() => ({}))
                : {
                    message:
                        await response
                            .text()
                            .catch(() => ''),
                };

        if (!response.ok) {
            const validation =
                payload?.errors
                    ? Object.values(
                        payload.errors
                    )
                        .flat()
                        .find(Boolean)
                    : '';

            throw new Error(
                validation
                || payload?.message
                || `Request failed (${response.status}).`
            );
        }

        return payload;
    }

    function bookingDisplayNumber(
        booking
    ) {
        const full =
            String(
                booking?.booking_no
                || ''
            ).trim();

        return full
            .replace(/^RR[-\s]*/i, '');
    }

    async function searchBookings(
        term
    ) {
        const value =
            String(term || '')
                .trim();

        if (!value) {
            return [];
        }

        const payload =
            await api(
                '/api/finance/'
                + 'booking-transactions/bookings'
                + '?search='
                + encodeURIComponent(value)
            );

        return Array.isArray(
            payload?.data
        )
            ? payload.data
            : [];
    }

    async function resolveBooking(
        reference
    ) {
        const value =
            String(reference || '')
                .trim();

        const rows =
            await searchBookings(value);

        if (!rows.length) {
            throw new Error(
                `Booking ${value} was not found.`
            );
        }

        const normalized =
            value
                .replace(/^RR[-\s]*/i, '')
                .toLowerCase();

        const exact =
            rows.find(
                (booking) =>
                    bookingDisplayNumber(
                        booking
                    ).toLowerCase()
                    === normalized
            )
            || rows.find(
                (booking) =>
                    String(
                        booking.booking_no
                        || ''
                    )
                        .toLowerCase()
                    === value.toLowerCase()
            );

        if (exact) {
            return exact;
        }

        if (rows.length === 1) {
            return rows[0];
        }

        throw new Error(
            'Select the required booking '
            + 'from the suggestions.'
        );
    }

    function setReactInputValue(
        input,
        value
    ) {
        const setter =
            Object.getOwnPropertyDescriptor(
                window.HTMLInputElement
                    .prototype,
                'value'
            )?.set;

        if (setter) {
            setter.call(
                input,
                value
            );
        } else {
            input.value = value;
        }

        input.dispatchEvent(
            new Event(
                'input',
                {
                    bubbles: true,
                }
            )
        );

        input.dispatchEvent(
            new Event(
                'change',
                {
                    bubbles: true,
                }
            )
        );
    }

    function isJournalPage() {
        return (
            window.location.pathname
            === '/finance/journal/new'
        );
    }

    function isClientBookingPage() {
        return /^\/finance\/bookings(?:\/|$)/
            .test(
                window.location.pathname
            );
    }

    function journalForm() {
        return document.querySelector(
            '.finance-journal-form-v2'
        );
    }

    function journalBookingInputs() {
        const form =
            journalForm();

        if (!form) {
            return [];
        }

        /*
         * FinanceJournalLinesV2 renders Booking Ref as the
         * first text input directly inside each
         * .finance-journal-line-v2 row.
         *
         * It is NOT wrapped in a label.
         */
        return Array.from(
            form.querySelectorAll(
                '.finance-journal-line-v2'
            )
        )
            .map(
                (row) =>
                    row.querySelector(
                        'input[type="text"]'
                    )
            )
            .filter(Boolean);
    }

    function canonicalReference(
        booking
    ) {
        return String(
            booking?.booking_no
            || booking?.id
            || ''
        ).trim();
    }

    function applyBookingToJournal(
        booking
    ) {
        state.journalBooking =
            booking || null;

        const reference =
            booking
                ? canonicalReference(
                    booking
                )
                : '';

        state.applyingReferences =
            true;

        try {
            journalBookingInputs()
                .forEach(
                    (input) => {
                        setReactInputValue(
                            input,
                            reference
                        );

                        input.readOnly =
                            false;

                        input.removeAttribute(
                            'readonly'
                        );

                        input.dataset
                            .rrCanonicalBookingRef =
                                reference;
                    }
                );
        } finally {
            state.applyingReferences =
                false;
        }
    }

    function ensureStyles() {
        if (
            document.getElementById(
                `${ID}-styles`
            )
        ) {
            return;
        }

        const style =
            document.createElement(
                'style'
            );

        style.id =
            `${ID}-styles`;

        style.textContent = `
            .rr-finance-booking-selector-v3 {
                position:relative;
                margin:16px 0 20px;
                padding:16px 18px;
                border:1px solid #bbf7d0;
                border-radius:14px;
                background:#f0fdf4;
            }

            .rr-finance-booking-selector-v3 > label {
                display:flex;
                flex-direction:column;
                gap:6px;
            }

            .rr-finance-booking-selector-v3 label > span {
                color:#14532d;
                font-size:13px;
                font-weight:800;
            }

            .rr-finance-booking-selector-v3 input {
                width:100%;
                min-height:43px;
                padding:9px 12px;
                border:1px solid #86efac;
                border-radius:10px;
                background:#fff;
                color:#0f172a;
                font:inherit;
            }

            .rr-finance-booking-selector-help-v3 {
                display:block;
                margin-top:7px;
                color:#64748b;
                font-size:12px;
            }

            .rr-finance-booking-selected-v3 {
                display:none;
                margin-top:10px;
                padding:10px 12px;
                border-radius:10px;
                background:#dcfce7;
                color:#166534;
                font-size:13px;
                font-weight:700;
            }

            .rr-finance-booking-selected-v3.show {
                display:block;
            }

            .rr-finance-booking-suggestions-v3 {
                position:absolute;
                left:18px;
                right:18px;
                top:83px;
                z-index:99999;
                display:none;
                max-height:270px;
                overflow:auto;
                border:1px solid #cbd5e1;
                border-radius:12px;
                background:#fff;
                box-shadow:
                    0 18px 45px
                    rgba(15,23,42,.16);
            }

            .rr-finance-booking-suggestions-v3.show {
                display:block;
            }

            .rr-finance-booking-suggestion-v3 {
                width:100%;
                display:flex;
                align-items:center;
                justify-content:space-between;
                gap:14px;
                padding:11px 13px;
                border:0;
                border-bottom:1px solid #f1f5f9;
                background:#fff;
                text-align:left;
                cursor:pointer;
            }

            .rr-finance-booking-suggestion-v3:hover {
                background:#f8fafc;
            }

            .rr-finance-booking-suggestion-v3:last-child {
                border-bottom:0;
            }

            .rr-finance-booking-suggestion-v3 strong {
                display:block;
                color:#0f172a;
                font-size:13px;
            }

            .rr-finance-booking-suggestion-v3 small {
                display:block;
                margin-top:2px;
                color:#64748b;
                font-size:12px;
            }

            .rr-finance-booking-suggestion-v3 em {
                color:#047857;
                font-size:12px;
                font-style:normal;
                font-weight:800;
            }

            .rr-booking-journal-panel-v3 {
                margin:18px 0;
                border:1px solid #bbf7d0;
                border-radius:14px;
                overflow:hidden;
                background:#fff;
            }

            .rr-booking-journal-panel-head-v3 {
                display:flex;
                align-items:center;
                justify-content:space-between;
                gap:18px;
                padding:16px 18px;
                background:#f0fdf4;
            }

            .rr-booking-journal-panel-head-v3 strong {
                display:block;
                color:#14532d;
                font-size:14px;
            }

            .rr-booking-journal-panel-head-v3 small {
                display:block;
                margin-top:3px;
                color:#64748b;
                font-size:12px;
            }

            .rr-booking-journal-history-v3 {
                padding:15px 18px 17px;
                border-top:1px solid #dcfce7;
            }

            .rr-booking-journal-history-title-v3 {
                display:flex;
                align-items:center;
                justify-content:space-between;
                gap:12px;
                margin-bottom:10px;
            }

            .rr-booking-journal-history-title-v3 strong {
                color:#334155;
                font-size:13px;
            }

            .rr-booking-journal-history-title-v3 span {
                color:#64748b;
                font-size:12px;
            }

            .rr-booking-journal-table-wrap-v3 {
                overflow-x:auto;
            }

            .rr-booking-journal-table-v3 {
                width:100%;
                border-collapse:collapse;
                font-size:12px;
            }

            .rr-booking-journal-table-v3 th {
                padding:8px 9px;
                border-bottom:1px solid #e2e8f0;
                color:#64748b;
                text-align:left;
                white-space:nowrap;
            }

            .rr-booking-journal-table-v3 td {
                padding:10px 9px;
                border-bottom:1px solid #f1f5f9;
                color:#334155;
                vertical-align:top;
            }

            .rr-booking-journal-empty-v3 {
                padding:9px 0;
                color:#64748b;
                font-size:13px;
            }

            .rr-booking-journal-status-v3 {
                display:inline-flex;
                padding:4px 8px;
                border-radius:999px;
                background:#dcfce7;
                color:#166534;
                font-size:11px;
                font-weight:800;
                text-transform:capitalize;
                white-space:nowrap;
            }

            /* BOOKING_TRANSACTION_HISTORY_DELETE_V1_20260911 */
            .rr-booking-journal-delete-v1 {
                border:1px solid #fecaca;
                border-radius:8px;
                padding:6px 10px;
                background:#fff;
                color:#b91c1c;
                font-size:11px;
                font-weight:800;
                cursor:pointer;
                white-space:nowrap;
            }

            .rr-booking-journal-delete-v1:hover {
                background:#fef2f2;
            }

            .rr-booking-journal-delete-v1:disabled {
                opacity:.55;
                cursor:not-allowed;
            }

            .rr-booking-journal-status-v3.pending {
                background:#fef3c7;
                color:#92400e;
            }

            .rr-booking-journal-status-v3.voided {
                background:#fee2e2;
                color:#991b1b;
            }

            .rr-booking-journal-overlay-v3 {
                position:fixed;
                inset:0;
                z-index:999999;
                display:none;
                align-items:center;
                justify-content:center;
                padding:24px;
                background:rgba(15,23,42,.68);
                backdrop-filter:blur(4px);
            }

            .rr-booking-journal-modal-v3 {
                width:min(880px,100%);
                max-height:92vh;
                overflow:auto;
                border-radius:20px;
                background:#fff;
                box-shadow:
                    0 30px 90px
                    rgba(15,23,42,.30);
            }

            .rr-booking-journal-modal-head-v3 {
                display:flex;
                justify-content:space-between;
                gap:18px;
                padding:22px 26px;
                border-bottom:1px solid #e2e8f0;
            }

            .rr-booking-journal-modal-head-v3 p {
                margin:0 0 4px;
                color:#047857;
                font-size:12px;
                font-weight:800;
                text-transform:uppercase;
            }

            .rr-booking-journal-modal-head-v3 h2 {
                margin:0;
                color:#0f172a;
                font-size:24px;
            }

            .rr-booking-journal-close-v3 {
                width:38px;
                height:38px;
                border:0;
                border-radius:10px;
                background:#f1f5f9;
                cursor:pointer;
                font-size:22px;
            }

            .rr-booking-journal-modal-body-v3 {
                padding:24px 26px 28px;
            }

            .rr-booking-journal-booking-v3 {
                display:grid;
                grid-template-columns:
                    repeat(2,minmax(0,1fr));
                gap:12px;
                margin-bottom:18px;
                padding:15px;
                border-radius:12px;
                background:#f8fafc;
            }

            .rr-booking-journal-booking-v3 span {
                display:block;
                color:#64748b;
                font-size:11px;
                font-weight:800;
                text-transform:uppercase;
            }

            .rr-booking-journal-booking-v3 strong {
                display:block;
                margin-top:4px;
                color:#0f172a;
            }

            .rr-booking-journal-form-v3 {
                display:grid;
                grid-template-columns:
                    repeat(2,minmax(0,1fr));
                gap:14px;
            }

            .rr-booking-journal-field-v3 {
                display:flex;
                flex-direction:column;
                gap:6px;
            }

            .rr-booking-journal-field-v3.full {
                grid-column:1 / -1;
            }

            .rr-booking-journal-field-v3 span {
                color:#334155;
                font-size:12px;
                font-weight:800;
            }

            .rr-booking-journal-field-v3 input,
            .rr-booking-journal-field-v3 select,
            .rr-booking-journal-field-v3 textarea {
                width:100%;
                min-height:42px;
                padding:9px 11px;
                border:1px solid #cbd5e1;
                border-radius:10px;
                background:#fff;
                color:#0f172a;
                font:inherit;
            }

            .rr-booking-journal-field-v3 textarea {
                min-height:78px;
                resize:vertical;
            }

            .rr-booking-journal-notice-v3 {
                display:none;
                grid-column:1 / -1;
                padding:11px 13px;
                border-radius:10px;
                font-size:13px;
                font-weight:700;
            }

            .rr-booking-journal-notice-v3.success {
                display:block;
                background:#d1fae5;
                color:#065f46;
            }

            .rr-booking-journal-notice-v3.error {
                display:block;
                background:#fee2e2;
                color:#991b1b;
            }

            .rr-booking-journal-actions-v3 {
                grid-column:1 / -1;
                display:flex;
                justify-content:flex-end;
                gap:10px;
            }

            @media(max-width:700px) {
                .rr-booking-journal-panel-head-v3 {
                    align-items:stretch;
                    flex-direction:column;
                }

                .rr-booking-journal-form-v3,
                .rr-booking-journal-booking-v3 {
                    grid-template-columns:1fr;
                }
            }
        `;

        document.head.appendChild(
            style
        );
    }

    /*
     * ========================================================
     * EXISTING BOOKING REF AUTOCOMPLETE V4
     * ========================================================
     *
     * No extra Booking Number field.
     *
     * User types 1030 directly inside the existing
     * Debit/Credit Booking Ref field.
     *
     * Selecting RR-1030 synchronizes every Booking Ref
     * line in the current Journal transaction.
     */

    function ensureJournalSuggestionBox() {
        let box =
            document.getElementById(
                `${ID}-existing-ref-suggestions`
            );

        if (box) {
            return box;
        }

        box =
            document.createElement(
                'div'
            );

        box.id =
            `${ID}-existing-ref-suggestions`;

        box.style.position =
            'fixed';

        box.style.zIndex =
            '1000000';

        box.style.display =
            'none';

        box.style.maxHeight =
            '280px';

        box.style.overflowY =
            'auto';

        box.style.background =
            '#ffffff';

        box.style.border =
            '1px solid #cbd5e1';

        box.style.borderRadius =
            '10px';

        box.style.boxShadow =
            '0 18px 45px rgba(15,23,42,.18)';

        box.style.padding =
            '4px';

        document.body.appendChild(
            box
        );

        return box;
    }

    function hideJournalSuggestions() {
        clearTimeout(
            state.searchTimer
        );

        state.searchTimer =
            null;

        state.suggestionRequestId += 1;

        const box =
            ensureJournalSuggestionBox();

        box.style.display =
            'none';

        box.innerHTML =
            '';
    }

    function positionJournalSuggestions(
        input
    ) {
        const box =
            ensureJournalSuggestionBox();

        const rect =
            input.getBoundingClientRect();

        box.style.left =
            `${Math.round(rect.left)}px`;

        box.style.top =
            `${Math.round(rect.bottom + 5)}px`;

        box.style.width =
            `${Math.max(
                300,
                Math.round(rect.width)
            )}px`;
    }

    function selectJournalBooking(
        booking,
        input
    ) {
        hideJournalSuggestions();

        applyBookingToJournal(
            booking
        );

        input.blur();
    }

    function renderExistingRefSuggestions(
        input,
        rows
    ) {
        const box =
            ensureJournalSuggestionBox();

        positionJournalSuggestions(
            input
        );

        if (!rows.length) {
            box.innerHTML = `
                <div
                    style="
                        padding:11px 12px;
                        color:#64748b;
                        font-size:13px;
                    "
                >
                    No matching booking found.
                </div>
            `;

            box.style.display =
                'block';

            return;
        }

        box.innerHTML =
            rows.slice(0, 12)
                .map(
                    (booking) => `
                        <button
                            type="button"
                            data-existing-booking-id="${Number(
                                booking.id
                            )}"
                            style="
                                width:100%;
                                display:flex;
                                align-items:center;
                                justify-content:space-between;
                                gap:12px;
                                padding:10px 11px;
                                border:0;
                                border-bottom:1px solid #f1f5f9;
                                border-radius:7px;
                                background:#fff;
                                text-align:left;
                                cursor:pointer;
                            "
                        >
                            <span>
                                <strong
                                    style="
                                        display:block;
                                        color:#0f172a;
                                        font-size:13px;
                                    "
                                >
                                    ${escapeHtml(
                                        booking.booking_no
                                        || ''
                                    )}
                                </strong>

                                <small
                                    style="
                                        display:block;
                                        margin-top:2px;
                                        color:#64748b;
                                        font-size:12px;
                                    "
                                >
                                    ${escapeHtml(
                                        booking.customer_name
                                        || 'Customer'
                                    )}
                                </small>
                            </span>

                            <span
                                style="
                                    color:#047857;
                                    font-size:12px;
                                    font-weight:800;
                                "
                            >
                                ${escapeHtml(
                                    bookingDisplayNumber(
                                        booking
                                    )
                                )}
                            </span>
                        </button>
                    `
                )
                .join('');

        box.style.display =
            'block';

        box.querySelectorAll(
            '[data-existing-booking-id]'
        )
            .forEach(
                (button) => {
                    button.addEventListener(
                        'mousedown',
                        (event) => {
                            event.preventDefault();

                            const booking =
                                rows.find(
                                    (item) =>
                                        Number(item.id)
                                        === Number(
                                            button.dataset
                                                .existingBookingId
                                        )
                                );

                            if (!booking) {
                                return;
                            }

                            selectJournalBooking(
                                booking,
                                input
                            );
                        }
                    );
                }
            );
    }

    async function searchFromExistingRef(
        input
    ) {
        const term =
            String(
                input.value
                || ''
            ).trim();

        if (!term) {
            state.journalBooking =
                null;

            applyBookingToJournal(
                null
            );

            hideJournalSuggestions();

            return;
        }

        const requestId =
            ++state.suggestionRequestId;

        try {
            const rows =
                await searchBookings(
                    term
                );

            if (
                requestId
                    !== state.suggestionRequestId
                || !input.isConnected
                || document.activeElement
                    !== input
                || String(
                    input.value
                    || ''
                ).trim() !== term
                || state.journalBooking
            ) {
                return;
            }

            renderExistingRefSuggestions(
                input,
                rows
            );
        } catch (error) {
            if (
                requestId
                    !== state.suggestionRequestId
                || !input.isConnected
                || document.activeElement
                    !== input
                || String(
                    input.value
                    || ''
                ).trim() !== term
                || state.journalBooking
            ) {
                return;
            }

            const box =
                ensureJournalSuggestionBox();

            positionJournalSuggestions(
                input
            );

            box.innerHTML = `
                <div
                    style="
                        padding:11px 12px;
                        color:#991b1b;
                        font-size:13px;
                    "
                >
                    ${escapeHtml(
                        error.message
                        || 'Booking search failed.'
                    )}
                </div>
            `;

            box.style.display =
                'block';
        }
    }

    function bindExistingBookingRef(
        input
    ) {
        input.autocomplete =
            'off';

        input.placeholder =
            'Type';

        input.readOnly =
            false;

        input.removeAttribute(
            'readonly'
        );

        if (
            input.dataset
                .rrBookingAutocompleteV4
            === '1'
        ) {
            return;
        }

        input.dataset
            .rrBookingAutocompleteV4 =
                '1';

        input.addEventListener(
            'input',
            () => {
                if (
                    state.applyingReferences
                ) {
                    return;
                }

                /*
                 * User is changing the current booking.
                 * Do not force the old booking back while
                 * they type the new number.
                 */
                state.journalBooking =
                    null;

                clearTimeout(
                    state.searchTimer
                );

                state.searchTimer =
                    setTimeout(
                        () =>
                            searchFromExistingRef(
                                input
                            ),
                        180
                    );
            }
        );

        input.addEventListener(
            'focus',
            () => {
                const value =
                    String(
                        input.value
                        || ''
                    ).trim();

                if (value) {
                    clearTimeout(
                        state.searchTimer
                    );

                    state.searchTimer =
                        setTimeout(
                            () =>
                                searchFromExistingRef(
                                    input
                                ),
                            100
                        );
                }
            }
        );

        input.addEventListener(
            'keydown',
            (event) => {
                const box =
                    ensureJournalSuggestionBox();

                if (
                    event.key
                    === 'Escape'
                ) {
                    hideJournalSuggestions();
                    return;
                }

                if (
                    event.key
                    !== 'Enter'
                ) {
                    return;
                }

                const first =
                    box.querySelector(
                        '[data-existing-booking-id]'
                    );

                if (first) {
                    event.preventDefault();

                    first.dispatchEvent(
                        new MouseEvent(
                            'mousedown',
                            {
                                bubbles: true,
                            }
                        )
                    );
                }
            }
        );

        input.addEventListener(
            'blur',
            () => {
                setTimeout(
                    hideJournalSuggestions,
                    180
                );
            }
        );
    }

    function ensureJournalBookingSelector() {
        /*
         * V3 created an extra Booking Number block.
         * V4 removes it completely.
         */
        document
            .getElementById(
                `${ID}-journal-selector`
            )
            ?.remove();

        if (!isJournalPage()) {
            hideJournalSuggestions();
            return;
        }

        const inputs =
            journalBookingInputs();

        inputs.forEach(
            bindExistingBookingRef
        );

        /*
         * When a booking has already been selected and
         * React adds another Debit/Credit row, copy the
         * same canonical booking into the new blank row.
         */
        if (
            state.journalBooking
        ) {
            const reference =
                canonicalReference(
                    state.journalBooking
                );

            inputs.forEach(
                (input) => {
                    if (
                        !String(
                            input.value
                            || ''
                        ).trim()
                    ) {
                        setReactInputValue(
                            input,
                            reference
                        );
                    }
                }
            );
        }
    }

    /*
     * ========================================================
     * CLIENT BOOKING JOURNAL HISTORY + ADD TRANSACTION
     * ========================================================
     */

    function currentBookingIdFromUrl() {
        const params =
            new URLSearchParams(
                window.location.search
            );

        const value =
            Number(
                params.get(
                    'booking_id'
                )
                || 0
            );

        return Number.isInteger(value)
            && value > 0
                ? value
                : null;
    }

    async function bookingById(
        bookingId
    ) {
        const payload =
            await api(
                `/api/finance/journal/bookings/${Number(
                    bookingId
                )}/entries`
            );

        if (!payload?.booking?.id) {
            throw new Error(
                'Booking was not found.'
            );
        }

        return payload.booking;
    }

    async function resolveCurrentBooking(
        reference
    ) {
        const bookingId =
            currentBookingIdFromUrl();

        if (bookingId) {
            return bookingById(
                bookingId
            );
        }

        return resolveBooking(
            reference
        );
    }

    function currentBookingReference() {
        for (
            const label
            of document.querySelectorAll(
                'label'
            )
        ) {
            if (
                label.offsetParent
                === null
            ) {
                continue;
            }

            const text =
                label.textContent
                || '';

            if (
                !/booking\s*(no|number|ref|reference)/i
                    .test(text)
            ) {
                continue;
            }

            const field =
                label.querySelector(
                    'input,select'
                );

            const value =
                String(
                    field?.value
                    || ''
                ).trim();

            if (
                value
                && !/^select booking$/i
                    .test(value)
            ) {
                return value;
            }
        }

        return '';
    }

    function findUploadAnchor() {
        // BOOKING_JOURNAL_BOOKING_ACTIONS_ANCHOR_V2_20260817
        const bookingActions =
            document.querySelector(
                '[data-booking-actions-version="BOOKING_ACTION_BAR_PRODUCTION_V2_20260817"]'
            )
            || document.querySelector(
                '.booking-workflow-actions-v1'
            );

        if (
            bookingActions
            && bookingActions.offsetParent !== null
            && bookingActions.parentNode
        ) {
            return bookingActions;
        }

        return null;
    }

    function lineHeadName(
        line
    ) {
        return String(
            line?.transaction_head_name
            || `Head #${line?.transaction_head_id || ''}`
        );
    }

    async function bookingJournalEntries(
        booking
    ) {
        const bookingId =
            Number(
                currentBookingIdFromUrl()
                || booking?.id
                || 0
            );

        if (!bookingId) {
            throw new Error(
                'Booking ID could not be resolved.'
            );
        }

        const query =
            new URLSearchParams();

        query.set(
            'status',
            'all'
        );

        query.set(
            'per_page',
            '100'
        );

        query.set(
            'booking_id',
            String(bookingId)
        );

        const payload =
            await api(
                '/api/finance/journal/entries?'
                + query.toString()
            );

        return Array.isArray(
            payload?.data
        )
            ? payload.data
            : [];
    }

    async function renderBookingHistory(
        panel,
        booking
    ) {
        const target =
            panel.querySelector(
                '[data-history]'
            );

        const count =
            panel.querySelector(
                '[data-history-count]'
            );

        target.innerHTML = `
            <div
                class="rr-booking-journal-empty-v3"
            >
                Loading transaction history…
            </div>
        `;

        try {
            const rows =
                await bookingJournalEntries(
                    booking
                );

            count.textContent =
                `${rows.length} transaction`
                + (
                    rows.length === 1
                        ? ''
                        : 's'
                );

            if (!rows.length) {
                target.innerHTML = `
                    <div
                        class="rr-booking-journal-empty-v3"
                    >
                        No Finance Journal transactions
                        linked to this booking yet.
                    </div>
                `;

                return;
            }

            target.innerHTML = `
                <div
                    class="rr-booking-journal-table-wrap-v3"
                >
                    <table
                        class="rr-booking-journal-table-v3"
                    >
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Journal</th>
                                <th>Debit</th>
                                <th>Credit</th>
                                <th>Amount</th>
                                <th>Authorization</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>
                            ${rows.map(
                                (entry) => {
                                    const debit =
                                        (
                                            entry.lines
                                            || []
                                        ).find(
                                            (line) =>
                                                line.side
                                                === 'debit'
                                        );

                                    const credit =
                                        (
                                            entry.lines
                                            || []
                                        ).find(
                                            (line) =>
                                                line.side
                                                === 'credit'
                                        );

                                    return `
                                        <tr>
                                            <td>
                                                ${escapeHtml(
                                                    entry.transaction_date
                                                    || '—'
                                                )}
                                            </td>

                                            <td>
                                                <strong>
                                                    ${escapeHtml(
                                                        entry.entry_no
                                                        || '—'
                                                    )}
                                                </strong>
                                                <br>
                                                ${escapeHtml(
                                                    entry.description
                                                    || ''
                                                )}
                                            </td>

                                            <td>
                                                ${escapeHtml(
                                                    lineHeadName(
                                                        debit
                                                    )
                                                )}
                                            </td>

                                            <td>
                                                ${escapeHtml(
                                                    lineHeadName(
                                                        credit
                                                    )
                                                )}
                                            </td>

                                            <td>
                                                <strong>
                                                    ${money.format(
                                                        Number(
                                                            entry.total_debit
                                                            || debit?.amount
                                                            || 0
                                                        )
                                                    )}
                                                </strong>
                                            </td>

                                            <td>
                                                ${escapeHtml(
                                                    entry.authorization
                                                    || '—'
                                                )}
                                            </td>

                                            <td>
                                                <span
                                                    class="rr-booking-journal-status-v3 ${escapeHtml(
                                                        entry.status
                                                        || 'pending'
                                                    )}"
                                                >
                                                    ${escapeHtml(
                                                        entry.status
                                                        || 'pending'
                                                    )}
                                                </span>
                                            </td>

                                            <td>
                                                <button
                                                    type="button"
                                                    class="rr-booking-journal-delete-v1"
                                                    data-delete-journal-entry="${Number(entry.id)}"
                                                    data-delete-journal-no="${escapeHtml(
                                                        entry.entry_no
                                                        || ''
                                                    )}"
                                                >
                                                    Delete
                                                </button>
                                            </td>
                                        </tr>
                                    `;
                                }
                            ).join('')}
                        </tbody>
                    </table>
                </div>
            `;

            // BOOKING_TRANSACTION_HISTORY_DELETE_V1_20260911
            target
                .querySelectorAll(
                    '[data-delete-journal-entry]'
                )
                .forEach((button) => {
                    button.addEventListener(
                        'click',
                        async () => {
                            const entryId =
                                Number(
                                    button.dataset
                                        .deleteJournalEntry
                                    || 0
                                );

                            const entryNo =
                                String(
                                    button.dataset
                                        .deleteJournalNo
                                    || ''
                                ).trim();

                            if (!entryId) {
                                bookingNotice(
                                    'Transaction could not be identified.',
                                    'error'
                                );
                                return;
                            }

                            const confirmed =
                                window.confirm(
                                    `Permanently delete ${entryNo || 'this transaction'}?\n\n`
                                    + 'The journal transaction will be removed. '
                                    + 'If it created a linked booking payment, '
                                    + 'that payment will also be removed and '
                                    + 'the booking balance will be recalculated.\n\n'
                                    + 'This cannot be undone.'
                                );

                            if (!confirmed) {
                                return;
                            }

                            const originalText =
                                button.textContent;

                            button.disabled = true;
                            button.textContent =
                                'Deleting…';

                            try {
                                const result =
                                    await api(
                                        `/api/finance/journal/entries/${entryId}`,
                                        {
                                            method:
                                                'DELETE',
                                        }
                                    );

                                bookingNotice(
                                    result?.message
                                    || 'Transaction deleted successfully.',
                                    'success'
                                );

                                await renderBookingHistory(
                                    panel,
                                    booking
                                );

                                window.setTimeout(
                                    () => {
                                        window.location.reload();
                                    },
                                    350
                                );
                            } catch (error) {
                                button.disabled =
                                    false;

                                button.textContent =
                                    originalText;

                                bookingNotice(
                                    error.message
                                    || 'Transaction could not be deleted.',
                                    'error'
                                );
                            }
                        }
                    );
                });

        } catch (error) {
            count.textContent = '';

            target.innerHTML = `
                <div
                    class="rr-booking-journal-empty-v3"
                >
                    ${escapeHtml(
                        error.message
                        || 'History could not be loaded.'
                    )}
                </div>
            `;
        }
    }

    async function loadHeads() {
        const payload =
            await api(
                '/api/finance/journal/heads'
                + '?active_only=1'
            );

        state.heads =
            Array.isArray(
                payload?.data
            )
                ? payload.data
                : [];

        if (!state.heads.length) {
            throw new Error(
                'No active Transaction Heads available.'
            );
        }
    }

    function headOptions() {
        return [
            '<option value="">Select Transaction Head</option>',

            ...state.heads.map(
                (head) =>
                    `<option value="${Number(head.id)}">`
                    + escapeHtml(
                        head.name
                    )
                    + (
                        head.code
                            ? ` (${escapeHtml(head.code)})`
                            : ''
                    )
                    + '</option>'
            ),
        ].join('');
    }

    function ensureBookingModal() {
        let overlay =
            document.getElementById(
                `${ID}-overlay`
            );

        if (overlay) {
            return overlay;
        }

        overlay =
            document.createElement(
                'div'
            );

        overlay.id =
            `${ID}-overlay`;

        overlay.className =
            'rr-booking-journal-overlay-v3';

        overlay.innerHTML = `
            <section
                class="rr-booking-journal-modal-v3"
                role="dialog"
                aria-modal="true"
            >
                <header
                    class="rr-booking-journal-modal-head-v3"
                >
                    <div>
                        <p>
                            Finance Journal
                        </p>

                        <h2>
                            Add Transaction
                        </h2>
                    </div>

                    <button
                        type="button"
                        class="rr-booking-journal-close-v3"
                        data-close
                    >
                        ×
                    </button>
                </header>

                <div
                    class="rr-booking-journal-modal-body-v3"
                >
                    <div
                        class="rr-booking-journal-booking-v3"
                    >
                        <div>
                            <span>
                                Booking
                            </span>

                            <strong
                                data-booking-ref
                            >
                                —
                            </strong>
                        </div>

                        <div>
                            <span>
                                Customer
                            </span>

                            <strong
                                data-customer
                            >
                                —
                            </strong>
                        </div>
                    </div>

                    <form
                        class="rr-booking-journal-form-v3"
                        data-form
                    >
                        <label
                            class="rr-booking-journal-field-v3"
                        >
                            <span>
                                Transaction Date *
                            </span>

                            <input
                                type="date"
                                name="transaction_date"
                                required
                            >
                        </label>

                        <label
                            class="rr-booking-journal-field-v3"
                        >
                            <span>
                                Amount (£) *
                            </span>

                            <input
                                type="number"
                                name="amount"
                                min="0.01"
                                step="0.01"
                                required
                                placeholder="0.00"
                            >
                        </label>

                        <label
                            class="rr-booking-journal-field-v3"
                        >
                            <span>
                                Debit Head *
                            </span>

                            <select
                                name="debit_head_id"
                                required
                            ></select>
                        </label>

                        <label
                            class="rr-booking-journal-field-v3"
                        >
                            <span>
                                Credit Head *
                            </span>

                            <select
                                name="credit_head_id"
                                required
                            ></select>
                        </label>

                        <label
                            class="rr-booking-journal-field-v3 full"
                        >
                            <span>
                                Authorization *
                            </span>

                            <input
                                type="text"
                                name="authorization"
                                maxlength="190"
                                required
                                placeholder="Name or approval reference"
                            >
                        </label>

                        <label
                            class="rr-booking-journal-field-v3 full"
                        >
                            <span>
                                Description *
                            </span>

                            <textarea
                                name="description"
                                maxlength="5000"
                                required
                                placeholder="Transaction details"
                            ></textarea>
                        </label>

                        <div
                            class="rr-booking-journal-notice-v3"
                            data-notice
                        ></div>

                        <div
                            class="rr-booking-journal-actions-v3"
                        >
                            <button
                                type="button"
                                class="ghost-button"
                                data-cancel
                            >
                                Cancel
                            </button>

                            <button
                                type="submit"
                                class="primary-button"
                                data-save
                            >
                                Save Transaction
                            </button>
                        </div>
                    </form>
                </div>
            </section>
        `;

        document.body.appendChild(
            overlay
        );

        const close = () => {
            overlay.style.display =
                'none';
        };

        overlay
            .querySelector(
                '[data-close]'
            )
            .addEventListener(
                'click',
                close
            );

        overlay
            .querySelector(
                '[data-cancel]'
            )
            .addEventListener(
                'click',
                close
            );

        overlay.addEventListener(
            'click',
            (event) => {
                if (
                    event.target
                    === overlay
                ) {
                    close();
                }
            }
        );

        overlay
            .querySelector(
                '[data-form]'
            )
            .addEventListener(
                'submit',
                saveBookingTransaction
            );

        return overlay;
    }

    function bookingNotice(
        message,
        type
    ) {
        const notice =
            ensureBookingModal()
                .querySelector(
                    '[data-notice]'
                );

        notice.className =
            `rr-booking-journal-notice-v3 ${type}`;

        notice.textContent =
            message;
    }

    async function openBookingTransaction() {
        const button =
            document.getElementById(
                `${ID}-add-button`
            );

        const reference =
            currentBookingReference();

        if (!reference) {
            window.alert(
                'Open an existing booking first.'
            );

            return;
        }

        button.disabled =
            true;

        button.textContent =
            'Opening…';

        try {
            const [
                booking,
            ] =
                await Promise.all([
                    resolveCurrentBooking(
                        reference
                    ),
                    loadHeads(),
                ]);

            state.bookingPanelBooking =
                booking;

            const overlay =
                ensureBookingModal();

            const form =
                overlay.querySelector(
                    '[data-form]'
                );

            overlay
                .querySelector(
                    '[data-booking-ref]'
                )
                .textContent =
                    booking.booking_no
                    || `#${booking.id}`;

            overlay
                .querySelector(
                    '[data-customer]'
                )
                .textContent =
                    booking.customer_name
                    || 'Customer';

            form.elements
                .transaction_date
                .value =
                    today();

            form.elements
                .amount
                .value = '';

            form.elements
                .authorization
                .value = '';

            form.elements
                .description
                .value = '';

            form.elements
                .debit_head_id
                .innerHTML =
                    headOptions();

            form.elements
                .credit_head_id
                .innerHTML =
                    headOptions();

            const notice =
                overlay.querySelector(
                    '[data-notice]'
                );

            notice.className =
                'rr-booking-journal-notice-v3';

            notice.textContent =
                '';

            overlay.style.display =
                'flex';
        } catch (error) {
            window.alert(
                error.message
                || 'Transaction form could not be opened.'
            );
        } finally {
            button.disabled =
                false;

            button.textContent =
                'Add Transaction';
        }
    }

    async function saveBookingTransaction(
        event
    ) {
        event.preventDefault();

        const booking =
            state.bookingPanelBooking;

        if (!booking?.id) {
            bookingNotice(
                'Booking is not selected.',
                'error'
            );

            return;
        }

        const form =
            event.currentTarget;

        const data =
            new FormData(
                form
            );

        const debitHeadId =
            Number(
                data.get(
                    'debit_head_id'
                )
                || 0
            );

        const creditHeadId =
            Number(
                data.get(
                    'credit_head_id'
                )
                || 0
            );

        const amount =
            Number(
                data.get(
                    'amount'
                )
                || 0
            );

        if (
            !debitHeadId
            || !creditHeadId
        ) {
            bookingNotice(
                'Select Debit Head and Credit Head.',
                'error'
            );

            return;
        }

        if (
            debitHeadId
            === creditHeadId
        ) {
            bookingNotice(
                'Debit and Credit heads must be different.',
                'error'
            );

            return;
        }

        if (
            !Number.isFinite(
                amount
            )
            || amount <= 0
        ) {
            bookingNotice(
                'Enter a valid amount.',
                'error'
            );

            return;
        }

        const authorization =
            String(
                data.get(
                    'authorization'
                )
                || ''
            ).trim();

        const description =
            String(
                data.get(
                    'description'
                )
                || ''
            ).trim();

        if (
            !authorization
            || !description
        ) {
            bookingNotice(
                'Authorization and Description are required.',
                'error'
            );

            return;
        }

        const reference =
            canonicalReference(
                booking
            );

        const bookingId =
            Number(
                booking.id
            );

        const save =
            form.querySelector(
                '[data-save]'
            );

        save.disabled =
            true;

        save.textContent =
            'Saving…';

        try {
            const result =
                await api(
                    '/api/finance/journal/entries',
                    {
                        method:
                            'POST',

                        body:
                            JSON.stringify({
                                transaction_date:
                                    String(
                                        data.get(
                                            'transaction_date'
                                        )
                                        || ''
                                    ),

                                reference:
                                    reference,

                                authorization,

                                description,

                                // BOOKING_JOURNAL_PAYMENT_METHOD_SYNC_V1_20260819
                                sync_booking_payment:
                                    true,

                                lines: [
                                    {
                                        side:
                                            'debit',

                                        transaction_head_id:
                                            debitHeadId,

                                        booking_id:
                                            bookingId,

                                        booking_reference:
                                            reference,

                                        amount,

                                        memo:
                                            description,
                                    },

                                    {
                                        side:
                                            'credit',

                                        transaction_head_id:
                                            creditHeadId,

                                        booking_id:
                                            bookingId,

                                        booking_reference:
                                            reference,

                                        amount,

                                        memo:
                                            description,
                                    },
                                ],
                            }),
                    }
                );

            bookingNotice(
                result.message
                || 'Journal transaction saved.',
                'success'
            );

            if (
                result.booking_payment_sync
                    ?.synced
            ) {
                window.setTimeout(
                    () => window.location.reload(),
                    500
                );

                return;
            }

            form.elements
                .amount
                .value = '';

            form.elements
                .authorization
                .value = '';

            form.elements
                .description
                .value = '';

            const panel =
                document.getElementById(
                    `${ID}-booking-panel`
                );

            if (panel) {
                await renderBookingHistory(
                    panel,
                    booking
                );
            }
        } catch (error) {
            bookingNotice(
                error.message
                || 'Transaction could not be saved.',
                'error'
            );
        } finally {
            save.disabled =
                false;

            save.textContent =
                'Save Transaction';
        }
    }

    async function hydrateBookingPanel(
        panel,
        reference
    ) {
        if (
            panel.dataset.loading
            === '1'
        ) {
            return;
        }

        panel.dataset.loading =
            '1';

        try {
            const bookingId =
                currentBookingIdFromUrl();

            let booking;

            if (bookingId) {
                booking = {
                    id:
                        bookingId,

                    booking_no:
                        reference || '',
                };
            } else {
                booking =
                    await resolveBooking(
                        reference
                    );
            }

            state.bookingPanelBooking =
                booking;

            panel.dataset.bookingId =
                String(
                    booking.id
                );

            await renderBookingHistory(
                panel,
                booking
            );
        } catch (error) {
            const target =
                panel.querySelector(
                    '[data-history]'
                );

            target.innerHTML = `
                <div
                    class="rr-booking-journal-empty-v3"
                >
                    ${escapeHtml(
                        error.message
                        || 'Transaction history could not be loaded.'
                    )}
                </div>
            `;
        } finally {
            panel.dataset.loading =
                '0';
        }
    }

    function ensureBookingPanel() {
        const existing =
            document.getElementById(
                `${ID}-booking-panel`
            );

        if (
            !isClientBookingPage()
        ) {
            existing?.remove();
            return;
        }

        const reference =
            currentBookingReference();

        const bookingId =
            currentBookingIdFromUrl();

        if (
            !reference
            && !bookingId
        ) {
            existing?.remove();
            return;
        }

        if (existing) {
            if (
                existing.dataset
                    .currentReference
                !== reference
            ) {
                existing.dataset
                    .currentReference =
                        reference;

                hydrateBookingPanel(
                    existing,
                    reference
                );
            }

            return;
        }

        const anchor =
            findUploadAnchor();

        if (
            !anchor
            || !anchor.parentNode
        ) {
            return;
        }

        const panel =
            document.createElement(
                'section'
            );

        panel.id =
            `${ID}-booking-panel`;

        panel.className =
            'rr-booking-journal-panel-v3';

        panel.dataset.currentReference =
            reference;

        panel.innerHTML = `
            <div
                class="rr-booking-journal-panel-head-v3"
            >
                <div>
                    <strong>
                        Booking Payment Transaction
                    </strong>

                    <small>
                        Finance Journal and this
                        booking are fully connected.
                    </small>
                </div>

            </div>

            <div
                class="rr-booking-journal-history-v3"
            >
                <div
                    class="rr-booking-journal-history-title-v3"
                >
                    <strong>
                        Transaction History
                    </strong>

                    <span
                        data-history-count
                    ></span>
                </div>

                <div
                    data-history
                >
                    <div
                        class="rr-booking-journal-empty-v3"
                    >
                        Loading transaction history…
                    </div>
                </div>
            </div>
        `;

        anchor.parentNode
            .insertBefore(
                panel,
                anchor
            );

        hydrateBookingPanel(
            panel,
            reference
        );
    }

    // BOOKING_TRANSACTION_VIEW_EDIT_V1_20260819
    function openBookingJournalEntryV1(
        entryNo,
        mode
    ) {
        const normalized = String(
            entryNo || ''
        )
            .trim()
            .toUpperCase();

        if (!/^JRN-\d+$/.test(normalized)) {
            return;
        }

        const url = new URL(
            '/finance/journal/new',
            window.location.origin
        );

        url.searchParams.set(
            mode === 'edit'
                ? 'edit_entry'
                : 'view_entry',
            normalized
        );

        window.location.assign(url.toString());
    }

    function enhanceBookingJournalActionsV1() {
        const panel = document.getElementById(
            ID + '-booking-panel'
        );

        const table = panel
            ?.querySelector('[data-history]')
            ?.querySelector('table');

        if (!table) {
            return;
        }

        const headingRow = table.querySelector(
            'thead tr'
        );

        if (
            headingRow
            && !headingRow.querySelector(
                '[data-transaction-actions-heading]'
            )
        ) {
            const heading =
                document.createElement('th');

            heading.scope = 'col';
            heading.textContent = 'Actions';

            heading.setAttribute(
                'data-transaction-actions-heading',
                '1'
            );

            headingRow.appendChild(heading);
        }

        table
            .querySelectorAll('tbody tr')
            .forEach((row) => {
                if (
                    row.querySelector(
                        '[data-transaction-actions]'
                    )
                ) {
                    return;
                }

                const match = String(
                    row.textContent || ''
                ).match(/\bJRN-\d+\b/i);

                if (!match) {
                    return;
                }

                const entryNo =
                    match[0].toUpperCase();

                const cell =
                    document.createElement('td');

                const actions =
                    document.createElement('div');

                const viewButton =
                    document.createElement('button');

                const editButton =
                    document.createElement('button');

                cell.setAttribute(
                    'data-transaction-actions',
                    '1'
                );

                cell.style.whiteSpace = 'nowrap';

                actions.style.display = 'flex';
                actions.style.alignItems = 'center';
                actions.style.gap = '0.45rem';

                viewButton.type = 'button';
                viewButton.className = 'ghost-button';
                viewButton.textContent = 'View';
                viewButton.title =
                    'View complete transaction details';
                viewButton.style.padding =
                    '0.45rem 0.7rem';

                editButton.type = 'button';
                editButton.className = 'primary-button';
                editButton.textContent = 'Edit';
                editButton.title =
                    'Open transaction in audited editor';
                editButton.style.padding =
                    '0.45rem 0.7rem';

                viewButton.addEventListener(
                    'click',
                    (event) => {
                        event.preventDefault();
                        event.stopPropagation();

                        openBookingJournalEntryV1(
                            entryNo,
                            'view'
                        );
                    }
                );

                editButton.addEventListener(
                    'click',
                    (event) => {
                        event.preventDefault();
                        event.stopPropagation();

                        openBookingJournalEntryV1(
                            entryNo,
                            'edit'
                        );
                    }
                );

                actions.appendChild(viewButton);
                actions.appendChild(editButton);
                cell.appendChild(actions);
                row.appendChild(cell);
            });
    }

    function tick() {
        ensureJournalBookingSelector();
        ensureBookingPanel();
        enhanceBookingJournalActionsV1();
    }

    function start() {
        ensureStyles();
        ensureBookingModal();

        tick();

        const observer =
            new MutationObserver(
                () => {
                    clearTimeout(
                        window
                            .__rrFinanceBookingSyncTimer
                    );

                    window
                        .__rrFinanceBookingSyncTimer =
                            setTimeout(
                                tick,
                                120
                            );
                }
            );

        observer.observe(
            document.body,
            {
                childList: true,
                subtree: true,
            }
        );

        setInterval(
            tick,
            1200
        );

        window.addEventListener(
            'popstate',
            tick
        );

        window.addEventListener(
            'crm-route-changed',
            tick
        );

        // BOOKING_REFERENCE_SUGGESTION_DISMISS_V1_20260817
        window.addEventListener(
            'scroll',
            hideJournalSuggestions,
            {
                capture: true,
                passive: true,
            }
        );

        window.addEventListener(
            'resize',
            hideJournalSuggestions
        );
    }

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
