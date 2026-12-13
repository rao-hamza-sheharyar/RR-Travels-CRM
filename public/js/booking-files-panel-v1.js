/* RR_BOOKING_FILES_PANEL_V2 */
(() => {
    const panelId = 'rr-booking-files-panel-v1';
    const styleId = 'rr-booking-files-panel-v1-styles';
    const controlsId = 'rr-booking-file-upload-controls';
    const uploadButtonId = 'rr-booking-file-upload-button';
    const allowedExtensions = '.pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.csv';
    let activeBookingId = null;
    let state = { loading: false, uploading: false, error: '', notice: '', booking: null, categories: [], files: [] };
    let observer = null;
    let mountTimer = null;

    const escapeHtml = (value) => String(value ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');

    const bookingIdFromUrl = () => {
        const value = Number(new URLSearchParams(window.location.search).get('booking_id') || 0);
        return Number.isInteger(value) && value > 0 ? value : null;
    };

    const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    const request = async (url, options = {}) => {
        const headers = new Headers(options.headers || {});
        headers.set('Accept', 'application/json');
        const token = csrfToken();
        if (token && options.method && options.method !== 'GET') headers.set('X-CSRF-TOKEN', token);

        const response = await fetch(url, {
            credentials: 'same-origin',
            ...options,
            headers,
        });

        const text = await response.text();
        let payload = {};
        if (text.trim() !== '') {
            try {
                payload = JSON.parse(text);
            } catch {
                payload = {};
            }
        }

        if (!response.ok) {
            const validation = payload?.errors ? Object.values(payload.errors).flat().join(' ') : '';
            const fallback = response.status === 413
                ? 'File is too large for the server. Maximum allowed size is 20 MB.'
                : `Request failed (${response.status})`;
            throw new Error(validation || payload?.message || fallback);
        }

        return payload;
    };

    const ensureStyles = () => {
        if (document.getElementById(styleId)) return;
        const style = document.createElement('style');
        style.id = styleId;
        style.textContent = `
            #${panelId}{margin:14px 0 28px;border:1px solid #dbe3ee;border-radius:14px;background:#fff;box-shadow:0 10px 30px rgba(15,23,42,.06);overflow:hidden;font-family:inherit;color:#122033}
            #${panelId} *{box-sizing:border-box}
            #${panelId} .rr-bf-head{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;padding:20px 22px;border-bottom:1px solid #e5eaf1;background:linear-gradient(180deg,#fff,#fbfcfe)}
            #${panelId} h3{margin:0;font-size:20px;line-height:1.25}
            #${panelId} .rr-bf-head p{margin:5px 0 0;color:#66758a;font-size:13px}
            #${panelId} .rr-bf-badge{padding:7px 10px;border-radius:999px;background:#eaf8f5;color:#0d756d;font-size:12px;font-weight:700;white-space:nowrap}
            #${panelId} .rr-bf-body{padding:20px 22px}
            #${panelId} .rr-bf-alert{margin-bottom:14px;padding:11px 13px;border-radius:9px;font-size:13px}
            #${panelId} .rr-bf-alert.error{background:#fff0f0;color:#a32626;border:1px solid #ffd2d2}
            #${panelId} .rr-bf-alert.notice{background:#eefaf6;color:#126b58;border:1px solid #cdeee3}
            #${panelId} .rr-bf-form{display:grid;grid-template-columns:minmax(170px,.8fr) minmax(200px,1fr) minmax(230px,1.2fr) auto;gap:12px;align-items:end;padding:16px;border:1px dashed #cbd6e4;border-radius:12px;background:#f9fbfd}
            #${panelId} label{display:grid;gap:6px;font-size:12px;font-weight:700;color:#415168}
            #${panelId} input,#${panelId} select,#${panelId} textarea{width:100%;min-height:42px;border:1px solid #cfd9e6;border-radius:8px;background:#fff;padding:9px 11px;font:inherit;color:#172434}
            #${panelId} textarea{min-height:42px;max-height:110px;resize:vertical}
            #${panelId} input[type=file]{padding:7px;font-size:12px}
            #${panelId} button,#${panelId} a.rr-bf-button{min-height:40px;border:0;border-radius:8px;padding:9px 14px;font:inherit;font-size:13px;font-weight:700;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:6px}
            #${panelId} button.primary{background:#0f7f76;color:#fff}
            #${panelId} button.primary:disabled{opacity:.55;cursor:not-allowed}
            #${panelId} .rr-bf-help{grid-column:1/-1;margin:0;color:#718096;font-size:12px;font-weight:400}
            #${panelId} .rr-bf-list{display:grid;gap:10px;margin-top:18px}
            #${panelId} .rr-bf-empty{padding:24px;text-align:center;border:1px solid #e4eaf1;border-radius:12px;color:#748197;background:#fbfcfe}
            #${panelId} .rr-bf-file{display:grid;grid-template-columns:minmax(210px,1.4fr) minmax(140px,.7fr) minmax(150px,.8fr) auto;gap:14px;align-items:center;padding:14px 15px;border:1px solid #e1e7ef;border-radius:11px;background:#fff}
            #${panelId} .rr-bf-file strong{display:block;font-size:14px;overflow-wrap:anywhere}
            #${panelId} .rr-bf-file small{display:block;margin-top:4px;color:#718096;font-size:11px;overflow-wrap:anywhere}
            #${panelId} .rr-bf-type{display:inline-flex;width:max-content;max-width:100%;padding:5px 8px;border-radius:999px;background:#edf3f8;color:#415168;font-size:11px;font-weight:700}
            #${panelId} .rr-bf-actions{display:flex;gap:7px;flex-wrap:wrap;justify-content:flex-end}
            #${panelId} .rr-bf-actions a{background:#edf5f9;color:#20455a}
            #${panelId} .rr-bf-actions button.delete{background:#fff0f0;color:#a32626;border:1px solid #ffd0d0}
            #${panelId} .rr-bf-loading{padding:18px;color:#66758a;text-align:center}
            @media(max-width:1100px){#${panelId} .rr-bf-form{grid-template-columns:1fr 1fr}#${panelId} .rr-bf-form button{width:100%}#${panelId} .rr-bf-file{grid-template-columns:1fr 1fr}#${panelId} .rr-bf-actions{justify-content:flex-start}}
            @media(max-width:700px){#${panelId} .rr-bf-head{padding:16px;flex-direction:column}#${panelId} .rr-bf-body{padding:16px}#${panelId} .rr-bf-form,#${panelId} .rr-bf-file{grid-template-columns:1fr}#${panelId} .rr-bf-actions{justify-content:stretch}#${panelId} .rr-bf-actions>*{flex:1}}
        `;
        document.head.appendChild(style);
    };

    const findEditorAnchor = () => {
        const visible = (element) => element && element.getClientRects().length > 0;
        const sections = Array.from(document.querySelectorAll('.booking-panel-section')).filter(visible);
        if (sections.length) {
            const lastSection = sections[sections.length - 1];
            return lastSection.closest('form') || lastSection;
        }

        const headings = Array.from(document.querySelectorAll('h1,h2,h3,legend,strong')).filter(visible);
        const heading = headings.find((item) => {
            const text = String(item.textContent || '').trim().toLowerCase();
            return text === 'edit booking' || text === 'booking details';
        });
        if (!heading) return null;

        const container = heading.closest('.resource-main,form,main,.resource-layout') || heading.parentElement;
        if (!container) return null;
        return container.closest('form') || container.querySelector('form') || container;
    };

    const panel = () => document.getElementById(panelId);

    const fileRows = () => {
        if (state.loading) return '<div class="rr-bf-loading">Loading booking files...</div>';
        if (!state.files.length) return '<div class="rr-bf-empty">No files uploaded for this booking yet.</div>';

        return state.files.map((file) => `
            <article class="rr-bf-file" data-file-id="${Number(file.id)}">
                <div><strong>${escapeHtml(file.title || file.original_name)}</strong><small>${escapeHtml(file.original_name)} · ${escapeHtml(file.size_label || '')}</small>${file.notes ? `<small>${escapeHtml(file.notes)}</small>` : ''}</div>
                <div><span class="rr-bf-type">${escapeHtml(file.category || 'Booking File')}</span></div>
                <div><strong>${escapeHtml(file.uploaded_by_name || 'CRM User')}</strong><small>${escapeHtml(file.created_at || '')}</small></div>
                <div class="rr-bf-actions">
                    ${file.can_preview ? `<a class="rr-bf-button" target="_blank" rel="noopener" href="${escapeHtml(file.preview_url)}">Open</a>` : ''}
                    <a class="rr-bf-button" href="${escapeHtml(file.download_url)}">Download</a>
                    ${file.can_delete ? `<button class="delete rr-bf-delete" type="button" data-file-id="${Number(file.id)}">Delete</button>` : ''}
                </div>
            </article>
        `).join('');
    };

    const render = () => {
        const root = panel();
        if (!root) return;
        const categories = state.categories.length ? state.categories : ['Customer Invoice', 'Supplier Invoice', 'Payment Proof', 'Ticket', 'Visa Document', 'Hotel Voucher', 'Other'];
        const bookingLabel = state.booking?.booking_no || `Booking #${activeBookingId}`;

        root.innerHTML = `
            <div class="rr-bf-head">
                <div><h3>Booking Files & Invoice Records</h3><p>Files uploaded here stay attached only to ${escapeHtml(bookingLabel)}${state.booking?.customer_name ? ` · ${escapeHtml(state.booking.customer_name)}` : ''}.</p></div>
                <span class="rr-bf-badge">${state.files.length} file${state.files.length === 1 ? '' : 's'}</span>
            </div>
            <div class="rr-bf-body">
                ${state.error ? `<div class="rr-bf-alert error">${escapeHtml(state.error)}</div>` : ''}
                ${state.notice ? `<div class="rr-bf-alert notice">${escapeHtml(state.notice)}</div>` : ''}
                <div class="rr-bf-form" id="${controlsId}">
                    <label>Record Type<select name="category">${categories.map((category) => `<option${category === 'Customer Invoice' ? ' selected' : ''}>${escapeHtml(category)}</option>`).join('')}</select></label>
                    <label>Title<input name="title" maxlength="160" placeholder="Customer invoice July 2026" /></label>
                    <label>Choose File<input name="file" type="file" accept="${allowedExtensions}" required /></label>
                    <button class="primary" id="${uploadButtonId}" type="button" ${state.uploading ? 'disabled' : ''}>${state.uploading ? 'Uploading...' : 'Upload File'}</button>
                    <label style="grid-column:1/-1">Notes (optional)<textarea name="notes" maxlength="1000" placeholder="Any useful note about this invoice or record"></textarea></label>
                    <p class="rr-bf-help">Allowed: PDF, images, Word, Excel and CSV. Maximum file size 20 MB. Files are stored privately and require CRM login.</p>
                </div>
                <div class="rr-bf-list">${fileRows()}</div>
            </div>
        `;

        root.querySelector(`#${uploadButtonId}`)?.addEventListener('click', upload);
        root.querySelectorAll('.rr-bf-delete').forEach((button) => button.addEventListener('click', deleteFile));
    };

    const load = async () => {
        if (!activeBookingId) return;
        state = { ...state, loading: true, error: '', notice: '' };
        render();
        try {
            const payload = await request(`/api/bookings/${activeBookingId}/files`);
            state = {
                ...state,
                loading: false,
                booking: payload.booking || null,
                categories: Array.isArray(payload.categories) ? payload.categories : [],
                files: Array.isArray(payload.files) ? payload.files : [],
            };
        } catch (error) {
            state = { ...state, loading: false, error: error?.message || 'Unable to load booking files.', files: [] };
        }
        render();
    };

    const upload = async (event) => {
        event.preventDefault();
        event.stopPropagation();
        if (!activeBookingId || state.uploading) return;

        const controls = panel()?.querySelector(`#${controlsId}`);
        if (!controls) return;

        const fileInput = controls.querySelector('input[name="file"]');
        const file = fileInput?.files?.[0];
        if (!file) {
            state = { ...state, error: 'Choose a file before uploading.', notice: '' };
            render();
            return;
        }
        if (file.size > 20 * 1024 * 1024) {
            state = { ...state, error: 'File is larger than 20 MB.', notice: '' };
            render();
            return;
        }

        const data = new FormData();
        data.append('category', controls.querySelector('[name="category"]')?.value || 'Customer Invoice');
        data.append('title', controls.querySelector('[name="title"]')?.value || '');
        data.append('notes', controls.querySelector('[name="notes"]')?.value || '');
        data.append('file', file, file.name);

        state = { ...state, uploading: true, error: '', notice: '' };
        render();
        try {
            await request(`/api/bookings/${activeBookingId}/files`, { method: 'POST', body: data });
            state = { ...state, uploading: false };
            await load();
            state = { ...state, uploading: false, notice: 'File uploaded and attached to this booking.', error: '' };
            render();
        } catch (error) {
            state = { ...state, uploading: false, error: error?.message || 'File upload failed.', notice: '' };
            render();
        }
    };

    const deleteFile = async (event) => {
        event.preventDefault();
        event.stopPropagation();
        const fileId = Number(event.currentTarget.dataset.fileId || 0);
        if (!fileId || !window.confirm('Delete this booking file permanently?')) return;
        state = { ...state, error: '', notice: '' };
        try {
            await request(`/api/booking-files/${fileId}`, { method: 'DELETE' });
            await load();
            state = { ...state, notice: 'Booking file deleted.' };
            render();
        } catch (error) {
            state = { ...state, error: error?.message || 'Unable to delete booking file.' };
            render();
        }
    };

    const mount = () => {
        const bookingId = bookingIdFromUrl();
        if (!bookingId) {
            panel()?.remove();
            activeBookingId = null;
            return false;
        }

        const anchor = findEditorAnchor();
        if (!anchor) return false;
        ensureStyles();

        let root = panel();
        if (!root) {
            root = document.createElement('section');
            root.id = panelId;
            anchor.insertAdjacentElement('afterend', root);
        } else if (root.previousElementSibling !== anchor) {
            anchor.insertAdjacentElement('afterend', root);
        }

        if (activeBookingId !== bookingId) {
            activeBookingId = bookingId;
            state = { loading: false, uploading: false, error: '', notice: '', booking: null, categories: [], files: [] };
            render();
            load();
        }
        return true;
    };

    const scheduleMount = () => {
        window.clearTimeout(mountTimer);
        mountTimer = window.setTimeout(mount, 80);
    };

    const start = () => {
        mount();
        observer?.disconnect();
        observer = new MutationObserver(scheduleMount);
        observer.observe(document.documentElement, { childList: true, subtree: true });
        window.addEventListener('popstate', scheduleMount);
        window.addEventListener('crm-route-changed', scheduleMount);
        window.addEventListener('resize', scheduleMount);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }
})();
