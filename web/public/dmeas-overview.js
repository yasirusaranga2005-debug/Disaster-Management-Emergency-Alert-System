(() => {
    'use strict';
    const home = document.getElementById('dv-home');
    if (!home || home.dataset.ready) return;
    home.dataset.ready = 'true';
    const get = id => document.getElementById('dv-' + id);

    // Short codes always remain readable. Only the final, explicit link is a tel: URL.
    for (const button of home.querySelectorAll('button[data-number]')) {
        const dialog = get('confirm-' + button.dataset.number);
        if (!dialog || typeof dialog.showModal !== 'function') continue;
        button.disabled = false;
        button.addEventListener('click', () => {
            if (!dialog.open) dialog.showModal();
        });
        dialog.querySelector('[data-dismiss]').addEventListener('click', () => dialog.close());
        dialog.addEventListener('close', () => {
            if (!document.hidden) button.focus({preventScroll:true});
        });
        document.addEventListener('visibilitychange', () => {
            if (document.hidden && dialog.open) dialog.close();
        });
    }
    window.addEventListener('pagehide', () => {
        home.querySelectorAll('dialog[open]').forEach(d => d.close());
    });
    const panels = get('panels');
    if (!panels) return;
    const alert = document.getElementById('la-notice');
    if (alert) get('alerts').append(alert);
    const area = get('region'), reset = get('reset'), tip = home.querySelector('.dv-hint');
    const paths = [...home.querySelectorAll('path[data-region]')];
    const levels = ['Critical','High','Medium','Low'];
    const slots = [...home.querySelectorAll('[data-level]')];
    const baseNames = paths.map(el => el.dataset.region);
    const recent = get('timeline');
    const empty = get('empty');
    const fmt = new Intl.NumberFormat('en-GB');
    const newRow = () => [0,0,0,0];
    let table, latest, districts = '', ready = false;
    function options() {
        const all = [...new Set([...baseNames, ...table.keys()])].sort((a,b) => a.localeCompare(b,'en'));
        const key = JSON.stringify(all);
        if (key === districts) return;
        districts = key;
        const selected = area.value;
        area.replaceChildren(new Option('All districts',''), ...all.map(name => new Option(name,name)));
        area.value = all.includes(selected) ? selected : '';
    }
    function total(row) { return row ? row.reduce((a,b) => a+b,0) : 0; }
    function draw() {
        if (!ready) return;
        const selected = area.value;
        const count = newRow();
        for (const [name, row] of table) {
            if (!selected || selected === name) row.forEach((n,i) => count[i] += n);
        }
        const sum = total(count);
        get('total').textContent = fmt.format(sum);
        const known = baseNames.includes(selected);
        get('area-label').textContent = selected ? selected + (known ? '' : ' · No outline') : 'Across Sri Lanka';
        reset.hidden = !selected;
        slots.forEach((slot,i) => {
            slot.querySelector('dd').textContent = fmt.format(count[i]);
            slot.style.setProperty('--size', (sum ? 100*count[i]/sum : 0)+'%');
        });
        for (const path of paths) {
            const name = path.dataset.region;
            const n = total(table.get(name));
            path.classList.toggle('dv-has', n > 0);
            path.classList.toggle('dv-picked', name === selected);
            path.querySelector('title').textContent = name + ' · ' + n + ' open';
        }
    }
    function select(name) {
        area.value = name;
        tip.hidden = true;
        draw();
    }
    area.addEventListener('change',draw);
    reset.addEventListener('click', () => { select(''); area.focus({preventScroll:true}); });
    for (const path of paths) {
        const name = path.dataset.region;
        path.addEventListener('click', () => { if (ready) select(area.value === name ? '' : name); });
        path.addEventListener('pointerenter', () => {
            if (!ready) return;
            tip.textContent = name + ' · ' + total(table.get(name)) + ' open';
            tip.hidden = false;
        });
        path.addEventListener('pointerleave', () => { tip.hidden = true; });
    }
    const element = (tag, text) => {
        const el = document.createElement(tag);
        if (text !== undefined) el.textContent = text;
        return el;
    };
    function timeline(items) {
        const key = JSON.stringify(items);
        if (key === latest) return;
        latest = key;
        const fragment = document.createDocumentFragment();
        for (const item of items) {
            const row = element('li');
            const anchor = element('a');
            const url = new URL(panels.dataset.map,location.origin);
            url.searchParams.set('focus',item.reference);
            anchor.href = url.href;
            const title = element('strong',item.category + ' in ' + item.district);
            const severity = element('span',item.severity);
            severity.className = 'dv-pill';
            const status = element('span',item.status);
            status.className = 'dv-status';
            const time = element('small',item.updated);
            row.dataset.level = item.severity;
            anchor.append(title,severity,status,time);
            row.append(anchor);
            fragment.append(row);
        }
        recent.replaceChildren(fragment);
        empty.textContent = 'No verified incidents are open on the map.';
        empty.hidden = items.length > 0;
    }
    function clear() {
        ready = false;
        latest = null;
        table = new Map();
        options();
        tip.hidden = reset.hidden = true;
        area.disabled = true;
        get('total').textContent = '—';
        get('area-label').textContent = 'Awaiting update';
        for (const slot of slots) {
            slot.querySelector('dd').textContent = '—';
            slot.style.removeProperty('--size');
        }
        for (const path of paths) {
            path.classList.remove('dv-has','dv-picked');
            path.querySelector('title').textContent = path.dataset.region;
        }
        recent.replaceChildren();
        empty.textContent = 'Incident data unavailable. Check the connection or sign in again.';
        empty.hidden = false;
    }
    window.addEventListener('dmeas:overview', ({detail}) => {
        if (!detail || !Array.isArray(detail.districts) || !Array.isArray(detail.recent)) return clear();
        const next = new Map();
        for (const row of detail.districts) {
            if (!row || !Number.isSafeInteger(row.total) || row.total < 0 || typeof row.district !== 'string'
                || !levels.includes(row.severity)) return clear();
            if (!next.has(row.district)) next.set(row.district,newRow());
            next.get(row.district)[levels.indexOf(row.severity)] += row.total;
        }
        if (detail.recent.some(item => !item || !levels.includes(item.severity)
            || !['district','category','reference','updated','status'].every(k => typeof item[k] === 'string'))) return clear();
        if (!tip.hidden) tip.hidden = true;
        table = next;
        options();
        ready = true;
        area.disabled = false;
        draw();
        timeline(detail.recent);
    });
    window.addEventListener('dmeas:overview-clear',clear);
    area.disabled = true;
    panels.hidden = false;
})();
