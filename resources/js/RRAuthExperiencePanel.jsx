import React from 'react';

/** Decorative experience panel. Never sends credentials or performs authentication. */
export default function RRAuthExperiencePanel() {
    return (
        <aside className="rr-auth-v4-experience" aria-label="RR Travels operations platform">
            <div className="rr-auth-v4-mesh" aria-hidden="true" />
            <div className="rr-auth-v4-left-top">
                <div className="rr-auth-v4-brand">
                    <img src="/rr-auth/rr-mark.svg" alt="" />
                    <span><strong>RR TRAVELS</strong><small>OPERATIONS CLOUD</small></span>
                </div>
                <div className="rr-auth-v4-staff-chip"><i /> STAFF PORTAL <b>✳</b></div>
            </div>

            <div className="rr-auth-v4-story">
                <div className="rr-auth-v4-eyebrow"><i /> DESIGNED FOR THE WAY YOU MOVE</div>
                <h2>Every journey.<br/><em>One connected</em><br/>workspace<span>.</span></h2>
                <p>Bookings, finance, teams and technology — thoughtfully brought together in one secure place.</p>
            </div>

            <div className="rr-auth-v4-globe-area" aria-hidden="true">
                <div className="rr-auth-v4-orbit rr-auth-v4-orbit-a" />
                <div className="rr-auth-v4-orbit rr-auth-v4-orbit-b" />
                <svg className="rr-auth-v4-globe" viewBox="0 0 490 490" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <defs>
                        <radialGradient id="rrAuthV4Planet"><stop stopColor="#247bb4" stopOpacity=".31"/><stop offset="1" stopColor="#0a2b4c" stopOpacity=".05"/></radialGradient>
                        <linearGradient id="rrAuthV4Route" x1="0" x2="1" y1="0" y2="1"><stop stopColor="#60daf7"/><stop offset="1" stopColor="#efc777"/></linearGradient>
                    </defs>
                    <circle cx="245" cy="245" r="178" fill="url(#rrAuthV4Planet)" stroke="#5995c0" strokeOpacity=".4" />
                    <ellipse cx="245" cy="245" rx="73" ry="178" stroke="#73c3e5" strokeOpacity=".23" />
                    <ellipse cx="245" cy="245" rx="128" ry="178" stroke="#73c3e5" strokeOpacity=".18" />
                    <ellipse cx="245" cy="245" rx="178" ry="57" stroke="#73c3e5" strokeOpacity=".24" />
                    <ellipse cx="245" cy="245" rx="178" ry="117" stroke="#73c3e5" strokeOpacity=".17" />
                    <path d="M67 245H423 M79 183H411 M79 308H411" stroke="#73c3e5" strokeOpacity=".17" />
                    <path className="rr-auth-v4-route" d="M115 280Q218 63 355 185" stroke="url(#rrAuthV4Route)" strokeWidth="2.3" strokeDasharray="7 9" strokeLinecap="round" />
                    <path d="M355 185Q390 318 234 363" stroke="#6dbde5" strokeOpacity=".68" strokeWidth="1.7" strokeDasharray="5 10" />
                    <circle cx="115" cy="280" r="6" fill="#66daf5"/><circle cx="115" cy="280" r="15" stroke="#66daf5" strokeOpacity=".45" />
                    <circle cx="355" cy="185" r="6" fill="#ecc36c"/><circle cx="355" cy="185" r="16" stroke="#ecc36c" strokeOpacity=".45" />
                    <circle cx="234" cy="363" r="5" fill="#66daf5"/><circle cx="234" cy="363" r="13" stroke="#66daf5" strokeOpacity=".4" />
                </svg>
                <div className="rr-auth-v4-place rr-auth-v4-place-uk"><i /> LONDON <small>51.5°N</small></div>
                <div className="rr-auth-v4-place rr-auth-v4-place-dxb"><i /> DUBAI <small>25.2°N</small></div>
                <div className="rr-auth-v4-place rr-auth-v4-place-lhr"><i /> LAHORE <small>31.5°N</small></div>
                <div className="rr-auth-v4-float rr-auth-v4-float-right"><b>↗</b><span><small>CONNECTED OPERATIONS</small><strong>Built for your team</strong></span><em>✦</em></div>
                <div className="rr-auth-v4-float rr-auth-v4-float-left"><b>RR</b><span><small>ONE PLATFORM</small><strong>Every role, in sync</strong></span><em>✓</em></div>
            </div>
            <div className="rr-auth-v4-bottom"><span>✧ &nbsp; Thoughtful workflows</span><span>⌁ &nbsp; Connected teams</span><span>◈ &nbsp; Secure by design</span></div>
        </aside>
    );
}
