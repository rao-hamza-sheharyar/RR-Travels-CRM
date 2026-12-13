import React, { useEffect, useState } from 'react';

const statuses = {
    new: 'New',
    assigned: 'Assigned',
    contacted: 'Contacted',
    voicemail: 'Voicemail',
    no_answer: 'No Answer',
    pending: 'Pending',
    follow_up: 'Follow-up',
    quote_sent: 'Quote Sent',
    completed: 'Completed',
    lost: 'Lost',
};

const colors = {
    new: '#2563eb',
    assigned: '#0369a1',
    contacted: '#0f766e',
    voicemail: '#7c3aed',
    no_answer: '#64748b',
    pending: '#b45309',
    follow_up: '#c2410c',
    quote_sent: '#4338ca',
    completed: '#15803d',
    lost: '#b91c1c',
};

const panel = {
    border: '1px solid #94a3b855',
    borderRadius: 14,
    padding: 16,
};

const grid = {
    display: 'grid',
    gridTemplateColumns: 'repeat(auto-fit,minmax(170px,1fr))',
    gap: 14,
};

const controls = {
    display: 'flex',
    flexWrap: 'wrap',
    alignItems: 'center',
    gap: 10,
};

const button = {
    padding: '10px 14px',
    border: '1px solid #15803d44',
    borderRadius: 8,
    background: '#15803d0d',
    color: 'inherit',
    fontWeight: 600,
    cursor: 'pointer',
};

function Field({ label, children }) {
    return (
        <div className="tt-aligned-field">
            <div style={{
                fontSize: 11,
                fontWeight: 700,
                letterSpacing: '.05em',
                opacity: .75,
                marginBottom: 6,
            }}>{label.toUpperCase()}</div>
            <div>{children ?? '—'}</div>
        </div>
    );
}

function utc(value) {
    return value ? `${value} UTC` : '—';
}

function LeadCard({ lead, agents, request, refresh, canWrite, canAssign }) {
    const [working, setWorking] = useState(false);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const [editor, setEditor] = useState('');
    const [note, setNote] = useState('');
    const [follow, setFollow] = useState('');
    const [history, setHistory] = useState(null);

    const status = lead.workflow_status || lead.status;
    const details = lead.details || {};
    const locked = working || !canWrite;

    const phone = String(lead.phone || '')
        .replace(/[\s().-]/g, '');

    const dial = /^\+?\d{7,15}$/.test(phone) ? phone : '';
    const whatsapp = /^\+\d{7,15}$/.test(phone)
        ? phone.slice(1)
        : /^00\d{7,15}$/.test(phone)
            ? phone.slice(2)
            : '';

    async function loadHistory(page = 1) {
        setWorking(true);
        setError('');

        try {
            const response = await request(
                `/api/tawaf/enquiries/${lead.id}/activity?page=${page}`
            );
            setHistory(response);
            setEditor('history');
        } catch (err) {
            setError(err.message || 'Unable to load history.');
        } finally {
            setWorking(false);
        }
    }

    async function act(payload) {
        if (locked) return;

        setWorking(true);
        setError('');
        setMessage('');

        try {
            const result = await request(
                `/api/tawaf/enquiries/${lead.id}/action`,
                {
                    method: 'POST',
                    body: JSON.stringify(payload),
                }
            );

            if (!result?.success) {
                throw new Error('Update was not confirmed.');
            }

            setNote('');
            setFollow('');
            setEditor('');
            setHistory(null);
            setMessage('Saved successfully.');
            refresh();
        } catch (err) {
            setError(err.message || 'Unable to save lead.');
        } finally {
            setWorking(false);
        }
    }

    async function copyNumber() {
        try {
            await navigator.clipboard.writeText(lead.phone);
            setMessage('Number copied.');
        } catch {
            setError('Unable to copy. Select the displayed number.');
        }
    }

    return (
        <article style={{
            ...panel,
            padding: 0,
            overflow: 'hidden',
            borderLeft: `4px solid ${colors[status] || '#64748b'}`,
        }}>
            <div className="tt-aligned-grid tt-card-header">
                <Field label="Lead reference">
                    <strong>{lead.reference}</strong>
                    <div style={{
                        color: colors[status] || 'inherit',
                        fontWeight: 600,
                        marginTop: 5,
                    }}>
                        {statuses[status] || status}
                    </div>
                </Field>

                <Field label="Customer">
                    <strong>{lead.name}</strong>
                    <div>{lead.phone}</div>
                    <div>{lead.email || ''}</div>
                </Field>

                <Field label="Source">
                    <strong>
                        {lead.source === 'website'
                            ? 'Website' : 'Meta Ads'}
                    </strong>
                    <div>Sheet sync: {lead.sheet_sync_status}</div>
                </Field>
            </div>

            <div style={{ padding: 18, display: 'grid', gap: 20 }}>
                <div className="tt-aligned-grid">
                    {[
                        ['Destination', lead.destination],
                        ['Departure airport', details.airport],
                        ['Travel month', details.month],
                        ['Travellers', details.travellers],
                        ['Hotel preference', details.stay],
                        ['Duration', details.duration],
                        ['Room type', details.room],
                        ['Package', details.package],
                        ['Flexibility', details.flexibility],
                        ['Priorities', details.priorities],
                        ['Additional notes', details.additional_notes],
                    ].filter(([,value], index) =>
                        index < 6 || (value != null && value !== '')
                    ).map(([label,value]) => (
                        <Field key={label} label={label}>
                            {value == null || value === ''
                                ? '—'
                                : Array.isArray(value)
                                    ? value.join(', ')
                                    : String(value)}
                        </Field>
                    ))}
                </div>

                <div className="tt-aligned-grid">
                    <Field label="Lead status">
                        <select
                            aria-label="Lead status"
                            value={status}
                            disabled={locked}
                            style={{ width: '100%' }}
                            onChange={e => act({
                                action: 'status',
                                status: e.target.value,
                            })}
                        >
                            {!statuses[status] && (
                                <option value={status}>{status}</option>
                            )}
                            {Object.entries(statuses).map(([key,label]) => (
                                <option key={key} value={key}>{label}</option>
                            ))}
                        </select>
                    </Field>

                    <Field label="Assigned agent">
                        <select
                            aria-label="Assigned agent"
                            value={lead.assigned_user_id ?? ''}
                            disabled={locked || !canAssign}
                            style={{ width: '100%' }}
                            onChange={e => act({
                                action: 'assign',
                                assigned_user_id: e.target.value
                                    ? Number(e.target.value)
                                    : null,
                            })}
                        >
                            <option value="">Unassigned</option>
                            {lead.assigned_user_id &&
                                !agents.some(a =>
                                    String(a.id) === String(lead.assigned_user_id)
                                ) && (
                                    <option value={lead.assigned_user_id}>
                                        {lead.assigned_user_name || 'Assigned staff'}
                                    </option>
                                )}
                            {agents.map(agent => (
                                <option key={agent.id} value={agent.id}>
                                    {agent.name}
                                </option>
                            ))}
                        </select>
                    </Field>

                    <Field label="Handled by">
                        {lead.handled_user_name || 'Not handled yet'}
                    </Field>

                    <Field label="First enquiry">
                        {utc(lead.received_at)}
                    </Field>

                    <Field label="Last handled">
                        {utc(lead.handled_at)}
                    </Field>

                    <Field label="Next follow-up">
                        {utc(lead.follow_up_at)}
                    </Field>
                </div>

                {error && <p role="alert" style={{ color: '#dc2626' }}>{error}</p>}
                {message && <p role="status">{message}</p>}

                <div className="tt-aligned-actions">
                    {dial && (
                        <a style={button} href={`tel:${dial}`}>Call Customer</a>
                    )}

                    {whatsapp && (
                        <a
                            style={button}
                            href={`https://wa.me/${whatsapp}`}
                            target="_blank"
                            rel="noopener noreferrer"
                        >Start WhatsApp</a>
                    )}

                    <button style={button} onClick={copyNumber}>
                        Copy Number
                    </button>

                    <button
                        style={button}
                        disabled={locked}
                        onClick={() => setEditor('note')}
                    >Add Note</button>

                    <button
                        style={button}
                        disabled={locked}
                        onClick={() => setEditor('follow')}
                    >Follow-up</button>

                    <button
                        style={button}
                        disabled={working}
                        onClick={() => loadHistory()}
                    >Activity History</button>

                    <button
                        style={button}
                        disabled={locked}
                        onClick={() => {
                            if (window.confirm('Mark enquiry as completed?')) {
                                act({ action: 'status', status: 'completed' });
                            }
                        }}
                    >Complete</button>

                    <button
                        style={{ ...button, color: '#b91c1c' }}
                        disabled={locked}
                        onClick={() => setEditor('lost')}
                    >Mark Lost</button>
                </div>

                {editor === 'note' && (
                    <form onSubmit={e => {
                        e.preventDefault();
                        act({ action: 'note', note: note.trim() });
                    }}>
                        <textarea
                            required
                            maxLength={2000}
                            value={note}
                            onChange={e => setNote(e.target.value)}
                            placeholder="Customer conversation or update"
                            style={{ width: '100%', minHeight: 90 }}
                        />
                        <button style={button} disabled={locked || !note.trim()}>
                            Save Note
                        </button>
                    </form>
                )}

                {editor === 'lost' && (
                    <form onSubmit={e => {
                        e.preventDefault();
                        act({
                            action: 'status',
                            status: 'lost',
                            note: note.trim(),
                        });
                    }}>
                        <textarea
                            required
                            maxLength={2000}
                            value={note}
                            onChange={e => setNote(e.target.value)}
                            placeholder="Reason for losing this enquiry"
                            style={{ width: '100%', minHeight: 80 }}
                        />
                        <button style={button} disabled={locked || !note.trim()}>
                            Confirm Lost
                        </button>
                    </form>
                )}

                {editor === 'follow' && (
                    <form style={controls} onSubmit={e => {
                        e.preventDefault();

                        const date = new Date(follow);

                        if (!follow ||
                            !Number.isFinite(date.getTime()) ||
                            date.getTime() <= Date.now()) {
                            setError('Select a future follow-up date.');
                            return;
                        }

                        act({
                            action: 'follow_up',
                            follow_up_at: date.toISOString()
                                .slice(0,19).replace('T',' '),
                        });
                    }}>
                        <label>
                            Follow-up in your local time
                            <input
                                type="datetime-local"
                                required
                                value={follow}
                                onChange={e => setFollow(e.target.value)}
                            />
                        </label>
                        <button style={button} disabled={locked}>
                            Save Follow-up
                        </button>
                        {lead.follow_up_at && (
                            <button
                                type="button"
                                style={button}
                                disabled={locked}
                                onClick={() => act({
                                    action: 'clear_follow_up',
                                })}
                            >Clear Follow-up</button>
                        )}
                    </form>
                )}

                {editor === 'history' && history && (
                    <div style={panel}>
                        <strong>Activity history</strong>

                        {(history.data || []).map(row => {
                            let changes = {};
                            try {
                                changes = typeof row.changes === 'string'
                                    ? JSON.parse(row.changes)
                                    : row.changes || {};
                            } catch {}

                            const before = changes?.before?.workflow_status;
                            const after = changes?.after?.workflow_status;

                            return (
                                <div key={row.id} style={{
                                    padding: '12px 0',
                                    borderBottom: '1px solid #94a3b833',
                                }}>
                                    <strong>
                                        {String(row.action).replaceAll('_',' ')}
                                    </strong>
                                    <div>{row.actor_name || 'Staff member'}</div>
                                    <small>{utc(row.created_at)}</small>
                                    {before !== after && (
                                        <div>
                                            {statuses[before] || before}
                                            {' → '}
                                            {statuses[after] || after}
                                        </div>
                                    )}
                                    {row.note && (
                                        <div style={{ whiteSpace: 'pre-wrap' }}>
                                            {row.note}
                                        </div>
                                    )}
                                </div>
                            );
                        })}

                        {!history.data?.length && <p>No activity recorded.</p>}

                        <div style={controls}>
                            <button
                                style={button}
                                disabled={working || history.current_page <= 1}
                                onClick={() => loadHistory(history.current_page - 1)}
                            >Previous</button>
                            <span>
                                Page {history.current_page} of {history.last_page}
                            </span>
                            <button
                                style={button}
                                disabled={working || history.current_page >= history.last_page}
                                onClick={() => loadHistory(history.current_page + 1)}
                            >Next</button>
                        </div>
                    </div>
                )}

                {editor && (
                    <button
                        style={{ ...button, justifySelf: 'start' }}
                        onClick={() => {
                            setEditor('');
                            setNote('');
                        }}
                    >Close Panel</button>
                )}
            </div>
        </article>
    );
}

export default function TawafEnquiriesView({ request }) {
    const [data, setData] = useState(null);
    const [agents, setAgents] = useState([]);
    const [error, setError] = useState('');
    const [agentError, setAgentError] = useState('');
    const [busy, setBusy] = useState(true);
    const [page, setPage] = useState(1);
    const [refresh, setRefresh] = useState(0);
    const [draft, setDraft] = useState('');
    const [filters, setFilters] = useState({});

    function filter(key, value) {
        setPage(1);
        setFilters(previous => ({ ...previous, [key]: value }));
    }

    // TAWAF_ENQUIRIES_LOADER_RESTORE_V1
    // Restores initial load, filters, paging and refresh.
    useEffect(() => {
        let active = true;

        const params = new URLSearchParams();
        params.set('page', String(page));

        for (const [key, value] of Object.entries(filters)) {
            if (
                ['source', 'sync', 'status', 'agent',
                 'reference', 'from', 'to'].includes(key)
                && value !== null
                && value !== undefined
                && String(value).trim() !== ''
            ) {
                params.set(key, String(value).trim());
            }
        }

        setBusy(true);
        setError('');

        Promise.resolve()
            .then(() => request(
                `/api/tawaf/enquiries?${params.toString()}`
            ))
            .then(result => {
                if (!active) return;

                if (
                    !result
                    || !Array.isArray(result.data)
                    || !result.stats
                ) {
                    throw new Error('Invalid enquiries response.');
                }

                setData(result);
                setError('');
            })
            .catch(err => {
                if (!active) return;

                setData(null);
                setError(
                    err?.message || 'Unable to load enquiries.'
                );
            })
            .finally(() => {
                if (active) setBusy(false);
            });

        return () => {
            active = false;
        };

        // The shared request helper is supplied by CRM.
        // Trigger reloads only for actual list changes.
    }, [page, refresh, filters]);

    useEffect(() => {
        let active = true;

        if (!data?.can_assign) {
            setAgents([]);
            setAgentError('');
            return () => { active = false; };
        }

        Promise.resolve()
            .then(() => request('/api/tawaf/workflow/agents'))
            .then(result => {
                if (active) {
                    setAgents(result.data || []);
                    setAgentError('');
                }
            })
            .catch(() => {
                if (active) {
                    setAgentError('Unable to load staff list.');
                }
            });

        return () => { active = false; };
    }, [request, data?.can_assign]);

    const stats = data?.stats;

    const cards = [
        ['All enquiries', stats?.total, ''],
        ['Assigned to staff', stats?.assigned_to_staff_total, null],
        ['Website leads', stats?.website, null],
        ['Meta Ads leads', stats?.meta_ads, null],
        ['Pending sheet sync', stats?.pending_sync, null],
        ...Object.entries(statuses).map(([key,label]) => [
            key === 'assigned' ? 'Assigned status' : label,
            stats?.status_counts?.[key], key,
        ]),
        ['Overdue follow-ups', stats?.overdue_followups, null],
    ];

    return (
        <section className="tt-lead-control" style={{ padding: 16, minWidth: 0 }}>
            <style>{`
                .tt-lead-control .tt-aligned-grid {
                    display: grid;
                    grid-template-columns: repeat(3, minmax(0, 1fr));
                    gap: 20px 24px;
                    align-items: start;
                    width: 100%;
                }

                .tt-lead-control .tt-card-header {
                    padding: 20px 18px;
                    background: #15803d08;
                    border-bottom: 1px solid #94a3b833;
                }

                .tt-lead-control .tt-aligned-field {
                    min-width: 0;
                    overflow-wrap: anywhere;
                    line-height: 1.6;
                    font-size: 14px;
                }

                .tt-lead-control .tt-aligned-field > div:first-child {
                    font-size: 11px;
                    font-weight: 700;
                    letter-spacing: .04em;
                    margin-bottom: 8px;
                }

                .tt-lead-control .tt-aligned-field select {
                    width: 100%;
                    min-height: 42px;
                    padding: 9px 12px;
                    border: 1px solid #94a3b866;
                    border-radius: 8px;
                    background: transparent;
                }

                .tt-lead-control .tt-aligned-actions {
                    display: grid;
                    grid-template-columns: repeat(4, minmax(0, 1fr));
                    gap: 10px;
                    border-top: 1px solid #94a3b833;
                    padding-top: 18px;
                }

                .tt-lead-control .tt-aligned-actions > * {
                    box-sizing: border-box;
                    width: 100%;
                    min-height: 44px;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    text-align: center;
                    text-decoration: none;
                    white-space: normal;
                }

                .tt-lead-control .tt-aligned-filters {
                    display: grid;
                    grid-template-columns: repeat(4, minmax(0, 1fr));
                    gap: 12px;
                    align-items: end;
                    margin-bottom: 22px;
                    padding: 16px;
                    border: 1px solid #94a3b844;
                    border-radius: 12px;
                }

                .tt-lead-control .tt-aligned-filters > form {
                    grid-column: span 2;
                    flex-wrap: nowrap !important;
                }

                .tt-lead-control .tt-aligned-filters input,
                .tt-lead-control .tt-aligned-filters select {
                    box-sizing: border-box;
                    min-width: 0;
                    width: 100%;
                    min-height: 42px;
                    padding: 10px 12px;
                    border: 1px solid #94a3b866;
                    border-radius: 8px;
                    background: transparent;
                }

                .tt-lead-control .tt-aligned-filters label {
                    display: flex;
                    flex-direction: column;
                    gap: 6px;
                    font-size: 12px;
                }

                @media (max-width: 1100px) {
                    .tt-lead-control .tt-aligned-grid {
                        grid-template-columns: repeat(2, minmax(0, 1fr));
                    }

                    .tt-lead-control .tt-aligned-filters,
                    .tt-lead-control .tt-aligned-actions {
                        grid-template-columns: repeat(2, minmax(0, 1fr));
                    }
                }

                @media (max-width: 600px) {
                    .tt-lead-control .tt-aligned-grid,
                    .tt-lead-control .tt-aligned-filters {
                        grid-template-columns: minmax(0, 1fr);
                    }

                    .tt-lead-control .tt-aligned-filters > form {
                        grid-column: span 1;
                    }
                }
            `}</style>
            <div style={{
                ...controls,
                justifyContent: 'space-between',
            }}>
                <div>
                    <h2>Tawaf Tours Lead Control</h2>
                    <p>Website and Meta Ads enquiry management</p>
                </div>
                <button
                    style={button}
                    disabled={busy}
                    onClick={() => setRefresh(v => v + 1)}
                >Refresh</button>
            </div>

            <div style={{ ...grid, margin: '18px 0' }}>
                {cards.map(([label,count,key]) => (
                    <button
                        key={label}
                        type="button"
                        disabled={key === null}
                        onClick={() => filter('status',key)}
                        style={{
                            ...panel,
                            background: colors[key]
                                ? `${colors[key]}09` : 'transparent',
                            borderTop: `3px solid ${colors[key] || '#94a3b8'}`,
                            textAlign: 'left',
                            color: 'inherit',
                            cursor: key === null ? 'default' : 'pointer',
                        }}
                    >
                        <div>{label}</div>
                        <strong style={{
                            fontSize: 27,
                            color: colors[key] || 'inherit',
                        }}>{count ?? '—'}</strong>
                    </button>
                ))}
            </div>

            <div className="tt-aligned-filters">
                <form style={controls} onSubmit={e => {
                    e.preventDefault();
                    filter('reference', draft.trim());
                }}>
                    <input
                        aria-label="Enquiry reference"
                        placeholder="Search enquiry reference"
                        maxLength={100}
                        pattern="[A-Za-z0-9-]*"
                        value={draft}
                        onChange={e => setDraft(e.target.value)}
                    />
                    <button style={button}>Search</button>
                </form>

                <select
                    aria-label="Source"
                    value={filters.source || ''}
                    onChange={e => filter('source', e.target.value)}
                >
                    <option value="">All sources</option>
                    <option value="website">Website</option>
                    <option value="meta_ads">Meta Ads</option>
                </select>

                <select
                    aria-label="Lead status"
                    value={filters.status || ''}
                    onChange={e => filter('status', e.target.value)}
                >
                    <option value="">All statuses</option>
                    {Object.entries(statuses).map(([key,label]) => (
                        <option key={key} value={key}>{label}</option>
                    ))}
                </select>

                {data?.can_assign && <select
                    aria-label="Assigned staff"
                    value={filters.agent || ''}
                    onChange={e => filter('agent', e.target.value)}
                >
                    <option value="">All staff</option>
                    <option value="unassigned">Unassigned</option>
                    {agents.map(agent => (
                        <option key={agent.id} value={agent.id}>
                            {agent.name} ({stats?.assignment_counts?.[agent.id] ?? 0})
                        </option>
                    ))}
                </select>}

                <select
                    aria-label="Sheet sync"
                    value={filters.sync || ''}
                    onChange={e => filter('sync', e.target.value)}
                >
                    <option value="">All sync statuses</option>
                    <option value="pending">Pending</option>
                    <option value="retry">Retry</option>
                    <option value="synced">Synced</option>
                </select>

                <label>
                    From (UTC)
                    <input type="date"
                        value={filters.from || ''}
                        onChange={e => filter('from', e.target.value)}
                    />
                </label>

                <label>
                    To (UTC)
                    <input type="date"
                        value={filters.to || ''}
                        onChange={e => filter('to', e.target.value)}
                    />
                </label>

                <button style={button} onClick={() => {
                    setDraft('');
                    setPage(1);
                    setFilters({});
                }}>Clear Filters</button>
            </div>

            {busy && <p>Loading enquiries...</p>}
            {error && <p role="alert">{error}</p>}
            {agentError && <p role="alert">{agentError}</p>}

            {!error && data && (
                <div style={{ display: 'grid', gap: 18 }}>
                    {(data.data || []).map(lead => (
                        <LeadCard
                            key={lead.id}
                            lead={lead}
                            agents={agents}
                            request={request}
                            canWrite={Boolean(data.can_update) && !busy}
                            canAssign={Boolean(data.can_assign)}
                            refresh={() => setRefresh(v => v + 1)}
                        />
                    ))}

                    {!busy && !data.data?.length && (
                        <p>No matching Tawaf enquiries.</p>
                    )}

                    <div style={controls}>
                        <button style={button}
                            disabled={busy || page <= 1}
                            onClick={() => setPage(v => v - 1)}
                        >Previous</button>

                        <span>
                            Page {data.pagination.current_page}
                            {' of '}
                            {data.pagination.last_page}
                        </span>

                        <button style={button}
                            disabled={busy || page >= data.pagination.last_page}
                            onClick={() => setPage(v => v + 1)}
                        >Next</button>
                    </div>
                </div>
            )}
        </section>
    );
}
