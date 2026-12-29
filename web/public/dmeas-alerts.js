(() => {
    'use strict';
    const byId = id => document.getElementById('la-' + id);
    const bell = byId('bell');
    if (!bell) return;
    const list = byId('list');
    const live = byId('live');
    const count = bell.querySelector('b');
    const endpoint = new URL(bell.dataset.endpoint);
    const home = bell.dataset.dashboard === 'yes';
    let previous = '', timer, active, ended = false;
    const notice = document.createElement('a');
    const title = document.createElement('strong');
    const summary = document.createElement('small');
    const link = document.createElement('b');
    if (list) {
        const params = new URLSearchParams(location.search);
        endpoint.searchParams.set('panel', 'list');
        for (const key of ['box', 'page']) {
            if (params.has(key)) endpoint.searchParams.set(key, params.get(key));
        }
    } else {
        const copy = document.createElement('div');
        copy.append(title, summary);
        notice.append(copy, link);
        notice.id = 'la-notice';
        notice.hidden = true;
        notice.setAttribute('aria-live', 'polite');
        document.getElementById('dm-content').prepend(notice);
    }

    const write = (el, value) => { if (el.textContent !== value) el.textContent = value; };
    function state(message, failed) {
        bell.classList.toggle('is-offline', failed);
        bell.title = message;
        if (live) {
            live.classList.toggle('is-offline', failed);
            write(live, message);
        }
    }

    function draw(data) {
        const n = data.unread;
        count.hidden = !n;
        write(count, n > 99 ? '99+' : String(n));
        bell.setAttribute('aria-label', 'Local alerts, ' + n + ' unread');
        if (!list) {
            const latest = data.latest;
            notice.hidden = !home && !n;
            notice.href = bell.href + (n ? '?box=unread' : '');
            notice.classList.toggle('lit', !!n);
            write(title, n ? n + ' unread local alert' + (n === 1 ? '' : 's') : 'Local alerts');
            write(summary, latest
                ? [latest.category + ' in ' + latest.district, latest.severity + ' severity', latest.status].join(' · ')
                : data.until ? 'Location active until ' + data.until + ' (Sri Lanka).' : 'Set a location to receive nearby incident updates.');
            write(link, (n || data.until ? 'View alerts' : 'Set location') + ' →');
            return;
        }
        const on = !!data.until;
        write(byId('mode'), on ? 'On' : 'Off');
        byId('mode').classList.toggle('is-on', on);
        write(byId('expiry'), on ? 'Matching until ' + data.until + '.' : 'Choose a point to receive new alerts here.');
        write(byId('change'), on ? 'Change location' : 'Set location');
        byId('stop').hidden = !on;
        if (typeof data.html !== 'string' || previous === data.html) return;
        // Only a same-origin Blade fragment can replace the list. Preserve open history and focus.
        const open = new Set(Array.from(list.querySelectorAll('details[open]'), x => x.dataset.track));
        const focused = list.contains(document.activeElement) ? document.activeElement : null;
        const id = focused?.id;
        const track = focused?.closest('details')?.dataset.track;
        const url = focused?.href;
        const template = document.createElement('template');
        template.innerHTML = data.html;
        list.replaceChildren(template.content);
        for (const el of list.querySelectorAll('details')) el.open = open.has(el.dataset.track);
        if (focused) {
            const target = Array.from(list.querySelectorAll('a,button,summary')).find(el =>
                (id && el.id === id) || (track && el.closest('details')?.dataset.track === track) || (url && el.href === url));
            (target || list).focus({preventScroll: true});
        }
        if (previous) write(byId('announce'), 'Alerts updated. ' + n + ' unread.');
        previous = data.html;
    }

    function stop() {
        ended = true;
        clearTimeout(timer);
        count.hidden = notice.hidden = true;
        if (list) byId('page').hidden = true;
        location.reload();
    }

    async function check() {
        clearTimeout(timer);
        if (ended || document.hidden) return;
        active?.abort();
        const controller = active = new AbortController();
        const limit = setTimeout(() => controller.abort(), 10000);
        try {
            const res = await fetch(endpoint, {
                cache: 'no-store', credentials: 'same-origin', headers: { Accept: 'application/json' },
                redirect: 'error', signal: controller.signal
            });
            if (active !== controller) return;
            if ([401, 403, 419].includes(res.status)) return stop();
            if (!res.ok) throw new Error();
            const data = await res.json();
            if (active !== controller) return;
            if (data.viewer !== bell.dataset.viewer) return stop();
            draw(data);
            const now = new Date().toLocaleTimeString('en-GB', { timeZone: 'Asia/Colombo' });
            state('Checked ' + now + ' · Every 5 seconds', false);
        } catch {
            if (active !== controller) return;
            state('Alerts may be out of date. Retrying…', true);
            if (!list) {
                notice.hidden = false;
                notice.href = bell.href;
                notice.classList.add('lit');
                write(title, 'Live alerts unavailable');
                write(summary, 'Updates may be delayed. Retrying…');
                write(link, 'View alerts →');
            }
        } finally {
            clearTimeout(limit);
            if (!ended && active === controller && !document.hidden) timer = setTimeout(check, 5000);
        }
    }

    document.addEventListener('visibilitychange', check);
    window.addEventListener('dmeas:alerts', () => check());
    window.addEventListener('online', check);
    window.addEventListener('pageshow', e => { if (e.persisted) check(); });
    check();
    if (!list) return;

    list.addEventListener('submit', async e => {
        const form = e.target;
        if (!form.matches('[data-mark]')) return;
        e.preventDefault();
        const button = form.querySelector('button');
        if (button.disabled) return;
        button.disabled = true;
        try {
            const response = await fetch(form.action, {
                method: 'POST', body: new FormData(form), credentials: 'same-origin',
                headers: { Accept: 'application/json' }, redirect: 'error'
            });
            if ([401, 403, 419].includes(response.status)) return stop();
            if (!response.ok || !(await response.json()).read) throw new Error();
            await check();
        } catch {
            state('Read status not confirmed. Check again.', true);
        } finally {
            button.disabled = false;
        }
    });

    const lat = byId('lat'), lng = byId('lng'), info = byId('result');
    const gps = byId('gps'), open = byId('open'), box = byId('map');
    let map, marker, version = 0;
    function coordinates() {
        return lat.value && lng.value && lat.validity.valid && lng.validity.valid
            ? [Number(lat.value), Number(lng.value)] : null;
    }
    function place(move) {
        if (!map) return;
        if (marker) marker.remove();
        const point = coordinates();
        if (!point) return;
        if (move) map.setView(point, 15);
        marker = L.circleMarker(point, {radius: 8, color: '#fff', weight: 3, fillColor: '#155786', fillOpacity: 1}).addTo(map);
    }
    function select(a, b, move) {
        version++;
        lat.value = a.toFixed(6);
        lng.value = b.toFixed(6);
        place(move);
        info.textContent = 'Review the point, then save to enable matching.';
    }
    for (const field of [lat, lng]) field.oninput = () => {
        version++;
        place(false);
        info.textContent = 'Check your coordinates before saving.';
    };
    gps.onclick = () => {
        const snapshot = ++version;
        const denied = () => {
            gps.disabled = false;
            if (version === snapshot) info.textContent = 'Location unavailable. Pick on the map or enter coordinates.';
        };
        if (!navigator.geolocation) return denied();
        gps.disabled = true;
        info.textContent = 'Requesting your current position…';
        navigator.geolocation.getCurrentPosition(pos => {
            gps.disabled = false;
            if (version !== snapshot) return;
            select(pos.coords.latitude, pos.coords.longitude, true);
            info.textContent = 'GPS accuracy about ' + Math.ceil(pos.coords.accuracy) + ' m. Check before saving.';
        }, denied, { maximumAge: 0, timeout: 12000, enableHighAccuracy: true });
    };

    function leaflet(ext, integrity) {
        return new Promise((resolve, reject) => {
            const asset = document.createElement(ext === 'js' ? 'script' : 'link');
            asset.integrity = integrity;
            asset.crossOrigin = 'anonymous';
            const url = 'https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.' + ext;
            if (ext === 'js') asset.src = url;
            else { asset.rel = 'stylesheet'; asset.href = url; }
            asset.onload = resolve;
            asset.onerror = () => { asset.remove(); reject(new Error()); };
            document.head.append(asset);
        });
    }
    byId('editor').ontoggle = () => { if (byId('editor').open && map) map.invalidateSize(); };
    open.onclick = async () => {
        open.disabled = true;
        info.textContent = 'Loading map…';
        try {
            await Promise.all([
                leaflet('css', 'sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY='),
                leaflet('js', 'sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=')
            ]);
            box.hidden = false;
            map = L.map(box, {scrollWheelZoom: false}).setView(coordinates() || [7.7,80.7], coordinates() ? 15 : 7);
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                noWrap: true, maxZoom: 19,
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>'
            }).on('tileerror', () => { info.textContent = 'Some tiles failed. Check your coordinates.'; }).addTo(map);
            map.on('click', e => select(e.latlng.lat, e.latlng.wrap().lng, false));
            place(false);
            open.hidden = true;
            info.textContent = 'Zoom in and tap the location you want to follow.';
        } catch {
            box.hidden = true;
            open.disabled = false;
            info.textContent = 'Map unavailable. Use GPS or type coordinates.';
        }
    };
})();