import React, { useState } from 'react';
import TawafEnquiriesView from './TawafEnquiriesView.jsx';

export default function BrandInquiryView({
    session,
    onOpen,
    request,
    RRView,
}) {
    const [brand, setBrand] = useState('rr');

    const canViewTawaf = [
        'Super Admin',
        'Admin',
        'Agent',
    ].includes(session?.role);

    if (!canViewTawaf) {
        return <RRView session={session} onOpen={onOpen} />;
    }

    const tabStyle = active => ({
        padding: '11px 20px',
        borderRadius: 9,
        border: active
            ? '1px solid #18794e'
            : '1px solid #94a3b866',
        background: active
            ? '#18794e'
            : 'transparent',
        color: active ? '#ffffff' : 'inherit',
        fontWeight: 600,
        cursor: 'pointer',
    });

    return (
        <section style={{ minWidth: 0 }}>
            <div
                aria-label="Enquiry brand"
                style={{
                    display: 'flex',
                    flexWrap: 'wrap',
                    gap: 10,
                    padding: '12px 16px',
                }}
            >
                <button
                    type="button"
                    aria-pressed={brand === 'rr'}
                    style={tabStyle(brand === 'rr')}
                    onClick={() => setBrand('rr')}
                >
                    RR Travels
                </button>

                <button
                    type="button"
                    aria-pressed={brand === 'tawaf'}
                    style={tabStyle(brand === 'tawaf')}
                    onClick={() => setBrand('tawaf')}
                >
                    Tawaf Tours
                </button>
            </div>

            {brand === 'rr'
                ? (
                    <RRView
                        session={session}
                        onOpen={onOpen}
                    />
                )
                : <TawafEnquiriesView request={request} />
            }
        </section>
    );
}
