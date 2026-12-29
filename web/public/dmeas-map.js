(() => {
    'use strict';
    const root = document.getElementById('im');
    if (!root) return;
    const el = name => document.getElementById('im-' + name);
    const list = el('list'), search = el('search'), district = el('district'), severity = el('severity');
    const notice = el('warning'), sync = el('sync'), open = el('open'), canvas = el('canvas');
    const create = (tag, text = '', cls = '') => {
        const node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text) node.textContent = text;
        return node;
    };
    const name = row => row.category + ' in ' + row.district;
    const metres = row => row.radius.toLocaleString('en-GB') + ' m';
    const badge = row => {
        const node = create('span', row.severity + ' severity', 'im-tag');
        node.dataset.level = row.severity;
        return node;
    };
    const focus = new URLSearchParams(location.search).get('focus');
    let data = JSON.parse(root.dataset.snapshot), signature = JSON.stringify(data);
    delete root.dataset.snapshot;
    let picked = Boolean(focus), selected = focus || null, visible = [], message = '', map, layers, tiles, resize;
    let paused = false;
    let busy = false, ended = false, last = '', timer;
    const choose = (ref, fromMap = false) => {
        picked = true;
        selected = ref;
        message = '';
        highlight(true, fromMap);
        if (!fromMap && matchMedia('(max-width:950px)').matches) {
            document.querySelector('.im-stage').scrollIntoView({block:'start'});
        }
    };
    function setDistricts() {
        const old = district.value;
        const values = new Set(data.zones.map(row => row.district));
        if (old) values.add(old);
        district.replaceChildren(new Option('All districts', ''));
        [...values].sort().forEach(value => district.add(new Option(value, value)));
        district.value = old;
    }
    function render(reason) {
        const term = search.value.trim().toLowerCase();
        const old = selected;
        const before = visible.find(row => row.reference === selected);
        visible = data.zones.filter(row =>
            (!district.value || district.value === row.district) &&
            (!severity.value || severity.value === row.severity) &&
            [row.category, row.reference, row.district, row.status].some(v => v.toLowerCase().includes(term)));
        if (reason !== 'poll') message = '';
        if (!visible.some(row => row.reference === old)) {
            if (old && reason !== 'filter' && reason !== 'clear') {
                message = 'The selected area is no longer on the open map. Check your alert or report history.';
            }
            selected = message ? null : visible[0]?.reference || null;
        }
        el('precision').textContent = (data.exact
            ? 'The centre and radius match alert targeting. '
            : 'Approximate centres · Radii are confirmed. Alert matching uses the original centre. ') +
            'The map cannot confirm safety. Follow official local guidance.';
        const active = document.activeElement?.dataset?.ref;
        const scroll = list.scrollTop;
        const fragment = document.createDocumentFragment();
        visible.forEach((row, index) => {
            const button = create('button');
            button.type = 'button';
            button.dataset.ref = row.reference;
            const body = create('span');
            body.append(create('b', name(row)), badge(row), create('small', row.status + ' · ' + metres(row)),
                create('span', row.reference, 'im-ref'));
            button.append(create('span', String(index + 1), 'im-num'), body);
            button.onclick = () => choose(row.reference);
            fragment.append(button);
        });
        if (!visible.length) {
            fragment.append(create('div', data.zones.length ? 'No matching incidents. Try clearing the filters.'
                : 'No open incidents with verified areas.', 'im-pad'));
        }
        list.replaceChildren(fragment);
        el('count').textContent = visible.length;
        if (active) Array.from(list.children).find(n => n.dataset.ref === active)?.focus({preventScroll:true});
        list.scrollTop = reason === 'poll' ? scroll : 0;
        const after = visible.find(row => row.reference === selected);
        const moved = after && (!before || before.lat !== after.lat || before.lng !== after.lng);
        if (reason === 'filter' || reason === 'clear') picked = false;
        highlight(Boolean(moved) || reason !== 'poll', reason !== 'poll', !picked);
    }
    function highlight(move, reveal, fitAll = false) {
        const index = visible.findIndex(row => row.reference === selected);
        const row = visible[index];
        list.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.ref === selected)));
        if (row && reveal) {
            const top = list.children[index].getBoundingClientRect().top - list.getBoundingClientRect().top;
            if (top < 0 || top + list.children[index].offsetHeight > list.clientHeight) list.scrollTop += top;
        }
        const detail = el('detail');
        detail.replaceChildren();
        if (row) {
            const heading = create('div', '', 'im-row');
            heading.append(create('h3', (index + 1) + ' · ' + name(row)), badge(row));
            const fields = create('dl');
            for (const [term, value] of [['Status',row.status],['Confirmed radius',metres(row)],['Updated',row.updated]]) {
                const field = create('div');
                field.append(create('dt',term),create('dd',value));
                fields.append(field);
            }
            detail.append(heading,create('div',row.reference,'im-ref'), fields);
            if (row.response?.length && !paused) {
                const panel = create('section','','im-teams');
                panel.style.cssText='padding:14px 16px;border-left:4px solid #20674f;background:#eef7f4;margin:12px 0';
                panel.append(create('b','Response teams · Officer approved'));
                for (const update of row.response) {
                    const line = create('p');
                    line.append(create('strong',update.service+' · '+update.progress),create('br'),
                        create('small','Approved '+update.approved+' · Sri Lanka'));
                    panel.append(line);
                }
                panel.append(create('small','Progress updates only. Team positions are private.'));
                detail.append(panel);
            }
            if (root.dataset.directory) {
                const url = new URL(root.dataset.directory, location.href);
                url.searchParams.set('focus', row.reference);
                const resources = create('a', 'Find nearby resources →');
                resources.href = url.href;
                resources.style.fontWeight = '600';
                detail.append(resources);
            }
            const same = visible.filter(r => r.lat === row.lat && r.lng === row.lng).length;
            if (same > 1) detail.append(create('p', same + ' incidents share this point. Select a row or tap the pin to cycle through them.'));
        } else {
            detail.append(create('p',message || 'No incident selected.'));
        }
        el('fit').disabled = !visible.length;
        if (map) draw(!fitAll && move && row ? row : null, move);
    }
    function draw(target, move) {
        layers.clearLayers();
        const groups = new Map();
        const ordered = visible.map((row,i) => ({row, i, chosen:row.reference === selected}));
        ordered.sort((a,b) => Number(a.chosen) - Number(b.chosen));
        let bounds = L.latLngBounds([]), single;
        for (const {row, i, chosen} of ordered) {
            const point = [row.lat, row.lng];
            const key = point.join(',');
            if (!groups.has(key)) groups.set(key, []);
            groups.get(key).push({row, i, chosen});
            const circle = L.circle(point, {radius:row.radius, weight:chosen ? 3 : 2,
                color:chosen ? '#155e93' : '#218375', fillOpacity:chosen ? .21 : .12, interactive:false}).addTo(layers);
            bounds.extend(circle.getBounds());
            if (target === row) single = circle.getBounds();
        }
        for (const group of groups.values()) {
            group.sort((a,b) => a.i - b.i);
            const current = group.findIndex(item => item.chosen);
            const {row, i, chosen} = group[Math.max(0, current)];
            const title = (i + 1) + ' · ' + name(row) + (group.length > 1 ? ' · ' + group.length + ' here' : '');
            const icon = L.divIcon({className:'im-pin' + (chosen ? ' chosen' : ''),
                html:String(i + 1), iconSize:[32,32], iconAnchor:[16,16]});
            const marker = L.marker([row.lat,row.lng], {icon, title, zIndexOffset:chosen ? 1000 : 0})
                .addTo(layers).bindTooltip(create('span',title), {direction:'top',offset:[0,-16]});
            marker.getElement().setAttribute('aria-label',title);
            marker.on('click', () => choose(group[(current + 1) % group.length].row.reference, true));
        }
        if (!move) return;
        if (bounds.isValid()) map.fitBounds(single || bounds, {padding:[26,26],maxZoom:17,animate:false});
        else map.setView([7.7,80.7], 7);
    }
    function leaflet(ext, integrity) {
        return new Promise((resolve,reject) => {
            const file = create(ext === 'js' ? 'script' : 'link');
            const url = 'https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.' + ext;
            file.integrity = integrity;
            file.crossOrigin = 'anonymous';
            if (ext === 'js') file.src = url;
            else { file.rel = 'stylesheet'; file.href = url; }
            const timeout = setTimeout(() => file.onerror(), 14000);
            file.onload = () => { clearTimeout(timeout); resolve(); };
            file.onerror = () => { clearTimeout(timeout); file.remove(); reject(new Error()); };
            document.head.append(file);
        });
    }
    const cssHash = 'sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=';
    const jsHash = 'sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=';
    let styled = false;
    open.onclick = async () => {
        open.disabled = true;
        open.textContent = 'Loading map…';
        try {
            if (!styled) { await leaflet('css',cssHash); styled = true; }
            if (!window.L) await leaflet('js',jsHash);
            if (ended) return;
            canvas.hidden = false;
            map = L.map(canvas, {scrollWheelZoom:false, minZoom:2, maxZoom:19, zoomAnimation:false}).setView([7.7,80.7], 7);
            layers = L.layerGroup().addTo(map);
            const row = visible.find(r => r.reference === selected);
            draw(picked ? row : null, true);
            tiles = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                noWrap:true,maxZoom:19,attribution:'&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>'
            }).on('tileerror', () => { el('tiles').hidden = false; }).addTo(map);
            el('invite').hidden = true;
            el('key').hidden = el('fit').hidden = false;
            if ('ResizeObserver' in window) {
                resize = new ResizeObserver(() => map?.invalidateSize({pan:false}));
                resize.observe(canvas);
            }
            if (matchMedia('(max-width:950px)').matches) {
                document.querySelector('.im-stage').scrollIntoView({block:'start'});
            }
            canvas.focus({preventScroll:true});
        } catch {
            resize?.disconnect();
            map?.remove();
            map = null;
            canvas.hidden = true;
            open.disabled = false;
            open.textContent = 'Retry map';
            el('service').textContent = 'Map unavailable. Check your connection or use the incident list.';
        }
    };
    el('fit').onclick = () => { picked = false; draw(null,true); };
    el('retry').onclick = () => { el('tiles').hidden = true; tiles.redraw(); };
    search.oninput = district.onchange = severity.onchange = () => render('filter');
    el('clear').onclick = () => {
        search.value = district.value = severity.value = '';
        selected = null;
        render('clear');
        search.focus();
    };
    function stale(text) {
        paused = true;
        el('detail').querySelector('.im-teams')?.remove();
        sync.classList.add('stale');
        sync.textContent = last ? 'Last checked ' + last : 'Updates paused';
        notice.textContent = text;
        notice.hidden = false;
    }
    function expire() {
        ended = true;
        clearInterval(timer);
        resize?.disconnect();
        map?.remove();
        map = null;
        data = {zones:[]};
        visible = [];
        list.replaceChildren();
        el('detail').replaceChildren();
        el('body').hidden = true;
        stale('Access changed. Sign in again to see the map.');
    }
    async function check() {
        if (busy || ended || document.hidden) return;
        busy = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 10000);
        try {
            const response = await fetch(root.dataset.feed, {credentials:'same-origin', cache:'no-store',
                headers:{Accept:'application/json'},signal:controller.signal});
            if (response.redirected || [401,403,419].includes(response.status)) return expire();
            if (!response.ok) throw new Error();
            const next = await response.json();
            if (!Array.isArray(next.zones) || typeof next.exact !== 'boolean') throw new Error();
            const nextSignature = JSON.stringify(next);
            if (navigator.onLine === false) return stale('Connection lost. Check again when online.');
            if (nextSignature !== signature || paused) {
                paused = false;
                data = next;
                setDistricts();
                render('poll');
                signature = nextSignature;
            }
            last = new Date().toLocaleTimeString('en-GB',{timeZone:'Asia/Colombo',hour12:false});
            sync.classList.remove('stale');
            sync.textContent = 'Checked ' + last + ' · Every 5 seconds';
            notice.hidden = true;
        } catch {
            stale('Live updates unavailable. The list may be out of date. Retrying automatically.');
        } finally {
            clearTimeout(timeout);
            busy = false;
        }
    }
    document.addEventListener('visibilitychange',check);
    window.addEventListener('dmeas:areas', () => check());
    window.addEventListener('online',check);
    window.addEventListener('offline',() => { if (!ended) stale('Offline. Showing the last available list.'); });
    window.addEventListener('pageshow',e => { if (e.persisted) check(); });
    sync.hidden = el('body').hidden = false;
    setDistricts();
    render('start');
    el('basic').remove();
    timer = setInterval(check,5000);
    check();
})();
