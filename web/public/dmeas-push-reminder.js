(() => {
    'use strict';
    const panel = document.getElementById('bp');
    const template = document.getElementById('dpr-template');
    const atSettings = () => panel && location.hash === '#bp';

    // Step 45 reveals the panel asynchronously. Wait for the actual controls,
    // including when a narrow screen puts the alerts list before the panel.
    function focusSettings() {
        if (!atSettings()) return;
        const title = document.getElementById('bp-title');
        const badge = document.getElementById('bp-badge');
        if (!title || !badge) return;
        title.tabIndex = -1;
        const place = () => {
            if (!atSettings() || panel.hidden) return;
            panel.scrollIntoView({block: 'center', behavior: 'instant'});
            title.focus({preventScroll: true});
        };
        const observer = new MutationObserver(() => {
            if (panel.hidden || badge.textContent === 'Checking') return;
            observer.disconnect();
            if (document.activeElement === document.body || document.activeElement === title) {
                requestAnimationFrame(place);
            }
        });
        observer.observe(panel, {attributes: true, childList: true, subtree: true});
        setTimeout(() => observer.disconnect(), 14000);
        requestAnimationFrame(place);
    }
    if (panel) {
        window.addEventListener('hashchange', focusSettings);
        if (atSettings()) {
            focusSettings();
            return;
        }
    }
    if (!template || !window.HTMLDialogElement || !HTMLDialogElement.prototype.showModal) return;

    const dialog = template.content.querySelector('dialog');
    template.remove();
    const go = dialog.querySelector('#dpr-go');
    const title = dialog.querySelector('#dpr-title');
    const info = dialog.querySelector('#dpr-info');
    const cancel = new AbortController();
    const timeout = setTimeout(() => cancel.abort(), 8000);
    window.addEventListener('pagehide', () => {
        cancel.abort();
        if (dialog.open) dialog.close();
    }, {once: true});

    async function status() {
        // A browser permission alone is insufficient. A sign-out or expiry can
        // remove this device from DMEAS even if permission is still granted.
        if (!window.isSecureContext || !('Notification' in window) ||
            !('serviceWorker' in navigator) || !('PushManager' in window) || !crypto.subtle) return;
        const response = await fetch(dialog.dataset.state, {
            cache:'no-store', credentials:'same-origin', mode:'same-origin', redirect:'error',
            headers:{Accept:'application/json'}, signal:cancel.signal
        });
        if (!response.ok) return;
        const state = await response.json();
        if (state.viewer !== dialog.dataset.viewer || !state.key ||
            typeof state.on !== 'boolean' || typeof state.registered !== 'boolean') return;
        if (Notification.permission === 'denied') return 'blocked';
        if (!state.registered) return 'off';
        if (!state.on || Notification.permission !== 'granted') return 'reconnect';
        const scope = new URL('/alerts/push-scope/', location.origin).href;
        const reg = await navigator.serviceWorker.getRegistration(scope);
        const sub = reg?.scope === scope ? await reg.pushManager.getSubscription() : null;
        if (!sub) return 'reconnect';
        const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(sub.endpoint));
        const hash = Array.from(new Uint8Array(digest), b => b.toString(16).padStart(2, '0')).join('');
        return hash === state.hash ? 'on' : 'reconnect';
    }

    function show(mode) {
        if (!mode || mode === 'on' || cancel.signal.aborted || atSettings() ||
            document.querySelector('dialog[open]')) return;
        if (mode === 'blocked') {
            title.textContent = 'Notifications are blocked';
            info.textContent = 'Allow notifications in your browser’s site settings. Then open Device notifications and check again.';
            go.querySelector('span').textContent = 'Go to device notifications';
        } else if (mode === 'reconnect') {
            title.textContent = 'Reconnect notifications';
            info.textContent = 'This browser is no longer connected to your alerts. Turn off device notifications in DMEAS, then enable them again.';
            go.querySelector('span').textContent = 'Review notification settings';
        }
        const prior = document.activeElement;
        document.body.append(dialog);
        for (const id of ['dpr-later','dpr-close']) {
            document.getElementById(id).onclick = () => dialog.close();
        }
        go.onclick = () => dialog.close('settings');
        dialog.addEventListener('close', () => {
            dialog.remove();
            if (dialog.returnValue !== 'settings') {
                const target = prior && prior !== document.body ? prior : document.getElementById('dm-content');
                target?.focus({preventScroll:true});
            }
        }, {once:true});
        dialog.showModal();
    }

    // An unavailable check is not evidence that notifications are off.
    // Leave the current page usable, without requesting permission or subscribing.
    status().then(show).catch(() => {}).finally(() => clearTimeout(timeout));
})();
