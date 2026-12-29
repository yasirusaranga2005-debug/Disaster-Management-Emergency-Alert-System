(() => {
    'use strict';
    const root = document.getElementById('rf');
    if (!root) return;
    // Keep access to controls while a filtered-out planner is detached from the detail view.
    const planFields = new Map([...root.querySelectorAll('#rf-planner [id]')].map(n=>[n.id,n]));
    const el = name => planFields.get('rf-'+name) || document.getElementById('rf-' + name);
    const list = el('list'), district = el('district'), kind = el('kind'), search = el('search');
    const detail = el('detail'), canvas = el('map'), pick = el('pick'), open = el('open');
    const lat = el('lat'), lng = el('lng'), status = el('point'), sync = el('sync');
    const node = (tag, text, cls) => {
        const n = document.createElement(tag);
        if (text) n.textContent = text;
        if (cls) n.className = cls;
        return n;
    };
    let items = JSON.parse(root.dataset.items), zones = JSON.parse(root.dataset.zones);
    let exact = root.dataset.exact === 'yes', signature = JSON.stringify([items,zones,exact]);
    let rows = [], origin = null;
    delete root.dataset.items;
    delete root.dataset.zones;
    const selector = el('zone'), outside = el('only');
    let focusRef = new URL(location.href).searchParams.get('focus') || '';
    const focused = () => zones.find(z => z.reference === focusRef);
    const affected = r => r.affected.length > 0;
    const point = () => {
        const z = focused();
        return origin || (z && !stale ? [z.lat,z.lng] : null);
    };
    const zoneName = z => z.category+' in '+z.district;
    const incidentURL = ref => {
        const url = new URL(root.dataset.mapUrl,location.href);
        url.searchParams.set('focus',ref);
        return url.href;
    };
    function areaOptions() {
        const z = focused();
        selector.replaceChildren(new Option('All open areas',''));
        if (focusRef && !z) selector.add(new Option('Selected area unavailable',focusRef));
        zones.forEach(area => selector.add(new Option(zoneName(area)+' · '+area.reference.slice(-7),area.reference)));
        selector.value = focusRef;
        el('area').hidden = !zones.length && !focusRef;
        selector.disabled = !zones.length && !focusRef;
        el('zone-count').textContent = zones.length+' open '+(zones.length===1?'area':'areas');
        const info = el('area-info');
        info.replaceChildren();
        if (z) {
            const url = node('a',z.reference+' →');
            url.href = incidentURL(z.reference);
            info.append(node('span',z.status+' · '+z.radius.toLocaleString('en-GB')+' m radius'),url);
        } else if (focusRef) {
            info.append(node('strong','This area has closed or is unavailable. Showing the current directory.'));
        } else {
            info.textContent = 'Choose an incident to measure from its displayed centre.';
        }
        if (!zones.length) outside.checked = false;
    }
    function areaCounts(candidates) {
        const count = candidates.filter(affected).length;
        const z = focused();
        el('breakdown').textContent = stale ? 'Area checks paused' :
            candidates.length-count+' outside · '+count+' inside';
        outside.disabled = stale || !zones.length;
        for (const name of ['shelter','hospital']) el(name).disabled = stale || !zones.length;
        el('source').textContent = stale ? 'Last known areas only. Reconnect to check again.' :
            origin ? 'Distances from your chosen point · straight lines only.' :
            z ? 'Straight-line distances from the displayed area centre. Choose your own point below.' :
            'Choose an incident or a starting point for nearby results.';
        el('caution').textContent = stale ? 'Area filters and route display are paused.' :
            'All open areas are checked, including overlaps. Outside does not confirm safety or availability.';
        el('zone-key').textContent = 'Red circles · affected areas. Red pins · facilities inside. '+
            (exact ? 'Confirmed centres shown.' : 'Approximate centres. Facility checks use confirmed coordinates. Previews include an 80 m margin around displayed areas.');
        el('zone-key').hidden = !map || !zones.length;
    }
    function nearby(type) {
        if (stale || !zones.length) return;
        if (!point()) {
            el('place').open = true;
            lat.focus();
            status.textContent = 'Choose a point first, then select Nearest '+type.toLowerCase()+'.';
            return;
        }
        setPicking(false);
        // A shortcut is an explicit new type search. Preserve the chosen district.
        kind.value = type;
        search.value = '';
        outside.checked = true;
        selected = null;
        route = false;
        render();
        status.textContent = !rows.length ?
            'No '+type.toLowerCase()+' outside all mapped areas'+(district.value?' in '+district.value:'')+'. Try a wider search.' :
            'Nearest '+type.toLowerCase()+' outside mapped areas · '+rows[0].name+' · '+distance(rows[0].metres)+
            (origin?' from your point.':' from the displayed centre.');
        if (mobile()) status.scrollIntoView({block:'center'});
    }
    el('shelter').onclick = () => nearby('Shelter');
    el('hospital').onclick = () => nearby('Hospital');
    selector.onchange = () => {
        focusRef = selector.value;
        const url = new URL(location.href);
        if (focusRef) url.searchParams.set('focus',focusRef); else url.searchParams.delete('focus');
        history.replaceState(null,'',url);
        selected = null;
        route = false;
        status.textContent = '';
        areaOptions();
        render();
    };
    function areaDetail(r) {
        if (!zones.length && !stale) return;
        if (stale) {
            detail.append(node('p','Area check unavailable. The map shows the last update.','rf-warn'));
            return;
        }
        if (!affected(r)) {
            detail.append(node('p','Outside current mapped areas. Availability is unconfirmed.','rf-outside'));
            return;
        }
        const panel = node('div',null,'rf-alert');
        panel.append(node('strong','Inside '+r.affected.length+' affected '+(r.affected.length===1?'area':'areas')));
        for (const ref of r.affected) {
            const z = zones.find(zone => zone.reference === ref);
            if (!z) continue;
            const link = node('a',zoneName(z)+' · '+z.reference+' →');
            link.href = incidentURL(ref);
            panel.append(link);
        }
        detail.append(panel);
    }
    function drawAreas(bounds, single, all) {
        const targeted = !!focused();
        for (const z of zones) {
            const isFocus = z.reference === focusRef;
            const circle = L.circle([z.lat,z.lng],{
                radius:z.radius, color:stale?'#687784':isFocus?'#ab3525':'#b65136',
                fillColor:'#e16741', fillOpacity:stale ? 0.04 : isFocus ? 0.18 : 0.08, weight:isFocus?3:2,
                dashArray:isFocus?null:'6 5', interactive:false
            }).addTo(layers);
            if (!single && (isFocus || all || !targeted || !rows.length)) bounds.extend(circle.getBounds());
        }
    }
    let selected = null, route = false, picking = false, map, layers, tiles, observer;
    let busy = false, ended = false, stale = false, loading = false, timer, styled = false;
    const mobile = () => matchMedia('(max-width:950px)').matches;
    const stage = () => { if (mobile()) el('stage').scrollIntoView({block:'start'}); };
    const radians = value => value * Math.PI / 180;
    function metres(item,from) {
        const [a,b] = from;
        const h = Math.sin(radians(item.lat-a)/2)**2 + Math.cos(radians(a))*Math.cos(radians(item.lat))
            * Math.sin(radians(item.lng-b)/2)**2;
        return 12742017.6 * Math.asin(Math.sqrt(Math.min(1,Math.max(0,h))));
    }
    const distance = m => m < 1000 ? Math.round(m)+' m' : (m/1000).toFixed(2)+' km';
    function districts() {
        const old = district.value;
        const values = new Set(items.map(r => r.district));
        if (old) values.add(old);
        district.replaceChildren(new Option('All districts',''));
        [...values].sort().forEach(v => district.add(new Option(v,v)));
        district.value = old;
    }
    function badge(type) {
        const b = node('span',type,'rf-type');
        b.dataset.kind = type;
        return b;
    }
    // Calculated lines are disposable. Only an administrator's published
    // exercise can appear under Evacuation route.
    const planner = el('planner'), gate = el('gate'), mode = el('mode'), run = el('run');
    const legend = el('legend'), basicLegend = legend.textContent;
    let revision = planner?.dataset.revision, preview, pending, expiry;
    const messages = {
        changed:'The directory changed. Review the current destination and try again.',
        start:'This start is in or near an affected area. No route can be suggested.',
        destination:'This destination is on hold or in the area boundary margin.',
        range:'Choose a point within Sri Lanka and within 50 km of the destination.',
        unsupported:'This destination is unavailable on the requested network.',
        blocked:'No candidate avoids all mapped areas and their boundary margins.',
        'no-road':'No matching road path. The road may be more than 75 m from an endpoint.',
        unavailable:'Local road service unavailable. Check the server before trying again.',
        disabled:'This network is disabled. Reload to check the current options.',
        invalid:'Check the starting point and try again.'
    };
    function resetPreview() {
        if (!planner) return;
        clearTimeout(expiry);
        pending?.abort();
        pending = preview = null;
        el('result').hidden = true;
        el('plan-state').textContent = '';
        el('consent').checked = false;
        run.textContent = 'Calculate preview';
        legend.textContent = basicLegend;
        delete legend.dataset.preview;
    }
    function configurePlan() {
        if (!planner || planner.hidden) return;
        const drill = mode.value === 'drill';
        el('gate-wrap').hidden = !drill;
        el('consent-wrap').hidden = drill || !origin;
        el('from').hidden = drill;
        el('from').textContent = origin ? 'From your selected point · '+origin.map(n=>n.toFixed(5)).join(', ') :
            'Choose a point under Find nearest first.';
        el('plan-copy').textContent = drill ?
            'Matara drill · fictional links from a training gate. Your personal starting point is not used.' :
            'Driving preview from your selected point. Local OSRM uses a road map without live conditions.';
        run.disabled = !!pending || stale || (!drill && (!origin || !el('consent').checked));
    }
    function offerPlan(r) {
        if (!planner || stale || !['Hospital','Shelter'].includes(r.kind)) return;
        if (r.held || affected(r)) {
            detail.append(node('small','Route preview unavailable for this destination while the area warning is active.'));
            return;
        }
        const drill = planner.dataset.drill==='yes' &&
            ((r.key==='DEMO-MATARA-SHELTER' && r.lat===5.957 && r.lng===80.543) ||
             (r.key==='DEMO-MATARA-MEDICAL' && r.lat===5.963 && r.lng===80.548));
        const road = planner.dataset.road==='yes';
        const previous = mode.value;
        mode.replaceChildren();
        if (drill) mode.add(new Option('Matara drill','drill'));
        if (road) mode.add(new Option('Local roads','road'));
        if (!mode.length) return;
        if (road && previous==='road') mode.value = 'road';
        el('mode-wrap').hidden = mode.length < 2;
        planner.hidden = false;
        detail.append(planner);
        configurePlan();
    }
    function dropPlan(text='') {
        if (!planner) return;
        const visible = !!preview;
        resetPreview();
        configurePlan();
        el('plan-state').textContent = text;
        if (visible && map && !ended) paint(false,true);
    }
    async function calculate() {
        if (run.disabled || pending || ended || stale || document.hidden || planner.hidden) return;
        const r = rows.find(o=>o.key===selected);
        if (!r || affected(r) || r.held || !revision) return;
        const drill = mode.value === 'drill';
        if (!drill && (!origin || !el('consent').checked)) return;
        const data = {key:r.key,mode:mode.value,revision,...(drill ? {gate:gate.value} :
            {lat:origin[0].toFixed(6),lng:origin[1].toFixed(6),consent:true})};
        const from = drill ? gate.selectedOptions[0].textContent : 'Chosen point';
        dropPlan();
        setPicking(false);
        if (route) {
            route = false;
            const btn = el('route');
            if (btn) {btn.textContent='Show route'; btn.setAttribute('aria-pressed','false');}
            if (map) paint(false,true);
        }
        const call = pending = new AbortController();
        const timeout = setTimeout(()=>call.abort(),7500);
        run.disabled = true;
        run.textContent = 'Checking areas…';
        try {
            const res = await fetch(planner.dataset.url,{
                method:'POST', body:JSON.stringify(data), cache:'no-store', mode:'same-origin',
                headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':planner.dataset.token},
                credentials:'same-origin',redirect:'error',signal:call.signal
            });
            const body = await res.json().catch(()=>null);
            if (pending!==call || ended || stale || document.hidden || navigator.onLine===false) return;
            if ([401,419].includes(res.status) || (res.status===403 && body?.reason!=='disabled')) return expire();
            if (!res.ok) {
                el('plan-state').textContent = res.status===429 ? 'Too many previews. Wait a minute and retry.' :
                    messages[body?.reason] || 'Preview unavailable. Try again.';
                if (body?.reason==='changed') check();
                return;
            }
            if (call.signal.aborted || body?.key!==selected || body.mode!==mode.value || body.revision!==revision ||
                !Number.isInteger(body.metres) || body.metres<1 || !Array.isArray(body.points) ||
                body.points.length<2 || body.points.length>4096 || body.points.some(p=>!Array.isArray(p) ||
                p.length!==2 || !p.every(Number.isFinite)) ||
                (!drill && (!Array.isArray(body.gaps) || body.gaps.length!==2 || !body.gaps.every(Number.isInteger)))) throw new Error();
            preview = body;
            el('length').textContent = distance(body.metres)+(drill?' · Drill network':' · Driving');
            el('endpoints').textContent = from+' → '+r.name;
            el('gaps').textContent = drill ? 'Fictional training links. They may cross buildings or water on the base map.' :
                'Unrouted gaps to the road · start '+body.gaps[0]+' m · end '+body.gaps[1]+' m. Gaps are excluded from the distance.';
            el('result').hidden = false;
            el('view').textContent = map ? 'Fit preview' : 'Show on map';
            legend.dataset.preview = 'true';
            legend.textContent = drill ? 'Solid blue · Fictional drill links only. White dot · Training gate.' :
                'Solid blue · Unapproved driving preview. White dots · Road endpoints.';
            if (map) paint(true,true);
            expiry = setTimeout(()=>dropPlan('Preview expired. Calculate again to check current areas.'),120000);
        } catch {
            if (pending===call) dropPlan('No preview received. Check the connection and try again.');
        } finally {
            clearTimeout(timeout);
            if (pending===call) {
                pending=null;
                run.textContent='Calculate preview';
                configurePlan();
            }
        }
    }
    function paintPreview(bounds) {
        if (!preview || stale) return;
        const path = preview.points;
        for (const [color,weight] of [['white',8],['#165fc7',5]]) {
            L.polyline(path,{color,weight,smoothFactor:0,interactive:false}).addTo(layers);
        }
        const dot = p=>L.circleMarker(p,{color:'#154fa5',radius:6,weight:3,fillColor:'#fff',fillOpacity:1}).addTo(layers);
        dot(path[0]).bindTooltip(preview.mode==='drill'?'Training gate':'Road start');
        if (preview.mode==='road') dot(path[path.length-1]).bindTooltip('Road end');
        path.forEach(p=>bounds.extend(p));
        if (preview.mode==='road' && origin) bounds.extend(origin);
    }
    if (planner) {
        mode.onchange = gate.onchange = ()=>dropPlan();
        el('consent').onchange = configurePlan;
        el('dismiss').onclick = ()=>dropPlan();
        run.onclick = calculate;
        el('view').onclick = async()=>{
            const current = preview;
            if (!current || !await loadMap() || current!==preview) return;
            paint(true,true);
            el('view').textContent='Fit preview';
            el('stage').scrollIntoView({block:'start'});
        };
        lat.addEventListener('input',()=>dropPlan());
        lng.addEventListener('input',()=>dropPlan());
        document.addEventListener('visibilitychange',()=>{ if(document.hidden) dropPlan(); });
        window.addEventListener('pagehide',()=>dropPlan());
    }

    function render(fit = true) {
        const query = search.value.trim().toLowerCase();
        const focus = document.activeElement?.dataset?.key, scroll = list.scrollTop;
        const from = point();
        const candidates = items.filter(r => (!district.value || r.district === district.value)
            && (!kind.value || r.kind === kind.value || r.service === kind.value)
            && [r.name,r.district,r.kind,r.info,r.service||''].some(s => s.toLowerCase().includes(query)))
            .map(r => ({...r, metres:from ? metres(r, from) : null}));
        areaCounts(candidates);
        rows = candidates.filter(r => stale || !outside.checked || !affected(r));
        if (from || zones.length) rows.sort((a,b) => (!stale && (Number(affected(a))-Number(affected(b))))
            || (from && a.metres-b.metres) || a.name.localeCompare(b.name));
        if (!rows.some(r => r.key === selected)) {
            selected = rows[0]?.key || null;
            route = false;
            fit = true;
        }
        el('count').textContent = rows.length;
        el('sort').textContent = zones.length && !stale && !outside.checked ? (from ? 'Outside first · distance' : 'Outside first · A–Z') : from ? 'Nearest first' : 'A–Z';
        el('summary').textContent = origin ? 'Change or clear your starting point' : 'Find nearest · choose a starting point';
        list.replaceChildren();
        rows.forEach((r,i) => {
            const btn = node('button'), line = node('span',null,'rf-row');
            btn.type = 'button';
            btn.dataset.key = r.key;
            line.append(badge(r.service || r.kind),node('span',from ? distance(r.metres) : r.district,'rf-distance'));
            btn.append(line,node('b',(i+1)+' · '+r.name),
                node('small',r.district+' · '+(stale ? 'Check connection' : r.held ? 'Route withheld' : r.route ? 'Route approved for display' : 'No approved route')));
            if (zones.length) {
                const risk = affected(r);
                btn.append(node('small',stale ? 'Area check paused' :
                    risk ? 'Inside affected area'+(r.affected.length>1 ? 's ('+r.affected.length+')' : '') :
                    'Outside mapped areas', !stale && risk ? 'rf-risk' : 'rf-outside'));
            }
            btn.onclick = () => choose(r.key,false);
            list.append(btn);
            if (focus === r.key) btn.focus({preventScroll:true});
        });
        if (!rows.length) list.append(node('p',candidates.length && outside.checked ? 'No results outside the mapped areas. Clear filters to see all destinations.' : items.length ? 'No match. Try clearing filters.' : 'No active resources.','rf-pad'));
        list.scrollTop = fit ? 0 : scroll;
        show(fit, false);
    }
    function choose(key,fromPin) {
        selected = key;
        route = false;
        show(true,true);
        if (!fromPin) stage();
    }
    function show(fit, single) {
        const index = rows.findIndex(r => r.key === selected);
        const r = rows[index];
        list.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed',String(b.dataset.key === selected)));
        if (single && r) {
            const button = list.children[index];
            const top = button.getBoundingClientRect().top-list.getBoundingClientRect().top;
            if (top<0 || top+button.offsetHeight>list.clientHeight) list.scrollTop += top;
        }
        resetPreview();
        if (planner) planner.hidden = true;
        detail.replaceChildren();
        if (!r || !r.route || stale) route = false;
        if (!r) {
            detail.append(node('p','No destination selected.'));
        } else {
            const title = node('div',null,'rf-row');
            title.append(node('h2',(index+1)+' · '+r.name),badge(r.service || r.kind));
            detail.append(title,node('p',r.district+' · '+r.info));
            if (r.metres !== null) detail.append(node('b',distance(r.metres)+(origin?' from your point':' from the displayed centre')+' · straight line'));
            areaDetail(r);
            offerPlan(r);
            const area = node('div',null,'rf-route');
            area.append(node('h3','Evacuation route'));
            if (stale) area.append(node('p','Route display paused until the directory reconnects.'));
            else if (r.held) area.append(node('p','Route withheld. The destination or route may overlap an affected area.','rf-risk'));
            else if (!r.route) area.append(node('p','No approved evacuation route for this destination.'));
            else {
                area.append(node('p',r.route.name+' → '+r.name),node('small','Approved for display in DMEAS. This route starts at a fixed point. Confirm access with local authorities.'));
                const btn = node('button',route ? 'Hide route' : 'Show route');
                btn.id = 'rf-route';
                btn.setAttribute('aria-pressed',String(route));
                btn.onclick = async () => {
                    if (route) route = false;
                    else {
                        dropPlan();
                        const request = signature;
                        if (!await loadMap() || stale || selected !== r.key || request !== signature || preview || pending) return;
                        route = true;
                    }
                    show(true,true);
                    stage();
                };
                area.append(btn);
            }
            detail.append(area,node('small','Last review · '+r.reviewed+' (Sri Lanka)'));
        }
        if (map) paint(fit,single);
    }
    function paint(fit,single,all=false) {
        layers.clearLayers();
        const bounds = L.latLngBounds([]), groups = new Map();
        const chosen = rows.find(r => r.key === selected);
        drawAreas(bounds,single,all);
        const z = focused();
        const local = !all && !single && z && !origin && !stale;
        if (origin) {
            L.circleMarker(origin,{radius:11,color:'#6a4915',weight:2,fillColor:'#ffc444',fillOpacity:1})
                .bindTooltip('Your chosen point').addTo(layers);
            if (!single) bounds.extend(origin);
        }
        rows.forEach((r,i) => {
            const point = [r.lat,r.lng], key = point.join(',');
            if (!groups.has(key)) groups.set(key,[]);
            groups.get(key).push({r,i});
            if (r.key === selected || (!single && (!local || r.metres <= Math.max(10000, z.radius * 2)))) bounds.extend(point);
        });
        for (const group of groups.values()) {
            const n = group.findIndex(e => e.r.key === selected);
            const {r,i} = group[Math.max(0,n)];
            const icon = L.divIcon({className:'rf-pin'+(!stale && affected(r)?' rf-danger':'')+(n>=0 ? ' rf-chosen' : ''),html:String(i+1),iconSize:[32,32]});
            const label = r.name+(stale?' · Area check paused':affected(r)?' · Inside affected area':'')+(group.length>1 ? ' · click to cycle' : '');
            const m = L.marker([r.lat,r.lng],{icon,title:label,zIndexOffset:n>=0 ? 1000 : 0})
                .bindTooltip(node('span',label)).addTo(layers);
            m.getElement().setAttribute('aria-label',label);
            m.on('click',() => choose(group[(n+1)%group.length].r.key,true));
        }
        if (route && !stale && chosen?.route) {
            const path = chosen.route.points;
            L.polyline(path,{color:'#742c83',weight:5,smoothFactor:0,dashArray:'9 7',interactive:false}).addTo(layers);
            L.circleMarker(path[0],{color:'#742c83',radius:4,fillOpacity:1}).bindTooltip('Saved route start').addTo(layers);
            path.forEach(p => bounds.extend(p));
        }
        paintPreview(bounds);
        if (fit && bounds.isValid()) map.fitBounds(bounds,{padding:[32,32],maxZoom:16,animate:false});
        else if (fit) map.setView([7.7,80.7],7);
    }
    const asset = (ext,integrity) => new Promise((resolve,reject) => {
        const file = node(ext==='js'?'script':'link');
        const url = 'https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.'+ext;
        file.integrity=integrity;
        file.crossOrigin='anonymous';
        if (ext==='js') file.src=url;
        else { file.rel='stylesheet'; file.href=url; }
        const t=setTimeout(() => file.onerror(),12000);
        file.onload=()=>{clearTimeout(t); resolve();};
        file.onerror=()=>{clearTimeout(t);file.remove();reject(new Error());};
        document.head.append(file);
    });
    async function loadMap() {
        if (map) return true;
        if (ended || loading) return false;
        loading = open.disabled = true;
        open.textContent='Loading map…';
        try {
            if (!styled) {
                await asset('css','sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=');
                styled=true;
            }
            if (!window.L) await asset('js','sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=');
            if (ended) return false;
            canvas.hidden=false;
            map=L.map(canvas,{scrollWheelZoom:false,minZoom:2,maxZoom:19,zoomAnimation:false}).setView([7.7,80.7],7);
            layers=L.layerGroup().addTo(map);
            paint(true,false);
            tiles=L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{
                noWrap:true,maxZoom:19,attribution:'&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>'
            }).on('tileerror',()=>el('tiles').hidden=false).addTo(map);
            map.on('click',e=>{
                if (!picking) return;
                lat.value=e.latlng.lat.toFixed(6);
                lng.value=e.latlng.wrap().lng.toFixed(6);
                nearest();
            });
            el('intro').hidden=true;
            el('legend').hidden=el('fit').hidden=false;
            el('zone-key').hidden=!zones.length;
            if ('ResizeObserver' in window) {
                observer=new ResizeObserver(()=>map?.invalidateSize());
                observer.observe(canvas);
            }
            return true;
        } catch {
            observer?.disconnect();
            map?.remove();
            map=null;
            canvas.hidden=true;
            open.textContent='Retry map';
            status.textContent='Map unavailable. Use the list or type coordinates.';
            return false;
        } finally { loading=open.disabled=false; }
    }
    function setPicking(value) {
        if (value) dropPlan();
        picking=value;
        pick.setAttribute('aria-pressed',String(value));
        pick.textContent=value?'Cancel pick':'Pick on map';
        canvas.style.cursor=value?'crosshair':'';
        status.textContent=value?'Tap an empty point on the map to sort by distance.':'';
    }
    function nearest() {
        setPicking(false);
        if (!lat.reportValidity() || !lng.reportValidity()) return;
        origin=[Number(lat.value),Number(lng.value)];
        selected=null;
        route=false;
        render();
        status.textContent=zones.length && !stale ? 'Outside mapped areas first · straight-line distances only.' : 'Nearest first · straight-line distances only.';
    }
    el('nearest').onclick=nearest;
    if (el('demo')) el('demo').onclick=()=>{lat.value='5.955000';lng.value='80.540000';nearest();};
    pick.onclick=async()=>{
        if (picking) return setPicking(false);
        if (await loadMap()) { setPicking(true); stage(); }
    };
    el('remove').onclick=()=>{
        setPicking(false);
        lat.value=lng.value='';
        origin=null;
        route=false;
        render();
    };
    open.onclick=async()=>{ if (await loadMap()) stage(); };
    el('fit').onclick=()=>paint(true,false,true);
    el('retry').onclick=()=>{el('tiles').hidden=true;tiles.redraw();};
    search.oninput=district.onchange=kind.onchange=outside.onchange=()=>{
        status.textContent='';selected=null;route=false;render();
    };
    el('clear').onclick=()=>{search.value=district.value=kind.value='';outside.checked=false;status.textContent='';selected=null;route=false;render();};
    function warning(text) {
        el('warning').hidden=false;
        el('warning').textContent=text;
        sync.textContent='Updates paused';
    }
    function expire() {
        ended=true;
        resetPreview();
        clearInterval(timer);
        observer?.disconnect();
        map?.remove();
        items=rows=[];
        origin=null;
        el('body').remove();
        warning('Access changed. Sign in again to reload resources.');
    }
    function pause() {
        if (ended) return;
        stale=true;
        status.textContent='';
        route=false;
        warning('Live updates unavailable. Saved results may be out of date. Retrying automatically.');
        render(false);
    }
    async function check() {
        if (busy || ended || document.hidden) return;
        busy=true;
        const controller=new AbortController();
        const t=setTimeout(()=>controller.abort(),10000);
        try {
            const res=await fetch(root.dataset.feed,{headers:{Accept:'application/json'},cache:'no-store',
                credentials:'same-origin',signal:controller.signal});
            if (res.redirected || [401,403,419].includes(res.status)) return expire();
            if (!res.ok) throw new Error();
            const next=await res.json();
            if (!Array.isArray(next.items) || typeof next.admin!=='boolean' || !Array.isArray(next.zones)
                || typeof next.exact!=='boolean' || next.items.some(r=>!Array.isArray(r.affected) || typeof r.held!=='boolean')) throw new Error();
            if (navigator.onLine===false) return pause();
            if (next.admin !== (root.dataset.admin==='yes')) return expire();
            const sig=JSON.stringify([next.items,next.zones,next.exact]);
            if (planner && !/^[a-f0-9]{64}$/.test(next.routeRevision)) throw new Error();
            if (sig!==signature || stale || (planner && revision!==next.routeRevision)) {
                const hadPlan = !!preview || !!pending;
                revision=next.routeRevision;
                const prev=items.find(r=>r.key===selected);
                const newer=next.items.find(r=>r.key===selected);
                const changed=JSON.stringify(prev)!==JSON.stringify(newer);
                const zoneChange=JSON.stringify(zones)!==JSON.stringify(next.zones);
                zones=next.zones;
                exact=next.exact;
                status.textContent='';
                if (zoneChange) route=false;
                if (changed) route=false;
                items=next.items;
                signature=sig;
                stale=false;
                districts();
                areaOptions();
                render(changed || zoneChange);
                if (hadPlan) {
                    const note='Preview cleared after a directory or area update. Check the destination again.';
                    if (planner && !planner.hidden) el('plan-state').textContent=note;
                    status.textContent=note;
                }
                if (changed && prev) status.textContent='Directory changed. Review the selected destination.';
            }
            el('warning').hidden=true;
            sync.textContent='Checked '+new Date().toLocaleTimeString('en-GB',{timeZone:'Asia/Colombo'})+' · Every 5 seconds';
        } catch { pause(); } finally {clearTimeout(t);busy=false;}
    }
    document.addEventListener('visibilitychange',check);
    window.addEventListener('offline',pause);
    window.addEventListener('dmeas:areas', () => check());
    window.addEventListener('online',check);
    window.addEventListener('pageshow',event=>{if(event.persisted) check();});
    sync.hidden=el('body').hidden=false;
    districts();
    areaOptions();
    render();
    el('basic').remove();
    timer=setInterval(check,5000);
    check();
})();
