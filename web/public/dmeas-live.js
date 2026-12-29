// A private event is only a hint. The existing HTTP endpoints remain authoritative.
(() => {
    'use strict';
    const config = document.getElementById('dmeas-live');
    if (!config || config.dataset.initialized) return;
    config.dataset.initialized = 'true';
    const {channel, key, port, csrf} = config.dataset;
    const summary = document.getElementById('live-summary');
    // Cards are rendered once by the signed-in layout and placed before display.
    // No dependency on a particular policy directive inside the dashboard.
    if (summary) {
        const content = document.getElementById('dm-content') || document.querySelector('main > section');
        const intro = content?.querySelector('.dm-intro, .ad .box.hero');
        const slot = document.getElementById('dv-metrics');
        if (slot) {
            slot.append(summary);
            const target = new URL(summary.dataset.url, location.href);
            target.searchParams.set('overview','1');
            summary.dataset.url = target.href;
        } else if (intro) intro.after(summary);
        else if (content) content.prepend(summary);
        else document.querySelector('main')?.append(summary);
    }
    const state = document.getElementById('ls-state');
    const counts = summary ? Array.from(summary.querySelectorAll('.ls-cards b')) : [];
    const scopes = new Set(['alerts', 'reports', 'review', 'messages', 'teams', 'areas', 'tracking', 'staff']);
    const pending = new Set();
    let socket = null, authorizing, closed = false, left = false, joined = false;
    let wait = 1000, retry, timeout, heartbeat, batch, ticker, request, dirty = false;
    let checked = false, paused = false, signalAt = '';
    const visible = () => !closed && !left && !document.hidden && navigator.onLine !== false;
    const clearCounts = () => {
        counts.forEach(el => { el.textContent = '—'; });
        if (summary) window.dispatchEvent(new Event('dmeas:overview-clear'));
    };
    function status() {
        if (!state) return;
        const down = paused || navigator.onLine === false;
        state.dataset.mode = closed || down ? 'paused' : joined ? 'live' : 'poll';
        const label = closed ? 'Session changed · Reload to continue'
            : down ? 'Updates paused' : !checked ? 'Checking…'
            : joined ? 'Live connected' + (signalAt ? ' · Signal ' + signalAt : '')
            : 'Checking every 5 seconds';
        if (state.textContent !== label) state.textContent = label;
    }
    function shutdown() {
        closed = true;
        suspend();
        clearCounts();
        status();
    }
    async function refreshSummary() {
        if (!summary || !visible()) return;
        if (request) { dirty = true; return; }
        const ctrl = request = new AbortController();
        const timer = setTimeout(() => ctrl.abort(), 9000);
        try {
            const response = await fetch(summary.dataset.url, {
                credentials:'same-origin', mode:'same-origin', cache:'no-store',
                headers:{Accept:'application/json'}, signal: ctrl.signal
            });
            if (ctrl !== request) return;
            if (response.redirected || [401,403,419].includes(response.status)) return shutdown();
            if (!response.ok) throw Error();
            const data = await response.json();
            if (ctrl !== request || !visible()) return;
            if (data.viewer !== channel) return shutdown();
            if (!Array.isArray(data.counts) || data.counts.length !== counts.length
                || data.counts.some(n => !Number.isSafeInteger(n) || n < 0)) throw Error();
            counts.forEach((el,i) => { el.textContent = data.counts[i].toLocaleString('en-GB'); });
            if (document.getElementById('dv-metrics')) {
                window.dispatchEvent(new CustomEvent('dmeas:overview',{detail:data.overview}));
            }
            checked = true;
            paused = false;
        } catch {
            if (ctrl === request) { paused = true; clearCounts(); }
        } finally {
            clearTimeout(timer);
            if (ctrl === request) {
                request = null;
                status();
                if (dirty) { dirty = false; refreshSummary(); }
            }
        }
    }
    function signal(scope) {
        if (!visible() || !scopes.has(scope)) return;
        pending.add(scope);
        if (scope === 'teams') { pending.add('routing'); pending.add('assignments'); pending.add('tracking'); pending.add('messages'); }
        if (scope === 'areas') { pending.add('routing'); pending.add('tracking'); pending.add('assignments'); }
        if (batch) return;
        batch = setTimeout(() => {
            batch = null;
            if (visible()) {
                for (const name of pending) window.dispatchEvent(new Event('dmeas:' + name));
                signalAt = new Date().toLocaleTimeString('en-GB', {timeZone:'Asia/Colombo',hour12:false});
                status();
                if (scope !== 'tracking' || pending.size > 1) refreshSummary();
            }
            pending.clear();
        }, 140);
    }
    function disconnect() {
        clearTimeout(retry);
        clearTimeout(timeout);
        clearInterval(heartbeat);
        authorizing?.abort();
        const old = socket;
        socket = null;
        joined = false;
        if (old) { old.onclose = old.onerror = old.onmessage = null; old.close(); }
        status();
    }
    function reconnect() {
        disconnect();
        if (!visible()) return;
        retry = setTimeout(connect, wait + Math.random()*250);
        wait = Math.min(30000, wait*2);
    }
    function connect() {
        if (socket || !visible() || !key || !csrf || !/^\d{1,5}$/.test(port)
            || !window.WebSocket || location.protocol !== 'http:'
            || !['127.0.0.1','localhost'].includes(location.hostname)) return;
        clearTimeout(retry);
        let ws;
        try {
            ws = socket = new WebSocket('ws://127.0.0.1:' + port + '/app/' + encodeURIComponent(key)
                + '?protocol=7&client=js&version=8.6.0');
        } catch { reconnect(); return; }
        const send = (event, data) => ws.send(JSON.stringify({event, data}));
        let stage = 'opening', last = Date.now();
        timeout = setTimeout(reconnect, 16000);
        ws.onerror = ws.onclose = () => { if (ws === socket) reconnect(); };
        ws.onmessage = async ({data}) => {
            if (ws !== socket || !visible()) return;
            last = Date.now();
            try {
                const msg = JSON.parse(data);
                const decode = () => typeof msg.data === 'string' ? JSON.parse(msg.data) : msg.data;
                if (msg.event === 'pusher:ping') return send('pusher:pong', {});
                if (['pusher:error','pusher:subscription_error','pusher_internal:subscription_error'].includes(msg.event)) {
                    return reconnect();
                }
                if (stage === 'opening' && msg.event === 'pusher:connection_established') {
                    const id = decode().socket_id;
                    if (typeof id !== 'string' || !/^\d{1,24}\.\d{1,24}$/.test(id)) throw Error();
                    stage = 'authorizing';
                    authorizing = new AbortController();
                    const response = await fetch('/broadcasting/auth', {
                        method:'POST', mode:'same-origin', credentials:'same-origin', redirect:'error',
                        cache:'no-store', signal:authorizing.signal,
                        headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':csrf},
                        body:JSON.stringify({socket_id:id,channel_name:channel})
                    });
                    if (ws !== socket) return;
                    if ([401,403,419].includes(response.status)) return shutdown();
                    if (!response.ok) throw Error();
                    const reply = await response.json();
                    if (ws !== socket || !visible()) return;
                    if (typeof reply.auth !== 'string' || !reply.auth.startsWith(key + ':')) throw Error();
                    stage = 'joining';
                    return send('pusher:subscribe', {channel,auth:reply.auth});
                }
                if (msg.channel !== channel) return;
                if (stage === 'joining' && msg.event === 'pusher_internal:subscription_succeeded') {
                    stage = 'joined';
                    clearTimeout(timeout);
                    joined = true;
                    wait = 1000;
                    status();
                    heartbeat = setInterval(() => {
                        if (Date.now() - last > 60000) return reconnect();
                        if (Date.now() - last > 30000) {
                            try { send('pusher:ping', {}); } catch { reconnect(); }
                        }
                    }, 15000);
                } else if (stage === 'joined' && msg.event === 'dmeas.refresh') {
                    signal(decode()?.scope);
                }
            } catch {
                if (ws === socket) reconnect();
            }
        };
    }
    function suspend() {
        disconnect();
        clearInterval(ticker);
        ticker = null;
        clearTimeout(batch);
        batch = null;
        pending.clear();
        dirty = false;
        request?.abort();
        request = null;
        checked = false;
        signalAt = '';
        clearCounts();
        status();
    }
    function resume() {
        if (!visible()) return suspend();
        if (summary && !ticker) {
            summary.hidden = false;
            refreshSummary();
            ticker = setInterval(refreshSummary,5000);
        }
        connect();
        status();
    }
    window.addEventListener('pagehide', () => { left = true; suspend(); });
    window.addEventListener('pageshow', () => { left = false; resume(); });
    window.addEventListener('offline', suspend);
    window.addEventListener('online', resume);
    document.addEventListener('visibilitychange', resume);
    resume();
})();
