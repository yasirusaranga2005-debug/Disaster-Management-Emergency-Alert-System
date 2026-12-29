(() => {
    'use strict';
    const root = document.getElementById('mon');
    if (!root) return;
    const el = id => document.getElementById('mo-' + id);
    const live = el('live'), refresh = el('refresh'), warning = el('warning');
    const form = el('filter'), start = el('from'), end = el('to');
    const health = el('health'), results = el('results');
    const source = new URL(root.dataset.source, location.href);
    if (source.origin !== location.origin) return;
    let pending = null, stopped = false, last = live.textContent.replace('Loaded ','');
    const renderClock = () => {
        live.textContent = 'Checked ' + last + ' · Every 5 seconds';
        live.classList.remove('mo-paused');
        warning.hidden = true;
        root.classList.remove('mo-offline');
    };
    function pause() {
        live.textContent = 'Updates paused · Last check ' + last;
        live.classList.add('mo-paused');
        root.classList.add('mo-offline');
        warning.hidden = false;
        warning.textContent = 'Connection lost or server unavailable. These are the last known readings. Retrying automatically.';
    }
    function endSession() {
        stopped = true;
        root.replaceChildren();
        const message = document.createElement('p');
        message.setAttribute('role','alert');
        message.textContent = 'Access changed. Reload the page and sign in with an authorised administrator account.';
        root.append(message);
    }
    async function update() {
        if (stopped || pending || document.hidden) return;
        if (!navigator.onLine) { pause(); return; }
        const controller = new AbortController();
        pending = controller;
        const timeout = setTimeout(() => controller.abort(),8000);
        refresh.setAttribute('aria-busy','true');
        try {
            const response = await fetch(source, {
                headers: {'Accept':'application/json'}, credentials:'same-origin', mode:'same-origin',
                signal:controller.signal, cache:'no-store', redirect:'manual'
            });
            if (response.type === 'opaqueredirect' || [401,403,419].includes(response.status)) {
                endSession(); return;
            }
            if (!response.ok || !response.headers.get('Content-Type')?.includes('application/json')) throw new Error();
            const data = await response.json();
            if (data.viewer !== root.dataset.viewer) { endSession(); return; }
            if (typeof data.results !== 'string' || typeof data.health !== 'string' ||
                !/^\d{2}:\d{2}:\d{2}$/.test(data.clock)) throw new Error();
            if (!navigator.onLine) { pause(); return; }
            // The server renders these fragments through escaped Blade fields.
            // Keep keyboard pagination focus and unfinished filter edits intact.
            if (health.innerHTML !== data.health) health.innerHTML = data.health;
            if (!results.contains(document.activeElement) && results.innerHTML !== data.results) {
                results.innerHTML = data.results;
            }
            last = data.clock;
            renderClock();
        } catch {
            if (!stopped && !document.hidden) pause();
        } finally {
            clearTimeout(timeout);
            pending = null;
            refresh.removeAttribute('aria-busy');
        }
    }

    function dates() {
        const days = (end.valueAsNumber - start.valueAsNumber)/86400000;
        end.setCustomValidity(days < 0 ? 'Choose an end date on or after the start date.'
            : days > 30 ? 'Choose up to 31 days.' : '');
    }
    form.addEventListener('input',dates);
    refresh.hidden = false;
    refresh.addEventListener('click',update);
    window.addEventListener('offline',() => {if (!stopped) {pending?.abort(); pause();}});
    window.addEventListener('online',update);
    window.addEventListener('pageshow',event=>{ if (event.persisted) location.reload(); });
    document.addEventListener('visibilitychange',() => {
        if (document.hidden) pending?.abort(); else update();
    });
    renderClock();
    setInterval(update,5000);
})();
