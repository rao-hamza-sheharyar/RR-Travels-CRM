(() => {
    'use strict';

    const BODY_CLASS = 'rr-whatsapp-web-mode';
    const HOST_CLASS = 'rr-whatsapp-content-host';
    const FIXED_PROPERTIES = [
        'position', 'top', 'right', 'bottom', 'left', 'width', 'height',
        'max-width', 'min-height', 'z-index',
    ];

    let activePage = null;
    let activeHost = null;
    let frame = 0;
    let resizeObserver = null;

    const viewportWidth = () => Math.round(window.visualViewport?.width || window.innerWidth);

    const clearFixedGeometry = page => {
        if (!(page instanceof HTMLElement)) return;
        FIXED_PROPERTIES.forEach(property => page.style.removeProperty(property));
        delete page.dataset.rrWhatsappNaturalTop;
    };

    const cleanUp = () => {
        resizeObserver?.disconnect();
        resizeObserver = null;
        document.body.classList.remove(BODY_CLASS);
        activePage?.classList.remove('rr-wa-enhanced', 'rr-wa-has-selection');
        clearFixedGeometry(activePage);
        activeHost?.classList.remove(HOST_CLASS);
        activePage = null;
        activeHost = null;
    };

    const enhanceEmptyState = page => {
        const emptyChat = page.querySelector('.team-chat-window > .empty-state');
        if (!emptyChat || emptyChat.dataset.rrWhatsappEnhanced === '1') return;

        emptyChat.dataset.rrWhatsappEnhanced = '1';
        emptyChat.innerHTML = `
            <div class="rr-wa-empty-mark" aria-hidden="true">
                <span class="rr-wa-empty-phone"></span>
                <span class="rr-wa-empty-tick rr-wa-empty-tick-one"></span>
                <span class="rr-wa-empty-tick rr-wa-empty-tick-two"></span>
            </div>
            <strong>WhatsApp Web for RR Travels</strong>
            <span>Select a conversation to view and reply to customer messages.</span>
            <small>Assignments, AI summary, labels, media, templates, imported history and customer details remain available.</small>
        `;
    };

    const updateFixedGeometry = page => {
        const hostRect = activeHost?.getBoundingClientRect();
        const currentRect = page.getBoundingClientRect();

        if (!page.dataset.rrWhatsappNaturalTop) {
            page.dataset.rrWhatsappNaturalTop = String(Math.max(0, Math.round(currentRect.top)));
        }

        const top = Math.max(0, Number(page.dataset.rrWhatsappNaturalTop || 0));
        const left = Math.max(0, Math.round(hostRect?.left ?? currentRect.left));
        const right = Math.max(0, viewportWidth() - Math.round(hostRect?.right ?? currentRect.right));

        page.style.setProperty('position', 'fixed', 'important');
        page.style.setProperty('top', `${top}px`, 'important');
        page.style.setProperty('right', `${right}px`, 'important');
        page.style.setProperty('bottom', '0px', 'important');
        page.style.setProperty('left', `${left}px`, 'important');
        page.style.setProperty('width', 'auto', 'important');
        page.style.setProperty('height', 'auto', 'important');
        page.style.setProperty('max-width', 'none', 'important');
        page.style.setProperty('min-height', '0', 'important');
        page.style.setProperty('z-index', '70', 'important');
    };

    const observeHost = () => {
        resizeObserver?.disconnect();
        resizeObserver = null;
        if (!(activeHost instanceof HTMLElement) || typeof ResizeObserver !== 'function') return;

        resizeObserver = new ResizeObserver(() => schedule());
        resizeObserver.observe(activeHost);
    };

    const updateLayout = () => {
        frame = 0;
        const page = document.querySelector('.team-inbox-page');

        if (!(page instanceof HTMLElement)) {
            cleanUp();
            return;
        }

        if (activePage && activePage !== page) cleanUp();

        const nextHost = page.parentElement instanceof HTMLElement ? page.parentElement : null;
        const hostChanged = nextHost !== activeHost;

        activePage = page;
        activeHost = nextHost;

        document.body.classList.add(BODY_CLASS);
        activeHost?.classList.add(HOST_CLASS);
        page.classList.add('rr-wa-enhanced');

        const hasSelection = Boolean(page.querySelector('.chat-window-head'));
        page.classList.toggle('rr-wa-has-selection', hasSelection);

        if (hostChanged) observeHost();
        updateFixedGeometry(page);
        enhanceEmptyState(page);
    };

    const schedule = () => {
        if (frame) return;
        frame = window.requestAnimationFrame(updateLayout);
    };

    const observer = new MutationObserver(schedule);
    observer.observe(document.documentElement, {
        childList: true,
        subtree: true,
        attributes: true,
        attributeFilter: ['class'],
    });

    window.addEventListener('resize', schedule, {passive: true});
    window.visualViewport?.addEventListener('resize', schedule, {passive: true});
    window.visualViewport?.addEventListener('scroll', schedule, {passive: true});
    window.addEventListener('orientationchange', schedule, {passive: true});
    window.addEventListener('popstate', schedule);
    window.addEventListener('crm-route-changed', schedule);
    window.addEventListener('load', schedule, {once: true});

    schedule();
})();
