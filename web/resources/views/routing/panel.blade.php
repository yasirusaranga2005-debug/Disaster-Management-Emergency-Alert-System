@extends('auth.layout')

@section('content')
<style>
    .ar { color:var(--ink);overflow-wrap:anywhere }
    .ar :is(h1,h2,h3,p,button,form,fieldset,ul,label,select) { margin:0 }
    .ar .row { display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px 18px }
    .ar h2 { font-size:19px;line-height:1.3 }
    .ar h3 { font-size:17px;line-height:1.4 }
    .ar p { line-height:1.5 }
    .ar .intro { margin:6px 0 20px;max-width:78ch }
    .ar .hint { font-size:14px;color:#526779;line-height:1.5 }
    .ar .muted { margin-top:5px }
    .ar .panel { background:white;border:1px solid var(--line);border-radius:7px;min-width:0 }
    .ar .pad,.ar .card { padding:19px 22px }
    .ar .card { border-top:1px solid var(--line) }
    .ar .split { display:grid;grid-template-columns:minmax(0,1.25fr) minmax(300px,1fr);align-items:start;gap:20px }
    .ar .half { display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px }
    .ar form label,.ar legend { display:block;font-size:14px;font-weight:600;margin:14px 0 5px;padding:0 }
    .ar input:not([type=checkbox]),.ar select { background:white;color:#182f45;width:100%;min-width:0;
        font-size:16px;border:1px solid #97a9b7;border-radius:4px;min-height:43px;padding:8px 10px }
    .ar fieldset { border:0;min-width:0;padding:0;margin-top:16px }
    .ar .checks { max-height:170px;overflow:auto;padding:5px 12px;border:1px solid #bccbd6;border-radius:4px }
    .ar .checks label { display:flex;gap:9px;align-items:center;cursor:pointer;margin:0;min-height:37px;
        font-weight:400;font-size:15px }
    .ar .checks input { margin:0;width:17px;height:17px;accent-color:#245479;flex-shrink:0 }
    .ar button,.ar a.action { width:auto;min-height:42px;padding:9px 14px;font-size:15px;
        display:inline-flex;justify-content:center;align-items:center;font-weight:600;border-radius:4px }
    .ar button:disabled { opacity:.65;cursor:wait }
    .ar a { text-underline-offset:3px }
    .ar a.action { background:white;border:1px solid #a1b4c2;color:#244b70;text-decoration:none }
    .ar a.action:hover { background:#edf4fa }
    .ar .ref { font:13px/1.5 Consolas,monospace;display:block;color:#3e566c;margin-top:5px }
    .ar .chip { display:inline-block;font-size:14px;font-weight:600;padding:4px 9px;background:#e7f0f9;
        color:#264f72;border-radius:4px }
    .ar .ok { color:#20573c;background:#e7f4ec }
    .ar .hold { color:#7d4b0a;background:#fff2d8 }
    .ar .subrow { margin-top:14px;border-top:1px solid #e0e6eb;padding-top:13px;gap:8px 18px }
    .ar .note { padding:11px 14px;border-left:4px solid #327357;margin-bottom:14px;background:#e8f3ec;color:#23543b }
    .ar .note:empty { display:none }
    .ar .note.error { border-color:#ad3929;color:#842a21;background:#fff1ef }
    .ar .bottom { margin-top:18px }
    .ar .explain { background:#fff8e7;border-left:3px solid #c99336;padding:10px 13px;margin-top:12px;color:#68410b }
    #ar-sync { font-size:14px;color:#365f50 }
    @media(max-width:1050px) { .ar .split {grid-template-columns:1fr} .ar .editor {grid-row:1} }
    @media(max-width:580px) {
        .ar .pad,.ar .card {padding:15px}
        .ar .half {display:block}
        .ar .ref {font-size:12px}
        .ar .subrow form,.ar .subrow button {width:100%}
        .ar h2 {font-size:17px}
        .ar .row {gap:8px 10px}
        .ar .intro {margin-bottom:15px}
    }
</style>
<div class="ar" id="ar-work">
    <div class="row">
        <h1>@yield('title')</h1>
        <span id="ar-sync">Updates every 5 seconds</span>
    </div>
    <p class="intro">@yield('intro')</p>
    <p id="ar-notice" role="status" class="note {{ $errors->any() ? 'error' : '' }}">{{ $errors->first() ?: session('notice') }}</p>
    @yield('workspace')
</div>

<script>
(() => {
    const panel = document.getElementById('ar-list');
    const note = document.getElementById('ar-notice');
    const sync = document.getElementById('ar-sync');
    const clock = new Intl.DateTimeFormat('en-GB', {timeZone:'Asia/Colombo',
        hour:'2-digit', minute:'2-digit', second:'2-digit'});
    let busy = false, stopped = false, pending = null, previous = '';
    function notify(message, error = false) {
        note.classList.toggle('error', error);
        note.textContent = message;
    }
    function check(response) {
        if (response.redirected || [401,403,419].includes(response.status)) {
            stopped = true;
            clearInterval(timer);
            document.getElementById('ar-work').textContent = 'Access ended. Return to the dashboard and sign in again.';
            throw new Error('Access ended');
        }
    }
    async function update() {
        if (busy || stopped || document.hidden || pending) return;
        const request = pending = new AbortController();
        const timeout = setTimeout(() => request.abort(), 12000);
        try {
            const response = await fetch(location.href, {credentials:'same-origin', cache:'no-store',
                headers:{'X-DMEAS-Panel':'list',Accept:'application/json'}, signal:request.signal});
            if (pending !== request || busy) return;
            check(response);
            if (!response.ok) throw new Error('Panel unavailable');
            const html = await response.text();
            if (pending !== request || stopped || busy) return;
            if (html !== previous) {
                const root = new DOMParser().parseFromString(html, 'text/html').getElementById('ar-content');
                if (!root) throw new Error('Invalid panel');
                const focused = panel.contains(document.activeElement) ? document.activeElement.id : '';
                const opened = [...panel.querySelectorAll('details[open][id]')].map(d => d.id);
                panel.replaceChildren(root);
                for (const id of opened) {
                    const details = document.getElementById(id);
                    if (details && panel.contains(details)) details.open = true;
                }
                if (focused) document.getElementById(focused)?.focus({preventScroll:true});
                previous = html;
            }
            sync.textContent = 'Checked ' + clock.format(new Date()) + ' · Every 5 seconds';
        } catch {
            if (!stopped && !busy && !document.hidden) sync.textContent = 'Updates paused. Retrying automatically.';
        } finally {
            clearTimeout(timeout);
            if (pending === request) pending = null;
        }
    }
    panel.addEventListener('submit', async event => {
        if (!event.target.matches('form[data-referral], form[data-situation]')) return;
        event.preventDefault();
        if (busy || stopped) return;
        const form = event.target;
        const situation = form.dataset.situation;
        const question = situation
            ? 'Update ' + form.dataset.reference + ' to “' + situation + '” for the reporter? ' +
              (situation === 'Closed' ? 'This ends the incident.' : 'Only confirm an accurate situation.')
            : 'Record an internal referral to ' + form.dataset.referral + ' for ' +
              form.dataset.reference + '? No external message will be sent.';
        if (!window.confirm(question)) return;
        const button = form.querySelector('button');
        busy = button.disabled = true;
        pending?.abort();
        pending = null;
        const request = new AbortController();
        const timeout = setTimeout(() => request.abort(), 15000);
        try {
            const response = await fetch(form.action, {method:'POST', body:new FormData(form),
                credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}, signal:request.signal});
            check(response);
            if ([404,409].includes(response.status)) {
                notify(situation ? 'Response changed. Check team activity and the latest status.' : 'This route or report has changed. Review the current matches.', true);
            } else if (response.status === 429) {
                notify('Too many requests. Wait a minute and check the list.', true);
            } else {
                if (!response.ok) throw new Error('Save was not confirmed');
                const result = await response.json();
                notify(form.dataset.reference + ' · ' + (situation ? result.recorded : form.dataset.referral + ' — ' + result.message));
            }
        } catch {
            if (!stopped) notify('Save not confirmed. Check the latest records before trying again.', true);
        } finally {
            clearTimeout(timeout);
            busy = button.disabled = false;
            if (!stopped) {
                note.scrollIntoView({block:'center'});
                update();
            }
        }
    });
    const timer = setInterval(update, 5000);
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) pending?.abort();
        else update();
    });
    window.addEventListener('dmeas:routing', () => update());
    window.addEventListener('online', update);
    window.addEventListener('pageshow', event => { if (event.persisted) update(); });
})();
</script>
@endsection