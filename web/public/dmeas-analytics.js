(() => {
    'use strict';
    const root = document.getElementById('an');
    if (!root) return;
    const el = name => document.getElementById('an-'+name);
    const live = el('live'), results = el('results'), filter = el('filters');
    const error = el('error'), csv = el('csv'), print = el('print');
    const url = csv.href;
    const selection = () => new URLSearchParams(new FormData(filter)).toString();
    const initial = selection();
    let stopped = false, pending = null, failure = '', prior = '', timer;
    print.hidden = false;
    print.onclick = () => window.print();
    function state() {
        const dirty = selection() !== initial;
        const disabled = stopped || dirty;
        print.disabled = disabled;
        if (disabled) {
            csv.removeAttribute('href');
            csv.setAttribute('aria-disabled','true');
        } else {
            csv.href = url;
            csv.removeAttribute('aria-disabled');
        }
        error.textContent = stopped ? failure : (dirty ?
            'Apply the filters to update the report and enable exports.' : failure);
        error.hidden = !error.textContent;
        live.classList.toggle('paused',Boolean(failure));
    }
    function pause() {
        if (stopped) return;
        failure = 'Updates paused. The last successful figures are still shown. Retrying automatically.';
        state();
    }
    function end() {
        stopped = true;
        clearInterval(timer);
        el('printable').replaceChildren();
        failure = 'Access changed. Reload and sign in again.';
        state();
    }
    async function poll() {
        if (document.hidden || pending || stopped) return;
        const controller = pending = new AbortController();
        const timeout = setTimeout(()=>controller.abort(),12000);
        try {
            const response = await fetch(root.dataset.source,{credentials:'same-origin',cache:'no-store',
                headers:{Accept:'application/json'},signal:controller.signal});
            if (response.redirected || [401,403,419].includes(response.status)) return end();
            if (!response.ok) return pause();
            const data=await response.json();
            if (data.viewer!==root.dataset.viewer || data.role!==root.dataset.role) return end();
            if (typeof data.html!=='string' || !data.stamp) return pause();
            if (prior!==data.html) {
                const position = ['.an-scroll','.an-plot'].map(sel=>{
                    const block=results.querySelector(sel);
                    return [sel,block?.scrollLeft || 0,block===document.activeElement];
                });
                // Only the same-origin, escaped analytics.summary Blade fragment is inserted.
                const template=document.createElement('template');
                template.innerHTML=data.html;
                results.replaceChildren(template.content);
                position.forEach(([sel,offset,focus])=>{
                    const block=results.querySelector(sel);
                    if (!block) return;
                    block.scrollLeft=offset;
                    if (focus) block.focus({preventScroll:true});
                });
                prior=data.html;
            }
            live.textContent='As of '+data.stamp+' · Sri Lanka';
            failure='';
            state();
        } catch {pause();}
        finally {clearTimeout(timeout);pending=null;}
    }
    function validate() {
        const from = el('from').valueAsNumber, to=el('to').valueAsNumber;
        el('to').setCustomValidity(to<from ? 'Choose an end date on or after the start date.' :
            to-from>365*86400000 ? 'Select up to 366 days.' : '');
        state();
    }
    filter.addEventListener('input',validate);
    filter.addEventListener('change',validate);
    document.addEventListener('visibilitychange',()=>{if (!document.hidden) poll();});
    window.addEventListener('online',poll);
    window.addEventListener('offline',pause);
    window.addEventListener('pageshow',e=>{validate();if (e.persisted) poll();});
    validate();
    timer=setInterval(poll,5000);
})();
