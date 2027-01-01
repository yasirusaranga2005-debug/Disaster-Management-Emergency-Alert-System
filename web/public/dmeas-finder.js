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
    // Local SVG geometry only. Resource names never enter an HTML string.
    const symbols = {
        'Hospital':['#1466ab','M6 21V3h12v18M3 21h18M12 6v6M9 9h6M10 21v-5h4v5'],
        'Medical centre':['#a5236a','M12 21C1 14 1 9 3 6Q7 1 12 7Q17 1 21 6C23 9 23 14 12 21ZM4 12h5l2-3 2 6 2-3h5'],
        'Shelter':['#087466','M2 11L12 3l10 8M5 10v11h14V10M10 21v-7h4v7'],
        'Police':['#3f4897','M12 2l8 3v6q0 7-8 11-8-4-8-11V5zM8 11l3 3 5-6'],
        'Fire & rescue':['#b44a09','M12 22C4 22 2 14 7 8l1 4q6-5 4-10c9 6 12 18 0 20ZM12 22q-5-3 1-9 5 7-1 9Z'],
        'Supplies':['#8f6111','M3 7l9-4 9 4v10l-9 5-9-5zM3 7l9 5 9-5M12 12v10M7 5l9 5'],
        'Response unit':['#275976','M2 17V6h12v11h-4M14 9h5l3 5v3h-2M2 17h2M8 9v5M5.5 11.5h5M9 18a2.3 2.3 0 1 0-4.6 0 2.3 2.3 0 1 0 4.6 0M20 18a2.3 2.3 0 1 0-4.6 0 2.3 2.3 0 1 0 4.6 0'],
        'Start':['#13447c','M16 8a4 4 0 1 1-8 0 4 4 0 1 1 8 0M4 20q0-6 8-6t8 6Z']
    };
    symbols['Specialist care']=['#884293',symbols['Medical centre'][1]];
    symbols['Ambulance station']=symbols['Response unit'];
    function iconNode(type,risk=false) {
        const [colour,path]=symbols[type] || symbols['Response unit'];
        const icon=node('span',null,'am-icon');
        icon.style.backgroundColor=risk?'#ac2227':colour;
        icon.setAttribute('aria-hidden','true');
        const ns='http://www.w3.org/2000/svg';
        const svg=document.createElementNS(ns,'svg'), mark=document.createElementNS(ns,'path');
        svg.setAttribute('viewBox','0 0 24 24');
        mark.setAttribute('d',path);
        svg.append(mark); icon.append(svg);
        return icon;
    }
    const range=el('radius'), limit=()=>Number(range.value)*1000;
    const includeRefs=el('references');
    function legendIcons() {
        const key=el('symbols');
        key.replaceChildren();
        const shown=new Set(rows.map(r=>r.service||r.kind));
        if(origin) shown.add('Start');
        for(const t of Object.keys(symbols)) {
            if(!shown.has(t))continue;
            const label=node('span',t);
            label.prepend(iconNode(t)); key.append(label);
        }
        key.hidden=!key.childElementCount;
    }
    let page=0;
    const batchSize=40;
    function changePage(delta) {
        page+=delta; selected=null; route=false; render(true);
    }
    el('back').onclick=()=>changePage(-1);
    el('next').onclick=()=>changePage(1);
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
            const url = node('a','View incident →');
            url.href = incidentURL(z.reference);
            info.append(node('span',z.status+' · '+z.radius.toLocaleString('en-GB')+' m radius'),url);
        } else if (focusRef) {
            info.append(node('strong','This area has closed or is unavailable. Choose a new starting point.'));
        } else {
            info.textContent = 'All open areas are checked.';
        }
        if (!zones.length) outside.checked = false;
    }
    function areaCounts(candidates) {
        const count = candidates.filter(affected).length;
        el('breakdown').textContent = stale ? 'Area checks paused' : zones.length ?
            (candidates.length-count)+' outside · '+count+' inside' : 'No mapped areas';
        outside.disabled = stale || !zones.length;
        outside.parentElement.hidden=!zones.length;
        for (const [id,type] of [['hospital','Hospital'],['shelter','Shelter'],['all','']]) {
            el(id).setAttribute('aria-pressed',String(kind.value===type));
        }
        el('source').textContent=origin ? 'Straight line from '+sourceLabel()+
            (source==='device' && accuracy!==null ? ' · accuracy about '+distance(accuracy) : '') :
            point() ? 'Straight line from the incident centre. Tap “Use my location” for your distance.' :
                'Use your location or pick a point to compare distances.';
        el('caution').textContent=stale?'Area checks and routes are paused.':
            'Outside a mapped area does not guarantee safety or availability.';
        const activeFilters=[search.value.trim(),district.value,kind.value].filter(Boolean);
        el('applied').textContent=activeFilters.length?' · '+activeFilters.join(' / '):'';
        el('zone-key').textContent = 'Red circles · affected areas. Red pins · facilities inside. '+
            (exact ? 'Confirmed centres shown.' : 'Approximate centres. Facility checks use confirmed coordinates. Previews include an 80 m margin around displayed areas.');
        el('zone-key').hidden = !map || !zones.length;
    }
    function nearby(type) {
        if(ended) return;
        kind.value=type;
        search.value='';
        if(type) {
            district.value='';
            outside.checked=zones.length>0;
        }
        filtersChanged();
        if(!point()) {
            status.textContent='Choose your starting point above for distances. You can still browse the list.';
            if(!waiting) locate.focus({preventScroll:true});
        } else if (origin && mobile()) el('result-bar').scrollIntoView({block:'start'});
    }
    el('shelter').onclick=()=>nearby('Shelter');
    el('hospital').onclick=()=>nearby('Hospital');
    el('all').onclick=()=>nearby('');
    selector.onchange = () => {
        setPicking(false);
        focusRef = selector.value;
        page=0; range.value='10'; includeRefs.checked=false;
        outside.checked=!!focusRef;
        const url = new URL(location.href);
        setServiceParam(url);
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
            if (!single && !origin && (isFocus || (!targeted && !rows.length))) bounds.extend(circle.getBounds());
        }
    }
    let selected = null, route = false, picking = false, map, layers, tiles, observer;
    let busy = false, ended = false, stale = false, loading = false, timer;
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
    let revision = root.dataset.snapshot, preview, pending, expiry;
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
        el('from').textContent = origin ? 'Start · '+sourceLabel()+(source==='device'&&accuracy!==null?' (±'+distance(accuracy)+')':'') :
            'Set your start in step 1 with “Use my location” or “Pick on map”.';
        el('plan-copy').textContent = drill ?
            'Matara drill · fictional links from a training gate. Your personal starting point is not used.' :
            'Check a possible driving route. Road conditions are not live.';
        run.disabled = !!pending || stale || (!drill && (!origin || !el('consent').checked));
    }
    function offerPlan(r) {
        if (r.referenceOnly || !planner || stale || !['Hospital','Shelter'].includes(r.kind)) return;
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
            el('view').textContent = map ? 'Fit preview' : 'Retry map';
            legend.dataset.preview = 'true';
            legend.textContent = drill ? 'Solid blue · Fictional drill links only. White dot · Training gate.' :
                'Solid blue · Unapproved driving preview. White dots · Road endpoints.';
            if (map) { paint(true,true); stage(); }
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
        range.disabled=!from;
        el('basis').textContent=from?'from '+sourceLabel():'Choose a point to measure distance';
        includeRefs.parentElement.hidden=!items.some(r=>r.referenceOnly) || !['','Shelter'].includes(kind.value);
        // Without any usable origin never substitute an arbitrary distant "nearest" site.
        const needPoint=!from && (!!focusRef || (!query && !district.value));
        const candidates = (needPoint?[]:items).filter(r => (!r.referenceOnly || includeRefs.checked)
            && (!district.value || r.district === district.value)
            && (!kind.value || r.kind === kind.value || r.service === kind.value)
            && [r.name,r.district,r.kind,r.info,r.service||''].some(s => s.toLowerCase().includes(query)))
            .map(r => ({...r, metres:from ? metres(r, from) : null}))
            .filter(r=>!from || r.metres<=limit());
        areaCounts(candidates);
        rows = candidates.filter(r => !outside.checked || !affected(r));
        rows.sort((a,b) => (!stale && (Number(affected(a))-Number(affected(b))))
            || (from && a.metres-b.metres) || a.name.localeCompare(b.name));
        const size=rows.length;
        if (selected && !fit) {
            const pos=rows.findIndex(r=>r.key===selected);
            if(pos>=0) page=Math.floor(pos/batchSize);
        }
        page=Math.max(0,Math.min(page,Math.ceil(size/batchSize)-1));
        const first=page*batchSize;
        rows=rows.slice(first,first+batchSize);
        el('pages').hidden=size<=batchSize;
        el('back').disabled=page===0; el('next').disabled=first+batchSize>=size;
        el('showing').textContent=(first+1)+'–'+(first+rows.length)+' of '+size;
        legendIcons();
        if (!rows.some(r => r.key === selected)) {
            selected = rows[0]?.key || null;
            route = false;
            fit = true;
        }
        el('count').textContent = size;
        el('sort').textContent = zones.length && !stale && !outside.checked ? (from ? 'Outside first · distance' : 'Outside first · A–Z') : from ? 'Nearest first' : 'A–Z';
        el('summary').textContent='Enter coordinates';
        updateResult();
        list.replaceChildren();
        rows.forEach((r,i) => {
            const btn = node('button'), line = node('span',null,'rf-row');
            btn.type = 'button';
            btn.dataset.key = r.key;
            const type=badge(r.service || r.kind);
            type.prepend(iconNode(r.service || r.kind,!stale && affected(r)));
            line.append(type,node('span',from ? distance(r.metres) : r.district,'rf-distance'));
            btn.append(line,node('b',(i+1)+' · '+r.name),
                node('small',r.district+' · '+(r.referenceOnly?'Unconfirmed shelter site':stale ? 'Check connection' : r.held ? 'Route withheld' : r.route ? 'Route approved for display' : 'No approved route')));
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
        if (!rows.length) list.append(node('p',el('best').textContent,'rf-pad'));
        list.scrollTop = fit ? 0 : scroll;
        show(fit, false);
    }
    function updateResult() {
        const r=rows.find(item=>item.key===selected);
        el('jump').hidden=!r;
        let note='';
        const label=kind.value?kind.value.toLowerCase():'resource';
        if (!items.length) {
            note='No active resources in the directory.';
        } else if(!r && !point() && (focusRef || (!search.value.trim() && !district.value))) {
            note=focusRef?'Incident centre unavailable. Choose a starting point.':'Use your location or select an incident. Browse by district or name under More filters.';
        } else if(!r && point() && !stale) {
            note='No matching '+label+' within '+range.value+' km'+(outside.checked?' outside mapped areas':'')+'. Try a wider radius or another service.';
        } else if(!r && stale) {
            note='No matching results. Area checks are paused.';
        } else if(!r) {
            note=outside.checked && !stale?'No '+label+' matches outside mapped areas. Try another service or expand More filters.':
                'No matching '+label+'. Try another service or clear filters.';
        } else {
            const nearest=page===0 && point() && !r.referenceOnly && rows[0]===r && !stale && !affected(r);
            note=(r.referenceOnly?'Unconfirmed site · ':nearest?'Closest match · ':'Selected · ')+r.name+(r.metres!==null?' · '+distance(r.metres):' · '+r.district);
            if(stale) note+=' · Area check paused';
            else if (affected(r)) note+=' · Inside affected area';
        }
        el('best').textContent=note;
        el('best').classList.toggle('nf-warn',!r || stale || affected(r));
    }
    function choose(key,fromPin) {
        if (picking && fromPin) return;
        if (picking) setPicking(false);
        selected = key;
        route = false;
        show(true,true);
        updateResult();
        if (mobile()) el('jump').click();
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
            if (r.metres !== null) detail.append(node('b',distance(r.metres)+' from '+sourceLabel()+' · straight line'));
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
            detail.append(area);
            if (r.source) {
                const link=node('a',r.source==='OSM'?'OpenStreetMap · '+r.key+' ↗':'NSDI shelters · '+r.key+' ↗');
                link.target='_blank'; link.rel='noopener noreferrer';
                link.href=r.source==='OSM'?'https://www.openstreetmap.org/'+({N:'node',W:'way',R:'relation'}[r.key[4]])+'/'+r.key.slice(5):
                    'https://www.gisapps.nsdi.gov.lk/server/rest/services/Srilanka/All_Layers/MapServer/45';
                detail.append(link);
            } else detail.append(node('small','Last review · '+r.reviewed+' (Sri Lanka)'));
        }
        if (map) paint(fit,single);
    }
    function paint(fit,single,all=false) {
        layers.clearLayers();
        const bounds = L.latLngBounds([]);
        const chosen = rows.find(r => r.key === selected);
        drawAreas(bounds,single,all);
        const z = focused();
        if (point() && !rows.length) {
            bounds.extend(L.latLng(point()).toBounds(2*limit()));
        }
        const local = !all && !single && z && !origin && !stale;
        if (origin) {
            if(source==='device' && accuracy && accuracy<5000) {
                L.circle(origin,{radius:accuracy,color:'#996618',fillColor:'#ffc444',fillOpacity:.12,weight:1,interactive:false}).addTo(layers);
            }
            if (!single || (!all && !route)) bounds.extend(origin);
        }
        rows.forEach((r,i) => {
            const point = [r.lat,r.lng];
            const inView=origin ? r.metres<=Math.max(3500,(chosen?.metres||0)*1.2) :
                !local || r.metres<=Math.max(10000,z.radius*2);
            if(r.key===selected || (!single && (all || inView))) bounds.extend(point);
        });
        if (route && !stale && chosen?.route) {
            const path = chosen.route.points;
            L.polyline(path,{color:'#742c83',weight:5,smoothFactor:0,dashArray:'9 7',interactive:false}).addTo(layers);
            L.circleMarker(path[0],{color:'#742c83',radius:4,fillOpacity:1}).bindTooltip('Saved route start').addTo(layers);
            path.forEach(p => bounds.extend(p));
        }
        paintPreview(bounds);
        if (fit && bounds.isValid()) map.fitBounds(bounds,{padding:[32,32],maxZoom:origin?15:16,animate:false});
        else if (fit) map.setView([7.7,80.7],7);
        const groups=[];
        // Cluster nearby screen positions, preserving the selected marker and warning class.
        const ordered=rows.map((r,i)=>({r,i})).sort((a,b)=>Number(b.r.key===selected)-Number(a.r.key===selected));
        for (const entry of ordered) {
            const r=entry.r, pt=map.latLngToLayerPoint([r.lat,r.lng]);
            const group=groups.find(g=>Math.abs(pt.x-g.pt.x)<32 && Math.abs(pt.y-g.pt.y)<32);
            if(group) group.members.push(entry);
            else groups.push({pt,members:[entry]});
        }
        if (origin) {
            const pt=map.latLngToLayerPoint(origin);
            // Keep the actual starting coordinate anchored even at a crowded zoom.
            const score=x=>Math.min(999,...groups.map(g=>Math.max(Math.abs(g.pt.x-pt.x-x),Math.abs(g.pt.y-pt.y))));
            const offset=score(0)<37?(score(48)>=score(-48)?48:-48):0;
            if (offset) L.circleMarker(origin,{radius:4,weight:2,color:'#fff',fillColor:'#123f6c',fillOpacity:1,interactive:false}).addTo(layers);
            const cls='am-start'+(offset>0?' am-right':offset<0?' am-left':'');
            L.marker(origin,{icon:L.divIcon({className:cls,html:iconNode('Start'),iconSize:[32,32],iconAnchor:[16-offset,16]}),
                zIndexOffset:700,keyboard:false,interactive:false}).addTo(layers);
        }
        for (const group of groups.map(g=>g.members)) {
            group.sort((a,b)=>a.i-b.i);
            const n = group.findIndex(e => e.r.key === selected);
            const {r,i} = group[Math.max(0,n)];
            const same=group.every(o=>o.r.lat===r.lat && o.r.lng===r.lng);
            const canZoom=group.length>1 && !same && map.getZoom()<map.getMaxZoom();
            const icon = L.divIcon({className:'rf-pin'+(!stale && affected(r)?' rf-danger':'')+(n>=0 ? ' rf-chosen' : ''),html:iconNode(r.service||r.kind,!stale && affected(r)),iconSize:[32,32]});
            const label = (r.service||r.kind)+' · '+r.name+(r.referenceOnly?' · Unconfirmed site':'')+(stale?' · Area check paused':affected(r)?' · Inside affected area':'')+(canZoom ? ' · '+group.length+' places. Zoom in' : group.length>1 ? ' · click to cycle' : '');
            const m = L.marker([r.lat,r.lng],{icon,title:label,zIndexOffset:n>=0 ? 1000 : 0})
                .bindTooltip(node('span',label)).addTo(layers);
            m.getElement().setAttribute('aria-label',label);
            if (group.length>1) {
                const count=node('span',String(group.length),'am-count');
                count.setAttribute('aria-hidden','true');
                m.getElement().append(count);
                if (!stale && group.some(item=>affected(item.r))) {
                    count.classList.add('am-mixed');
                    m.getElement().setAttribute('aria-label', label+' · includes an affected site');
                }
            }
            m.on('click',() => {
                if (picking) return;
                if (canZoom) map.setView([r.lat,r.lng],Math.min(map.getMaxZoom(),map.getZoom()+2),{animate:false});
                else choose(group[(n+1)%group.length].r.key,true);
            });
        }

    }
    async function loadMap() {
        if (map) return true;
        if (ended || loading) return false;
        loading = open.disabled = true;
        open.hidden=true;
        el('map-state').textContent='Loading map…';
        try {
            if (!window.L) throw new Error('Map library missing');
            if (ended) return false;
            canvas.hidden=false;
            map=L.map(canvas,{scrollWheelZoom:false,minZoom:2,maxZoom:19,zoomAnimation:false}).setView([7.7,80.7],7);
            layers=L.layerGroup().addTo(map);
            map.on('zoomend',()=>requestAnimationFrame(()=>{ if(!ended && map) paint(false,false); }));
            paint(true,false);
            tiles=L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{
                noWrap:true,maxZoom:19,referrerPolicy:'origin',attribution:'&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>'
            }).on('tileerror',()=>el('tiles').hidden=false).addTo(map);
            map.on('click',e=>{
                if (!picking) return;
                if(Math.abs(e.latlng.lat)>85) return;
                applyPoint(Number(e.latlng.lat.toFixed(6)),Number(e.latlng.wrap().lng.toFixed(6)),'map');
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
            el('intro').hidden=false;
            el('map-state').textContent='Map unavailable. You can still use your location and browse the list.';
            open.hidden=false;
            open.textContent='Retry map';
            return false;
        } finally { loading=open.disabled=false; }
    }
    // No storage, URL coordinates, alert location or tracking. One request per button press.
    const locate=el('locate'), geo=el('geo');
    let generation=0, waiting=false, source='', accuracy=null, pickedAt='', deadline;
    const sourceLabel=()=>source==='device'?'your location':source==='map'?'map pin':origin?'entered point':'incident centre';
    function geoNote(text='',warn=false) {
        geo.hidden=!text;
        geo.textContent=text;
        geo.classList.toggle('is-error',warn);
    }
    function cancelRequest() {
        ++generation;
        clearTimeout(deadline);
        waiting=false;
        locate.removeAttribute('aria-busy');
        el('locate-label').textContent=source==='device'?'Update location':'Use my location';
        el('remove').hidden=!origin;
    }
    function setPicking(value) {
        if (value) {
            cancelRequest();
            if(!origin || source!=='device') geoNote();
            dropPlan();
        }
        picking=value;
        pick.setAttribute('aria-pressed',String(value));
        pick.textContent=value?'Cancel pick':'Pick on map';
        el('picking').hidden=!value;
        canvas.style.cursor=value?'crosshair':'';
        status.textContent='';
    }
    function applyPoint(x,y,method,precision=null) {
        setPicking(false);
        source=method;
        page=0;
        if(!origin && zones.length) outside.checked=true;
        origin=[x,y];
        accuracy=precision;
        pickedAt=method==='device'?new Date().toLocaleTimeString('en-GB',{timeZone:'Asia/Colombo',hour:'2-digit',minute:'2-digit'}):'';
        cancelRequest();
        geoNote();
        // Device coordinates never populate input fields or alert preferences.
        lat.value=method==='device'?'':x.toFixed(6);
        lng.value=method==='device'?'':y.toFixed(6);
        el('place').open=false;
        route=false;
        selected=null;
        render();
        if (method==='device') {
            const coarse=precision!==null && precision>500;
            geoNote('Location at '+pickedAt+' (Sri Lanka)'+(precision===null?'':' · accuracy about '+distance(precision))+
                (coarse?'. Approximate position. Check the start marker or pick a point.':'.'),coarse);
            if (!coarse && mobile() && kind.value && rows.length && !stale) {
                el('result-bar').scrollIntoView({block:'start'});
            }
        } else if(method==='map' && mobile()) {
            el('result-bar').scrollIntoView({block:'start'});
        }
    }
    function locateOnce() {
        if(ended || document.hidden) return;
        if(waiting) { cancelRequest(); geoNote('Location request cancelled.');return; }
        setPicking(false);
        cancelRequest();
        const id=generation;
        const fail=reason=>{
            if(ended || id!==generation) return;
            cancelRequest();
            geoNote(reason+(origin?' Previous start kept.':'')+' Pick a point on the map or use More filters.',true);
        };
        if (!window.isSecureContext) return fail('Device location needs HTTPS or a local browser on this computer.');
        let geolocation;
        try { geolocation=navigator.geolocation; } catch { return fail('Location is blocked by the browser.'); }
        if (!geolocation) return fail('Location is unavailable in this browser.');
        waiting=true;
        locate.setAttribute('aria-busy','true');
        el('locate-label').textContent='Cancel request';
        el('remove').hidden=true;
        geoNote('Allow location access to check your position once.');
        const late=()=>fail('Location timed out. Try again.');
        deadline=setTimeout(late,22500);
        try {
            geolocation.getCurrentPosition(position=>{
                if(ended || document.hidden || id!==generation) return;
                const {latitude:x,longitude:y,accuracy:a}=position?.coords||{};
                if (![x,y].every(Number.isFinite)||Math.abs(x)>85||Math.abs(y)>180)
                    return fail('No valid position was returned.');
                applyPoint(x,y,'device',Number.isFinite(a)&&a>=0?a:null);
            },e=>{
                if (e?.code===3) return late();
                fail(e?.code===1?'Location blocked. Allow it in site settings to try again.':'Position unavailable. Check device location settings.');
            },{enableHighAccuracy:true,maximumAge:0,timeout:15000});
        } catch { fail('This browser could not access your location.'); }
    }
    function nearest(method='manual') {
        if (!lat.reportValidity()||!lng.reportValidity()) return;
        applyPoint(lat.valueAsNumber,lng.valueAsNumber,method);
    }
    locate.onclick=locateOnce;
    el('nearest').onclick=()=>nearest();
    if(el('demo')) el('demo').onclick=()=>applyPoint(5.955,80.54,'manual');
    pick.onclick=async()=>{
        if (picking) return setPicking(false);
        if (await loadMap()) {
            setPicking(true);
            el('stage').scrollIntoView({block:'start'});
        }
    };
    el('cancel-pick').onclick=()=>setPicking(false);
    el('jump').onclick=()=>{
        detail.focus({preventScroll:true});
        detail.scrollIntoView({block:'start'});
    };
    el('to-list').onclick=()=>el('options').scrollIntoView({block:'start'});
    function clearPoint() {
        setPicking(false);
        page=0; origin=null; source=''; accuracy=null; pickedAt='';
        cancelRequest();
        geoNote();
        lat.value=lng.value='';
        route=false; selected=null;
        render();
    }
    el('remove').onclick=clearPoint;
    window.addEventListener('pagehide',()=>{
        if (ended) return;
        cancelRequest();
        if(origin || picking) clearPoint();
        geoNote();
        lat.value=lng.value='';
    });
    document.addEventListener('visibilitychange',()=>{
        if(document.hidden && waiting && !ended) {
            cancelRequest();
            geoNote('Request cancelled while away. Tap “Use my location” to retry.');
        }
    });
    open.onclick=async()=>{
        if (!window.L) {location.reload();return;}
        if(await loadMap()) stage();
    };
    el('fit').onclick=()=>paint(true,false,true);
    el('retry').onclick=()=>{el('tiles').hidden=true;tiles.redraw();};
    function setServiceParam(url) {
        if (['Hospital','Shelter'].includes(kind.value)) url.searchParams.set('near',kind.value.toLowerCase());
        else url.searchParams.delete('near');
    }
    function filtersChanged() {
        page=0;
        const url=new URL(location.href);
        setServiceParam(url);
        if(url.href!==location.href) history.replaceState(history.state,'',url);
        setPicking(false);
        selected=null;route=false;
        render();
    }
    search.oninput=district.onchange=kind.onchange=outside.onchange=range.onchange=includeRefs.onchange=filtersChanged;
    el('clear').onclick=()=>{
        search.value=district.value=kind.value='';
        range.value='10';includeRefs.checked=false;
        outside.checked=!!point() && !!zones.length;
        filtersChanged();
    };
    function warning(text) {
        el('warning').hidden=false;
        el('warning').textContent=text;
        sync.textContent='Updates paused';
    }
    function expire() {
        ended=true;
        cancelRequest();
        resetPreview();
        lat.value=lng.value='';
        clearInterval(timer);
        observer?.disconnect();
        map?.remove();
        items=rows=[];
        origin=null;
        source='';accuracy=null;zones=[];
        el('body').replaceChildren();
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
            const res=await fetch(root.dataset.feed,{headers:{Accept:'application/json',...(!stale && revision ? {'X-DMEAS-Snapshot':root.dataset.admin+'-'+revision}:{})},cache:'no-store',
                credentials:'same-origin',signal:controller.signal});
            if (res.redirected || [401,403,419].includes(res.status)) return expire();
            if (!res.ok) throw new Error();
            if(res.status===204) {
                if (navigator.onLine===false || stale) return pause();
                sync.textContent='Checked '+new Date().toLocaleTimeString('en-GB',{timeZone:'Asia/Colombo'})+' · Every 5 seconds';
                return;
            }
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
    range.value='10';includeRefs.checked=false;
    districts();
    areaOptions();
    const preset=new URL(location.href).searchParams.get('near');
    if(preset==='hospital' || preset==='shelter') kind.value=preset==='hospital'?'Hospital':'Shelter';
    outside.checked=!!zones.length && (!!focused() || !!kind.value);
    lat.value=lng.value='';
    render();
    el('basic').remove();
    loadMap();
    timer=setInterval(check,5000);
    check();
})();
