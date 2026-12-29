(() => {
    'use strict';
    const root = document.getElementById('rt');
    if (!root) return;
    const el = k => document.getElementById('rt-'+k);
    const officer = root.dataset.role === 'officer';
    const make = (tag,text,cls) => {
        const node = document.createElement(tag);
        node.textContent = text;
        if (cls) node.className = cls;
        return node;
    };
    let jobs=[], current=new URL(location.href).searchParams.get('job'), ended=false, paused=true;
    let serial=0, posting=false, reading=false, loading=false, session=null, lastDraw='';
    let street, layer, resize, streetMode=false, timer, clock;
    const chosen = () => jobs.find(j=>j.id===current);
    const group = () => jobs.filter(j=>j.reference===chosen()?.reference);
    const now = () => performance.now();
    const title = j => j.category+' in '+j.district;
    const distance = d => d<1000 ? Math.round(d)+' m' : (d/1000).toFixed(2)+' km';
    const rad = d => d*Math.PI/180;
    // Great-circle distance and initial bearing, projected around the incident.
    function offset(j) {
        const a=rad(j.lat),b=rad(j.point.lat),x=rad(j.point.lng-j.lng);
        const h=Math.sin((b-a)/2)**2+Math.cos(a)*Math.cos(b)*Math.sin(x/2)**2;
        const d=12742017.6*Math.asin(Math.sqrt(Math.min(1,h)));
        const heading=Math.atan2(Math.sin(x)*Math.cos(b),Math.cos(a)*Math.sin(b)-Math.sin(a)*Math.cos(b)*Math.cos(x));
        return {d,x:d*Math.sin(heading),y:-d*Math.cos(heading)};
    }
    function position(j) {
        if (!j.point) return j.progress==='Work complete' ? 'Tracking ended' :
            j.occupied ? 'Shared by another member' : 'Location unavailable';
        const age=Math.max(0,90-Math.ceil((j.until-now())/1000));
        const source=j.point.source==='demo'?'Demo':'Device';
        return source+' · '+(age>=30?'Last known · ':'')+age+'s ago';
    }
    const late = j => !j.point || j.until-now()<=60000;
    function note(text='',error=false) {
        el('note').textContent=text;
        el('note').classList.toggle('bad',error);
    }
    function halt() {
        if (session) clearTimeout(session.next);
        session=null;
    }
    function reset() {
        halt();
        note();
        if (!officer) {
            el('consent').checked=false;
            if (el('sample')) el('sample').value='0';
        } else el('service').selectedIndex=0;
    }
    function choose(id) {
        if (posting || id===current) return;
        reset();
        current=id;
        if(officer && chosen()?.published) el('service').value=chosen().published.service;
        const url=new URL(location.href);
        url.searchParams.set('job',id);
        history.replaceState(null,'',url);
        render(true,true);
    }
    el('ref').onchange=()=>choose(el('ref').value);
    function controls() {
        const j=chosen();
        if (!j || paused) return;
        el('ref').disabled=posting;
        if (officer) {
            el('published').textContent=j.published ? j.published.service+' · Approved '+j.published.at : 'No update published for this step.';
            el('preview').textContent=el('service').value+' · '+j.progress;
            el('withdraw').hidden=!j.published;
            el('publish').disabled=posting || j.published?.service===el('service').value;
            el('withdraw').disabled=el('service').disabled=posting;
            return;
        }
        const finished=j.progress==='Work complete';
        el('sharing').textContent=finished?'Work complete. Location sharing has ended.':
            j.occupied?'Another member is sharing for this team. Their position is private.':
            session ? (session.auto?'Device sharing active in this tab. Keep it visible.':'Getting a device fix…'):
            j.mine?'Latest point shared. No automatic updates from this tab.':'No active point. Choose whether to share.';
        el('input').hidden=finished || j.occupied || !!session;
        el('stop').hidden=!j.mine && !session;
        el('stop').disabled=posting;
        el('stop').textContent=session && !j.mine?'Cancel sharing':'Stop sharing';
        el('consent').disabled=posting;
        for(const n of ['live','once','demo']) if(el(n)) el(n).disabled=posting || !el('consent').checked;
    }

    function drawDiagram(j,rows) {
        const area=el('plot'), w=Math.max(260,area.clientWidth), h=Math.max(260,area.clientHeight);
        const cx=w/2, cy=h/2, size=Math.min(w,h)*.39;
        const extent=Math.max(100,j.radius,...rows.filter(r=>r.point).map(r=>offset(r).d));
        const k=size/extent, svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
        svg.setAttribute('viewBox',[0,0,w,h].join(' '));
        svg.setAttribute('role','img');
        svg.setAttribute('aria-label','Incident centre and last reported points. Distance details are listed by team.');
        const add=(tag,attrs,text)=>{
            const n=document.createElementNS(svg.namespaceURI,tag);
            for (const [key,v] of Object.entries(attrs)) n.setAttribute(key,v);
            if (text!==undefined) n.textContent=text;
            svg.append(n);
            return n;
        };
        const label=(x,y,t,color='#425e72',sz=13,anchor='middle')=>add('text',{x,y,fill:color,'font-size':sz,'font-weight':600,'text-anchor':anchor},t);
        const line=(x1,y1,x2,y2,stroke='#dbe6ec')=>add('line',{x1,y1,x2,y2,stroke});
        const step=10**Math.floor(Math.log10(extent));
        const grid=step*k*(extent/step < 2 ? 0.5 : extent/step > 5 ? 2 : 1);
        for(let x=cx%grid;x<w;x+=grid) line(x,0,x,h);
        for(let y=cy%grid;y<h;y+=grid) line(0,y,w,y);
        add('circle',{cx,cy,r:j.radius*k,fill:'#bb5121','fill-opacity':.08,stroke:'#b7572f','stroke-width':2,'stroke-dasharray':'6 5'});
        label(22,25,'N');
        add('path',{d:'M22 31 L16 49 L22 45 L28 49 Z',fill:'#264761'});
        line(16,h-21,16+grid,h-21,'#34536a');
        for(const x of [16,16+grid]) line(x,h-26,x,h-20,'#34536a');
        label(16,h-31,distance(grid/k),'#34536a',12,'start');
        add('circle',{cx,cy,r:10,fill:'#973b22',stroke:'white','stroke-width':2});
        label(cx,cy+5,'+','white',17);
        const pins=rows.map((r,i)=>({r,i})).filter(a=>a.r.point);
        pins.sort((a,b)=>Number(a.r.id===current)-Number(b.r.id===current));
        for(const {r,i} of pins) {
            const p=offset(r), x=cx+k*p.x, y=cy+k*p.y, active=r.id===current;
            if(active) add('circle',{cx:x,cy:y,r:18,fill:'#f8c14c'});
            add('circle',{cx:x,cy:y,r:14,fill:late(r)?'#85501f':active?'#184f80':'#087a68',stroke:'white','stroke-width':2});
            label(x,y+5,i+1,'white',14);
        }
        if(!pins.length) label(cx,h-10,'No shared positions','#546b7d',12);
        area.replaceChildren(svg);
    }
    function paint(fit=false) {
        const j=chosen();
        if(!j || paused) return;
        const rows=group();
        if(!streetMode) return drawDiagram(j,rows);
        layer.clearLayers();
        const circle=L.circle([j.lat,j.lng],{radius:j.radius,color:'#b44627',dashArray:'7 5',fillOpacity:.1,weight:2}).addTo(layer);
        const bounds=circle.getBounds();
        function pin(lat,lng,text,name,cls,front=false) {
            const icon=L.divIcon({className:'rt-marker '+cls,html:text,iconSize:[30,30]});
            return L.marker([lat,lng],{icon,title:name,zIndexOffset:front?1000:0})
                .bindTooltip(make('span',name)).addTo(layer);
        }
        pin(j.lat,j.lng,'+','Incident centre','rt-centre');
        rows.forEach((r,i)=>{
            if(!r.point) return;
            const p=r.point;
            bounds.extend([p.lat,p.lng]);
            pin(p.lat,p.lng,String(i+1),r.team+' · '+position(r),
                (r.id===current?'rt-selected ':'')+(late(r)?'rt-late':''),r.id===current)
                .on('click',()=>choose(r.id));
        });
        if(fit) street.fitBounds(bounds,{padding:[32,32],maxZoom:16,animate:false});
    }
    const asset=(ext,integrity)=>new Promise((resolve,reject)=>{
        const file=document.createElement(ext==='js'?'script':'link');
        const url='https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.'+ext;
        file.integrity=integrity;file.crossOrigin='anonymous';
        if(ext==='js') file.src=url;else {file.href=url;file.rel='stylesheet';}
        const timeout=setTimeout(()=>file.onerror(),12000);
        file.onload=()=>{clearTimeout(timeout);resolve();};
        file.onerror=()=>{clearTimeout(timeout);file.remove();reject(new Error());};
        document.head.append(file);
    });
    const initialInfo=el('mapinfo').textContent;
    function closeStreet() {
        streetMode=false;
        if(street) street.remove();
        street=layer=null;
        el('fit').hidden=el('map').hidden=true;
        el('plot').hidden=false;
        el('open').textContent='Show street map';
        el('mapinfo').textContent=initialInfo;
    }
    let styled=false;
    el('open').onclick=async()=>{
        if(streetMode) {closeStreet();paint();return;}
        if(loading || paused) return;
        loading=el('open').disabled=true;
        try {
            if(!styled) {await asset('css','sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=');styled=true;}
            if(!window.L) await asset('js','sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=');
            if(ended || paused || document.hidden || !chosen()) return;
            el('plot').hidden=true;
            el('fit').hidden=el('map').hidden=false;
            street=L.map(el('map'),{scrollWheelZoom:false,zoomAnimation:false,minZoom:2,maxZoom:19}).setView([chosen().lat,chosen().lng],13);
            layer=L.layerGroup().addTo(street);
            streetMode=true;
            el('mapinfo').textContent='Numbers match the team list. Use Fit teams after a position changes.';
            el('open').textContent='Show diagram';
            paint(true);
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{
                noWrap:true,maxZoom:19,attribution:'&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>'
            }).on('tileerror',()=>{if(streetMode) el('mapinfo').textContent='Tiles unavailable. Switch to the local diagram.';}).addTo(street);
        } catch {
            closeStreet();
            el('mapinfo').textContent='Map unavailable. The local diagram still works.';
            paint();
        } finally {loading=el('open').disabled=false;}
    };
    el('fit').onclick=()=>paint(true);
    if(window.ResizeObserver) {
        resize=new ResizeObserver(()=>{if(!paused && chosen()) streetMode?street.invalidateSize():paint();});
        resize.observe(el('plot').parentElement);
    }

    function repaintDetails() {
        const j=chosen();
        if(!j) return;
        const rows=group();
        for(const [i,r] of rows.entries()) {
            const badge=el('list').children[i]?.lastChild?.lastChild;
            if(badge) {badge.textContent=position(r);badge.className=late(r)?'rt-issue':'';}
        }
        el('range').textContent=j.point ? distance(offset(j).d)+' · straight line' : '';
        el('fix').textContent=position(j)+(j.point?' · Received '+j.point.at+' · '+j.point.lat.toFixed(6)+', '+
            j.point.lng.toFixed(6)+(j.point.accuracy===null?' · Test point':' · Reported accuracy '+j.point.accuracy+' m'):'');
    }
    function render(fit=false,force=false) {
        const j=chosen();
        el('empty').hidden=!!j;
        el('board').hidden=!j;
        if(!j) {
            el('empty').textContent='No active assignments available. This page checks again every five seconds.';
            return;
        }
        const rows=group();
        const signature=JSON.stringify([jobs.map(({until,point,...r})=>[r,point?.at,point?.lat,point?.lng]),current]);
        if(signature!==lastDraw || force) {
            lastDraw=signature;
            const refs=new Map();
            jobs.forEach(job=>{if(!refs.has(job.reference)) refs.set(job.reference,job);});
            el('ref').replaceChildren(...Array.from(refs.values(),r=>new Option(title(r)+' · '+r.reference,r.id)));
            el('ref').value=refs.get(j.reference).id;
            if(officer) {
                const target=new URL(el('back').href);
                target.searchParams.set('q',j.reference);
                el('back').href=target;
            }
            el('heading').textContent=title(j);
            el('code').textContent=j.reference;
            el('state').textContent=j.status;
            el('name').textContent=j.team;
            el('target').textContent='Incident centre · '+j.lat.toFixed(6)+', '+j.lng.toFixed(6)+' · '+j.radius.toLocaleString('en-GB')+' m radius';
            el('total').textContent=rows.length;
            const old=document.activeElement?.dataset?.team;
            el('list').replaceChildren(...rows.map((r,i)=>{
                const btn=make('button',''), body=make('span','');
                btn.type='button';btn.dataset.team=r.id;
                btn.setAttribute('aria-pressed',String(current===r.id));
                body.append(make('span',r.team),make('small',r.office),make('strong',r.progress),
                    make('small',r.at),make('small',position(r)));
                btn.append(make('b',i+1),body);
                btn.onclick=()=>choose(r.id);
                return btn;
            }));
            if(old) Array.from(el('list').children).find(n=>n.dataset.team===old)?.focus({preventScroll:true});
            paint(fit);
        }
        controls();
        repaintDetails();
    }
    function mask() {
        paused=true;
        halt();
        closeStreet();
        jobs=[];lastDraw='';
        el('board').hidden=el('empty').hidden=true;
        for(const k of ['list','ref','fix','target','name','range','code','heading','plot','note','published','preview','state','sharing']) el(k)?.replaceChildren();
        if(el('consent')) el('consent').checked=false;
    }
    function fail(text,permanent=false) {
        mask();
        el('sync').textContent='Updates paused';
        el('warning').textContent=text;
        el('warning').hidden=false;
        if(permanent) {
            ended=true;clearInterval(timer);clearInterval(clock);resize?.disconnect();
            el('board').remove();
            el('retry').hidden=true;
        }
    }
    async function json(url,body) {
        const controller=new AbortController(), timeout=setTimeout(()=>controller.abort(),10000);
        try {
            const headers={Accept:'application/json'};
            if(body) Object.assign(headers,{'Content-Type':'application/json','X-CSRF-TOKEN':root.dataset.token});
            const res=await fetch(url,{method:body?'POST':'GET',credentials:'same-origin',cache:'no-store',
                headers,signal:controller.signal,body:body?JSON.stringify(body):undefined});
            if(res.redirected || [401,403,419].includes(res.status)) throw new Error('access');
            if(!res.ok) throw new Error(String(res.status));
            return await res.json();
        } finally {clearTimeout(timeout);}
    }
    async function check() {
        if(ended || posting || reading || document.hidden) return;
        const ticket=++serial, started=now();
        reading=true;
        try {
            const next=await json(root.dataset.feed);
            if(ticket!==serial || document.hidden || ended) return;
            if(next.role!==root.dataset.role || next.viewer!==root.dataset.viewer) throw new Error('access');
            if(!Array.isArray(next.jobs) || !navigator.onLine) throw new Error();
            const previous=chosen(), before=paused;
            jobs=next.jobs;
            paused=false;
            for(const r of jobs) if(r.point) {
                r.until=started+r.point.ttl*1000;
                if(r.until<=now()) r.point=null;
            }
            const lost=!!current && !chosen();
            if(lost || !current) {
                reset();
                current=jobs[0]?.id || null;
            }
            const j=chosen();
            if(session && (!j || j.id!==session.id || j.occupied || j.progress==='Work complete' || j.version!==session.version)) {
                halt();
                note('Sharing paused. Check your current assignment before restarting.',true);
            }
            if(j && previous && previous.id===j.id && previous.step!==j.step)
                note('Team progress changed. Review the latest step.');
            if(lost || !j) closeStreet();
            if(!j) {
                for(const k of ['list','ref','fix','target','name','range','code','heading','plot','note','published','preview','state','sharing']) el(k)?.replaceChildren();
                lastDraw='';
            }
            if(officer && j && (before || !previous || lost) && j.published) el('service').value=j.published.service;
            const hadPoints=previous?.point;
            render(before || lost || !previous || (!hadPoints && !!j?.point),before);
            el('sync').textContent='Checked '+new Date().toLocaleTimeString('en-GB',{timeZone:'Asia/Colombo'})+' · Every 5 seconds';
            el('warning').hidden=!lost;
            if(lost) el('warning').textContent='The selected assignment is no longer available. Review remaining assignments.';
        } catch (e) {
            if(ticket===serial && !ended) e.message==='access' ? fail('Access changed. Please sign in again.',true) :
                fail('Updates paused. Positions hidden and device collection stopped. The last shared point expires within 90 seconds. Retrying automatically.');
        } finally {if(ticket===serial) reading=false;}
    }
    async function send(action,data,message) {
        const j=chosen();
        if(!j || ended || posting || paused) return false;
        ++serial;reading=false;posting=true;controls();
        let saved=false, report='';
        try {
            const out=await json(root.dataset.base+'/'+encodeURIComponent(j.id)+'/'+action,data);
            if(!out.saved) throw new Error();
            saved=true;
            if(action==='point' && session) session.version=data.version+1;
        } catch(e) {
            halt();
            if(e.message==='access') {if(!ended) fail('Access changed. Sign in again.',true);}
            else if(['409','404'].includes(e.message)) report='Assignment or sharing changed. Review the latest details.';
            else report='Could not confirm the change. Check current details before retrying.';
        } finally {
            posting=false;
            await check();
            if(!paused && chosen()?.id===j.id) note(saved?message:report,!saved);
        }
        return saved && !paused && chosen()?.id===j.id;
    }
    if(officer) {
        el('service').onchange=controls;
        function publish(action) {
            const j=chosen();
            if(!j || paused || posting) return;
            const service=action==='withdraw'?j.published?.service:el('service').value;
            if(!service) return;
            const who=action==='publish'?'Publish to the civilian incident map?':'Withdraw this update from the civilian map?';
            if(confirm(who+'\n\n'+j.reference+'\n'+service+' · '+j.progress+'\n\nNo names or team positions will be displayed.')) {
                send('publication',{step:j.step,revision:j.revision,service,action,confirm:true},
                    action==='publish'?'Approved for the civilian map.':'Update withdrawn.');
            }
        }
        el('publish').onclick=()=>publish('publish');
        el('withdraw').onclick=()=>publish('withdraw');
    } else {
        el('consent').onchange=controls;
        if(el('demo')) el('demo').onclick=()=>{
            const j=chosen();
            if(!j || !el('consent').checked || session) return;
            send('point',{version:j.version,consent:true,source:'demo',intent:'start',sample:Number(el('sample').value)},
                'Demo point shared for 90 seconds. Progress is unchanged.');
        };
        function device(auto) {
            const j=chosen();
            if(!j || session || posting || !el('consent').checked) return;
            if(!window.isSecureContext || !navigator.geolocation)
                return note('Device location needs a supported browser on HTTPS or localhost.',true);
            const run={auto,id:j.id,version:j.version,deadline:now()+900000};
            session=run;controls();
            const stopLocal=text=>{if(session===run) {halt();controls();note(text,true);}};
            async function update(first) {
                if(session!==run) return;
                if(now()>=run.deadline || document.hidden || !navigator.onLine) return stopLocal('Collection stopped. Any remaining point will expire.');
                note('Requesting a fresh position…');
                try {
                    const pos=await new Promise((resolve,reject)=>navigator.geolocation.getCurrentPosition(resolve,reject,
                        {enableHighAccuracy:true,timeout:12000,maximumAge:0}));
                    if(session!==run || document.hidden || paused || chosen()?.id!==run.id) return;
                    if(Date.now()-pos.timestamp>30000 || now()>=run.deadline) return stopLocal('No fresh fix. Check your device and try again.');
                    const {latitude,longitude,accuracy}=pos.coords;
                    const ok=await send('point',{version:run.version,consent:true,source:'device',intent:first?'start':'refresh',
                        latitude,longitude,accuracy},'Device point shared. No progress change.');
                    if(session!==run) return;
                    if(!ok || !auto) {halt();controls();return;}
                    run.next=setTimeout(()=>update(false),10000);
                } catch {stopLocal('Device location unavailable. Check permission and signal, or use a local demo point.');}
            }
            update(true);
        }
        el('live').onclick=()=>device(true);
        el('once').onclick=()=>device(false);
        el('stop').onclick=async()=>{
            halt();
            const j=chosen();
            if(j?.mine) await send('stop',{version:j.version},'Sharing stopped. Point removed.');
            else note('Device collection cancelled.');
            el('consent').checked=false;
            controls();
        };
    }
    function hide() {
        if(ended) return;
        ++serial;reading=false;mask();
    }
    window.addEventListener('pagehide',hide);
    window.addEventListener('pageshow',e=>{if(e.persisted) check();});
    document.addEventListener('visibilitychange',()=>document.hidden?hide():check());
    window.addEventListener('offline',()=>{
        if(!ended) {++serial;reading=false;fail('Connection lost. Collection stopped and positions hidden. The last shared point expires within 90 seconds.');}
    });
    window.addEventListener('dmeas:tracking', () => check());
    window.addEventListener('online',check);
    el('retry').onclick=check;
    timer=setInterval(check,5000);
    clock=setInterval(()=>{
        if(paused || !chosen()) return;
        let redraw=false;
        for(const j of jobs) {
            if(j.point && now()>=j.until) {j.point=null;redraw=true;}
            else if(j.point && Math.abs(j.until-now()-60000)<1050) redraw=true;
        }
        if(redraw) paint();
        repaintDetails();
    },1000);
    check();
})();
