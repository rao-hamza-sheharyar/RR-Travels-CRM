/* RR_AIR_TRAFFIC_RADAR_V2 */
(() => {
    'use strict';

    const STYLE_ID = 'rr-air-traffic-radar-v2-style';
    const SYSTEM_CLASS = 'rr-air-radar-v2';

    const installStyles = () => {
        if (document.getElementById(STYLE_ID)) return;

        const style = document.createElement('style');
        style.id = STYLE_ID;
        style.textContent = `
            .intro-splash-page {
                background:
                    radial-gradient(circle at 78% 14%, rgba(14,165,233,.12), transparent 25%),
                    radial-gradient(circle at 18% 78%, rgba(6,182,212,.09), transparent 28%),
                    linear-gradient(145deg, #03101c 0%, #052238 50%, #073550 100%) !important;
            }

            .intro-splash-backdrop {
                overflow: hidden;
                pointer-events: none;
                contain: layout paint style;
            }

            .intro-splash-panel {
                z-index: 5 !important;
                width: min(790px, calc(100vw - 48px)) !important;
                border: 1px solid rgba(125,211,252,.22) !important;
                background: linear-gradient(180deg, rgba(3,18,31,.88), rgba(3,20,35,.94)) !important;
                box-shadow: 0 30px 80px rgba(0,0,0,.46), inset 0 1px 0 rgba(186,230,253,.12) !important;
                backdrop-filter: blur(8px) !important;
            }

            .${SYSTEM_CLASS} {
                position: absolute;
                inset: 0;
                z-index: 0;
                overflow: hidden;
                contain: strict;
                isolation: isolate;
            }

            .${SYSTEM_CLASS}::after {
                content: '';
                position: absolute;
                inset: 0;
                z-index: 3;
                background:
                    linear-gradient(90deg, rgba(2,14,25,.25), transparent 18%, transparent 82%, rgba(2,14,25,.29)),
                    linear-gradient(180deg, rgba(2,14,25,.02), transparent 62%, rgba(2,14,25,.56));
            }

            .rr-radar-map-v2 {
                position: absolute;
                left: 50%;
                top: 50%;
                width: max(1120px, 108vw);
                height: max(690px, 104vh);
                transform: translate3d(-50%, -50%, 0);
                opacity: .94;
            }

            .rr-radar-grid-v2 line {
                stroke: rgba(125,211,252,.07);
                stroke-width: 1;
                vector-effect: non-scaling-stroke;
            }

            .rr-radar-land-v2 {
                fill: rgba(12,74,110,.19);
                stroke: rgba(125,211,252,.13);
                stroke-width: 1.1;
                vector-effect: non-scaling-stroke;
            }

            .rr-radar-route-v2 {
                fill: none;
                stroke: rgba(125,211,252,.23);
                stroke-width: 1.2;
                stroke-linecap: round;
                stroke-dasharray: 5 11;
                vector-effect: non-scaling-stroke;
            }

            .rr-radar-route-v2.is-primary {
                stroke: rgba(34,211,238,.42);
                stroke-width: 1.55;
                animation: rrRadarRouteFlowV2 18s linear infinite;
            }

            .rr-radar-hub-v2 .ring {
                fill: none;
                stroke: rgba(103,232,249,.55);
                stroke-width: 1.1;
                transform-box: fill-box;
                transform-origin: center;
                animation: rrRadarHubPulseV2 3.6s ease-out infinite;
            }

            .rr-radar-hub-v2 .core {
                fill: #67e8f9;
            }

            .rr-radar-hub-v2 text {
                fill: rgba(224,242,254,.78);
                font: 700 12px Inter, Arial, sans-serif;
                letter-spacing: .08em;
                paint-order: stroke;
                stroke: rgba(3,18,31,.94);
                stroke-width: 4px;
                stroke-linejoin: round;
            }

            .rr-radar-target-v2 {
                color: #67e8f9;
            }

            .rr-radar-target-v2.is-amber {
                color: #facc15;
            }

            .rr-radar-target-v2.is-white {
                color: #e2e8f0;
            }

            .rr-radar-target-v2 .target-ring {
                fill: rgba(3,18,31,.72);
                stroke: currentColor;
                stroke-width: .9;
                opacity: .52;
                vector-effect: non-scaling-stroke;
            }

            .rr-radar-target-v2 .airframe {
                fill: rgba(3,18,31,.9);
                stroke: currentColor;
                stroke-width: 1.45;
                stroke-linejoin: round;
                vector-effect: non-scaling-stroke;
            }

            .rr-radar-target-v2 .track {
                fill: none;
                stroke: currentColor;
                stroke-width: 1;
                stroke-dasharray: 3 4;
                opacity: .44;
                vector-effect: non-scaling-stroke;
            }

            .rr-radar-scope-v2 {
                position: absolute;
                width: clamp(260px, 28vw, 450px);
                aspect-ratio: 1;
                left: -7%;
                bottom: -18%;
                z-index: 1;
                border: 1px solid rgba(34,211,238,.14);
                border-radius: 50%;
                background:
                    repeating-radial-gradient(circle, transparent 0 19.5%, rgba(56,189,248,.085) 20% 20.4%),
                    repeating-conic-gradient(from 0deg, rgba(56,189,248,.055) 0deg 1deg, transparent 1deg 30deg);
                opacity: .68;
                contain: paint;
            }

            .rr-radar-scope-v2::before {
                content: '';
                position: absolute;
                inset: 0;
                border-radius: inherit;
                background: conic-gradient(from 0deg, transparent 0 326deg, rgba(34,211,238,.035) 338deg, rgba(34,211,238,.36) 359deg, transparent 360deg);
                animation: rrRadarSweepV2 7.2s linear infinite;
                will-change: transform;
            }

            .rr-radar-scope-v2::after {
                content: 'LHR RADAR';
                position: absolute;
                left: 50%;
                top: 50%;
                transform: translate(-50%, -50%);
                color: rgba(103,232,249,.48);
                font: 800 10px Inter, Arial, sans-serif;
                letter-spacing: .22em;
            }

            .rr-radar-hud-v2 {
                position: absolute;
                z-index: 4;
                min-width: 220px;
                padding: 11px 13px;
                border: 1px solid rgba(125,211,252,.16);
                border-radius: 12px;
                background: rgba(3,18,31,.72);
                box-shadow: 0 14px 34px rgba(0,0,0,.2);
                color: rgba(224,242,254,.84);
            }

            .rr-radar-hud-v2.top {
                top: 20px;
                left: 22px;
            }

            .rr-radar-hud-v2.bottom {
                right: 22px;
                bottom: 20px;
                min-width: 300px;
            }

            .rr-radar-hud-v2 .title {
                display: flex;
                align-items: center;
                gap: 8px;
                color: #7dd3fc;
                font-size: 10px;
                font-weight: 900;
                letter-spacing: .16em;
                text-transform: uppercase;
            }

            .rr-radar-live-dot-v2 {
                width: 7px;
                height: 7px;
                border-radius: 50%;
                background: #22c55e;
                box-shadow: 0 0 0 4px rgba(34,197,94,.1);
                animation: rrRadarStatusPulseV2 2.2s ease-in-out infinite;
            }

            .rr-radar-stats-v2 {
                display: grid;
                grid-template-columns: repeat(3, 1fr);
                gap: 12px;
                margin-top: 9px;
            }

            .rr-radar-stats-v2 span {
                display: grid;
                gap: 2px;
                color: rgba(148,163,184,.88);
                font-size: 9px;
                letter-spacing: .08em;
                text-transform: uppercase;
            }

            .rr-radar-stats-v2 strong {
                color: #f8fafc;
                font-size: 16px;
                letter-spacing: 0;
            }

            .rr-radar-ticker-v2 {
                height: 23px;
                margin-top: 8px;
                overflow: hidden;
                color: rgba(186,230,253,.78);
                font: 700 10px/23px Inter, Arial, sans-serif;
                letter-spacing: .1em;
                white-space: nowrap;
            }

            .rr-radar-ticker-v2 .track {
                display: inline-block;
                min-width: 200%;
                animation: rrRadarTickerV2 28s linear infinite;
                will-change: transform;
            }

            .rr-radar-ticker-v2 span {
                margin-right: 34px;
            }

            @keyframes rrRadarRouteFlowV2 {
                to { stroke-dashoffset: -120; }
            }

            @keyframes rrRadarHubPulseV2 {
                0% { transform: scale(.78); opacity: .78; }
                75%, 100% { transform: scale(1.65); opacity: 0; }
            }

            @keyframes rrRadarSweepV2 {
                to { transform: rotate(360deg); }
            }

            @keyframes rrRadarStatusPulseV2 {
                0%, 100% { opacity: .66; transform: scale(.88); }
                50% { opacity: 1; transform: scale(1); }
            }

            @keyframes rrRadarTickerV2 {
                from { transform: translate3d(0,0,0); }
                to { transform: translate3d(-50%,0,0); }
            }

            @media (max-width: 900px) {
                .rr-radar-hud-v2.bottom { display: none; }
                .rr-radar-hud-v2.top {
                    top: 13px;
                    left: 13px;
                    transform: scale(.84);
                    transform-origin: top left;
                }
                .rr-radar-target-v2.is-secondary { display: none; }
                .rr-radar-route-v2.is-primary { animation: none; }
            }

            @media (max-width: 640px) {
                .intro-splash-page { padding: 18px !important; }
                .intro-splash-panel {
                    width: 100% !important;
                    padding: 34px 20px !important;
                    backdrop-filter: none !important;
                }
                .rr-radar-hud-v2,
                .rr-radar-scope-v2 { display: none; }
                .rr-radar-map-v2 {
                    width: 1260px;
                    height: 760px;
                    opacity: .74;
                }
            }

            @media (prefers-reduced-motion: reduce) {
                .rr-radar-route-v2.is-primary,
                .rr-radar-hub-v2 .ring,
                .rr-radar-scope-v2::before,
                .rr-radar-live-dot-v2,
                .rr-radar-ticker-v2 .track {
                    animation: none !important;
                }
                .rr-radar-target-v2 animateMotion { display: none; }
            }
        `;

        document.head.appendChild(style);
    };

    const routes = [
        ['rr-radar-route-jfk', 'M760 390 C610 245 430 250 210 355', true],
        ['rr-radar-route-dxb', 'M760 390 C920 290 1080 330 1215 438', true],
        ['rr-radar-route-isb', 'M760 390 C930 420 1100 520 1280 620', true],
        ['rr-radar-route-jed', 'M760 390 C895 405 1025 470 1120 548', false],
        ['rr-radar-route-ist', 'M760 390 C810 330 865 330 925 365', false],
        ['rr-radar-route-sin', 'M760 390 C990 245 1260 320 1470 650', true],
    ];

    const allTargets = [
        ['rr-radar-route-jfk', '22s', '-3s', 'RR101', 'amber', false],
        ['rr-radar-route-jfk', '29s', '-17s', 'RR217', 'cyan', true],
        ['rr-radar-route-dxb', '20s', '-7s', 'RR963', 'amber', false],
        ['rr-radar-route-dxb', '27s', '-19s', 'RR728', 'white', true],
        ['rr-radar-route-isb', '24s', '-11s', 'RR885', 'cyan', false],
        ['rr-radar-route-isb', '32s', '-23s', 'RR540', 'white', true],
        ['rr-radar-route-jed', '21s', '-13s', 'RR311', 'amber', false],
        ['rr-radar-route-sin', '34s', '-25s', 'RR908', 'cyan', true],
    ];

    const hubs = [
        ['LHR', 760, 390],
        ['JFK', 210, 355],
        ['DXB', 1215, 438],
        ['ISB', 1280, 620],
        ['JED', 1120, 548],
        ['IST', 925, 365],
        ['SIN', 1470, 650],
    ];

    const lowPower = window.matchMedia('(max-width: 900px)').matches
        || Number(navigator.hardwareConcurrency || 8) <= 4;

    const targets = lowPower
        ? allTargets.filter((target) => !target[5]).slice(0, 4)
        : allTargets;

    const grid = () => {
        const vertical = Array.from({ length: 9 }, (_, index) => {
            const x = index * 200;
            return `<line x1="${x}" y1="0" x2="${x}" y2="900" />`;
        }).join('');
        const horizontal = Array.from({ length: 6 }, (_, index) => {
            const y = index * 180;
            return `<line x1="0" y1="${y}" x2="1600" y2="${y}" />`;
        }).join('');
        return `${vertical}${horizontal}`;
    };

    const markup = () => {
        const routeMarkup = routes.map(([id, path, primary]) =>
            `<path id="${id}" class="rr-radar-route-v2${primary ? ' is-primary' : ''}" d="${path}" />`
        ).join('');

        const hubMarkup = hubs.map(([code, x, y], index) => `
            <g class="rr-radar-hub-v2" transform="translate(${x} ${y})">
                <circle class="ring" r="7" style="animation-delay:-${(index % 4) * .7}s" />
                <circle class="core" r="2.8" />
                <text x="9" y="-8">${code}</text>
            </g>
        `).join('');

        const targetMarkup = targets.map(([routeId, duration, begin, code, tone, secondary]) => `
            <g class="rr-radar-target-v2 is-${tone}${secondary ? ' is-secondary' : ''}" data-flight="${code}">
                <path class="track" d="M0 11 L0 28" />
                <circle class="target-ring" r="10" />
                <path class="airframe" d="M0 -12 L2 -4 L9 0 L9 2 L2 1 L2 8 L5 10 L5 11 L0 9.5 L-5 11 L-5 10 L-2 8 L-2 1 L-9 2 L-9 0 L-2 -4 Z" />
                <animateMotion dur="${duration}" begin="${begin}" repeatCount="indefinite" rotate="auto">
                    <mpath href="#${routeId}" />
                </animateMotion>
            </g>
        `).join('');

        return `
            <div class="${SYSTEM_CLASS}" aria-hidden="true">
                <svg class="rr-radar-map-v2" viewBox="0 0 1600 900" preserveAspectRatio="xMidYMid slice">
                    <g class="rr-radar-grid-v2">${grid()}</g>
                    <g>
                        <path class="rr-radar-land-v2" d="M30 225 88 168 170 150 250 175 330 160 420 205 472 278 438 350 370 382 310 455 238 432 182 375 105 348 52 292Z" />
                        <path class="rr-radar-land-v2" d="M398 445 475 462 545 535 570 625 542 715 505 825 452 775 430 680 390 610 365 520Z" />
                        <path class="rr-radar-land-v2" d="M690 250 760 215 840 230 900 280 865 335 900 375 845 410 770 392 710 350 660 300Z" />
                        <path class="rr-radar-land-v2" d="M745 410 865 405 955 460 1012 560 980 665 915 770 842 730 805 620 750 540 712 465Z" />
                        <path class="rr-radar-land-v2" d="M885 235 1020 170 1180 182 1310 225 1442 205 1568 260 1540 355 1455 392 1388 472 1300 510 1198 470 1120 430 1025 405 945 345Z" />
                        <path class="rr-radar-land-v2" d="M1320 675 1420 645 1515 695 1555 775 1490 828 1380 812 1305 752Z" />
                    </g>
                    <g>${routeMarkup}</g>
                    <g>${hubMarkup}</g>
                    <g>${targetMarkup}</g>
                </svg>
                <div class="rr-radar-scope-v2"></div>
                <div class="rr-radar-hud-v2 top">
                    <div class="title"><i class="rr-radar-live-dot-v2"></i> Radar Traffic Display</div>
                    <div class="rr-radar-stats-v2">
                        <span><strong>${String(targets.length).padStart(2, '0')}</strong>Targets</span>
                        <span><strong>06</strong>Routes</span>
                        <span><strong>07</strong>Hubs</span>
                    </div>
                </div>
                <div class="rr-radar-hud-v2 bottom">
                    <div class="title"><i class="rr-radar-live-dot-v2"></i> LHR Operations Control</div>
                    <div class="rr-radar-ticker-v2"><div class="track">
                        <span>RR963 • LHR → DXB • FL360</span>
                        <span>RR885 • LHR → ISB • FL340</span>
                        <span>RR311 • LHR → JED • CLIMBING</span>
                        <span>RR101 • LHR → JFK • FL380</span>
                        <span>RR963 • LHR → DXB • FL360</span>
                        <span>RR885 • LHR → ISB • FL340</span>
                        <span>RR311 • LHR → JED • CLIMBING</span>
                        <span>RR101 • LHR → JFK • FL380</span>
                    </div></div>
                </div>
            </div>
        `;
    };

    const install = () => {
        const backdrop = document.querySelector('.intro-splash-page .intro-splash-backdrop');
        if (!backdrop || backdrop.querySelector(`.${SYSTEM_CLASS}`)) return false;

        installStyles();
        backdrop.replaceChildren();
        backdrop.insertAdjacentHTML('afterbegin', markup());

        const svg = backdrop.querySelector('.rr-radar-map-v2');
        if (svg && typeof svg.pauseAnimations === 'function') {
            const sync = () => document.hidden ? svg.pauseAnimations() : svg.unpauseAnimations();
            document.addEventListener('visibilitychange', sync);
            sync();
        }

        return true;
    };

    const start = () => {
        if (install()) return;

        const observer = new MutationObserver(() => {
            if (install()) observer.disconnect();
        });

        observer.observe(document.body || document.documentElement, {
            childList: true,
            subtree: true,
        });

        window.setTimeout(() => observer.disconnect(), 8000);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }
})();
