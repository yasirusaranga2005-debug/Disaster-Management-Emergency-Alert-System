(() => {
    'use strict';
    const byId = id => document.getElementById(id);
    const box = byId('team-inbox');
    if (!box) return;
    const list = byId('team-results');
    const sync = byId('team-sync');
    const note = byId('rp-note');
    const dialog = byId('rp-dialog');
    const info = byId('rp-map-info');
    const clock = new Intl.DateTimeFormat('en-GB', {
        hour:'2-digit', minute:'2-digit', second:'2-digit', timeZone:'Asia/Colombo'
    });
    let pending = null, last = null, saving = false, ended = false, noticeTimer;
    let leaflet = null, map = null, shown = null, generation = 0;

    function say(text, error = false) {
        clearTimeout(noticeTimer);
        note.textContent = text;
        if (text === 'Team progress saved.') noticeTimer = setTimeout(() => say(''),5000);
        note.classList.toggle('error',error);
    }

    function resetMap() {
        ++generation;
        shown = null;
        if (map) map.remove();
        map = null;
        byId('rp-map').replaceChildren();
        byId('rp-place').textContent = info.textContent = '';
        if (dialog.open) dialog.close();
    }
    byId('rp-close').addEventListener('click',resetMap);
    dialog.addEventListener('close',() => { if (!dialog.open && shown) resetMap(); });

    function asset(ext, integrity) {
        return new Promise((resolve,reject) => {
            const css = ext === 'css';
            const item = document.createElement(css ? 'link' : 'script');
            item.crossOrigin = 'anonymous';
            item.integrity = integrity;
            if (css) item.rel = 'stylesheet';
            item[css ? 'href' : 'src'] = 'https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.' + ext;
            const timer = setTimeout(() => { item.remove(); reject(); },12000);
            item.onload = () => { clearTimeout(timer); resolve(); };
            item.onerror = () => { clearTimeout(timer); item.remove(); reject(); };
            document.head.append(item);
        });
    }
    async function showMap(button) {
        const {map:id,lat,lng,radius,ref} = button.dataset;
        const token = ++generation;
        shown = id;
        byId('rp-place').textContent = ref + ' · ' + lat + ', ' + lng + ' · ' + radius + ' m';
        info.textContent = 'Loading map…';
        dialog.showModal();
        try {
            leaflet ??= Promise.all([
                asset('css','sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY='),
                asset('js','sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=')
            ]);
            await leaflet;
            if (token !== generation || !dialog.open) return;
            const point = [Number(lat),Number(lng)];
            map = L.map('rp-map',{scrollWheelZoom:false});
            L.circle(point,{radius:Number(radius),color:'#225a97',weight:2,fillOpacity:0.12}).addTo(map);
            map.fitBounds(L.latLng(point).toBounds(2 * Number(radius)),{padding:[20,20],maxZoom:16});
            info.textContent = 'Red pin · Reported location. Blue circle · Officer-confirmed area.';
            const layer = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{
                maxZoom:19, attribution:'&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>'
            });
            layer.on('tileerror',() => {
                if (token === generation) info.textContent = 'Map tiles unavailable or incomplete. Refer to the coordinates above.';
            });
            layer.addTo(map);
            L.circleMarker(point,{radius:9,weight:3,color:'white',fillColor:'#b2382a',fillOpacity:1})
                .addTo(map).bindTooltip('Reported location');
        } catch {
            leaflet = null;
            if (token === generation) info.textContent = 'Map unavailable. Use the reported coordinates above.';
        }
    }
    list.addEventListener('click',event => {
        const button = event.target.closest('[data-map]');
        if (button && !ended) showMap(button);
    });

    function stop() {
        ended = true;
        clearInterval(timer);
        resetMap();
        last = null;
        box.textContent = 'Access ended. Return to the sign-in page.';
    }
    function expired(response) {
        return response.redirected || [401,403,419].includes(response.status);
    }

    async function refresh() {
        if (ended || saving || pending || document.hidden) return;
        const control = pending = new AbortController();
        const timeout = setTimeout(() => control.abort(),11000);
        try {
            const response = await fetch(box.dataset.url,{
                credentials:'same-origin',cache:'no-store',headers:{'X-Requested-With':'XMLHttpRequest'},
                signal:control.signal
            });
            if (pending !== control) return;
            if (expired(response)) return stop();
            if (!response.ok) throw Error();
            const html = await response.text();
            if (pending !== control || ended) return;
            if (html !== last) {
                const root = new DOMParser().parseFromString(html,'text/html').getElementById('team-jobs');
                if (!root) throw Error();
                if (root.dataset.viewer !== box.dataset.viewer) return stop();
                const roster = root.querySelector('#rp-roster');
                if (roster) roster.open = Boolean(byId('rp-roster')?.open);
                const focus = list.contains(document.activeElement) && document.activeElement.id;
                if (shown && !root.querySelector('#rp-open-' + shown)) resetMap();
                list.replaceChildren(root);
                if (focus) byId(focus)?.focus({preventScroll:true});
                last = html;
            }
            sync.textContent = 'Checked ' + clock.format(new Date()) + ' · Every 5 seconds';
        } catch {
            if (!ended && pending === control) {
                resetMap();
                last = null;
                list.replaceChildren();
                sync.textContent = 'Could not check assignments. Retrying automatically.';
            }
        } finally {
            clearTimeout(timeout);
            if (pending === control) pending = null;
        }
    }
    list.addEventListener('submit',async event => {
        event.preventDefault();
        const form = event.target;
        if (ended || saving || !form.matches('form[data-step]')) return;
        if (!window.confirm('Record “' + form.dataset.step + '” for ' + form.dataset.ref + ' on behalf of your team?')) return;
        const button = form.querySelector('button');
        saving = button.disabled = true;
        pending?.abort();
        pending = null;
        say('Saving progress…');
        try {
            const response = await fetch(form.action,{
                method:'POST',body:new FormData(form),credentials:'same-origin',cache:'no-store',
                headers:{Accept:'application/json'},signal:AbortSignal.timeout(14000)
            });
            if (expired(response)) return stop();
            if ([404,409,422].includes(response.status)) {
                say('The assignment changed. Check the latest team progress.',true);
            } else if (response.status === 429) {
                say('Too many updates. Wait a minute and check progress.',true);
            } else {
                if (!response.ok) throw Error();
                const result = await response.json();
                if (result.recorded !== form.dataset.step) throw Error();
                say('Team progress saved.');
            }
        } catch {
            say('Save not confirmed. Check the latest step before trying again.',true);
        } finally {
            saving = button.disabled = false;
            refresh();
        }
    });
    const timer = setInterval(refresh,5000);
    document.addEventListener('visibilitychange',() => {
        if (!document.hidden) refresh();
    });
    window.addEventListener('dmeas:assignments', () => refresh());
    window.addEventListener('online',refresh);
    window.addEventListener('pagehide',() => {
        pending?.abort();
        pending = last = null;
        resetMap();
        list.replaceChildren();
        say('');
    });
    window.addEventListener('pageshow',event => { if (event.persisted) refresh(); });
    refresh();
})();