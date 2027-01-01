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
    let localToday=root.dataset.today;
    let stopped = false, pending = null, failure = '', timer;
    // Only aggregate report data comes from the escaped Blade attributes.
    const palette = { verified:'#13796f', pending:'#e9a33c', rejected:'#c55655',
        other:'#b4cedd', alerts:'#24689b', assignments:'#695699' };
    const captions = {verified:'Verified',pending:'Pending',rejected:'Rejected',reports:'Reports',
        alerts:'Local alerts',assignments:'Assignments',other:'Other reports'};
    const views = new Map();
    const font = '"Segoe UI", Arial, sans-serif';
    const fmt = n => Number(n).toLocaleString('en-US');
    let measure = 'reports', printing = false;
    function destroyCharts() {
        for (const chart of views.values()) chart.destroy();
        views.clear();
        results.classList.remove('ac-ready');
    }
    function wrapLabel(str, len) {
        const chars=Array.from(str);
        const lines=[];
        for(let i=0;i<chars.length;i+=len) lines.push(chars.slice(i,i+len).join(''));
        return lines;
    }
    function makeChart(canvas) {
        const kind=canvas.dataset.plot, rows=JSON.parse(canvas.dataset.values);
        const trend=kind==='trend', ring=kind==='outcome', levels=kind==='severity';
        const horizontal=!ring && !trend && !levels;
        const axis=horizontal?'y':'x';
        const labels=ring?['Verified','Pending','Rejected']:rows.map(r=>r.label);
        const keys=trend ? (measure==='reports'?['verified','pending','rejected']:[measure]) :
            horizontal?['verified','other']:['reports'];
        const datasets=ring?[{
            data:rows, backgroundColor:[palette.verified,palette.pending,palette.rejected],
            hoverOffset:2, borderColor:'#fff', borderWidth:2
        }]:keys.map(key=>({
            label:captions[key], data:rows.map(r=>key==='other'? r.reports-r.verified:r[key]),
            backgroundColor:levels?['#a62f43','#d47636','#dfad39','#3f839d']:palette[key],
            borderSkipped:false, borderRadius:4, maxBarThickness:horizontal?17:levels?57:42,
            categoryPercentage:0.78, barPercentage:0.88
        }));
        const config={
            responsive:true, maintainAspectRatio:false, animation:false, indexAxis:axis,
            font:{family:font}, plugins:{
                legend:{display:false},
                tooltip:{
                    displayColors:!ring, padding:11, boxWidth:9, boxHeight:9, boxPadding:4,
                    backgroundColor:'#142f45', titleFont:{family:font,size:13},bodyFont:{family:font,size:12},
                    callbacks:{
                        title: items => items.length?wrapLabel(labels[items[0].dataIndex],24):[],
                        label: item => (ring?'Reports':item.dataset.label)+'  '+fmt(item.raw),
                        afterBody: items => {
                            if(!items.length || ring) return [];
                            const row=rows[items[0].dataIndex];
                            if (trend && measure==='reports') return ['All reports  '+fmt(row.reports)];
                            if (trend) return ['Reports in period  '+fmt(row.reports)];
                            const lines=['Pending  '+fmt(row.pending),'Rejected  '+fmt(row.rejected),
                                'Open verified  '+fmt(row.open),'Closed  '+fmt(row.closed)];
                            return horizontal ? ['All reports  '+fmt(row.reports),...lines] :
                                ['Verified  '+fmt(row.verified),...lines];
                        }
                    }
                }
            }
        };
        const plugins=[];
        if(ring) {
            config.cutout='72%';
            config.layout={padding:3};
        } else {
            config.interaction={mode:'index',axis,intersect:false};
            const total=rows.map(r=>trend?r[measure]:r.reports);
            const common={font:{size:12,family:font},color:'#475f72'};
            const byName={
                stacked:true,grid:{display:false},border:{display:false},
                ticks:{...common, maxRotation:0, autoSkip:trend, padding:6,
                    callback:function(value) {
                        const text=this.getLabelForValue(value);
                        if (horizontal) {
                            const limit=Math.max(9,Math.min(24,Math.floor(this.chart.width/23)));
                            const chars=Array.from(text);
                            return chars.length>limit?chars.slice(0,limit-1).join('')+'…':text;
                        }
                        return text;
                    }
                }
            };
            const numeric={beginAtZero:true,stacked:true,border:{display:false},
                grid:{color:'#e7eff3',drawTicks:false}, suggestedMax:Math.max(1,...total),
                ticks:{...common,precision:0,maxTicksLimit:6,padding:7,display:!horizontal}};
            config.scales=horizontal?{x:numeric,y:byName}:{x:byName,y:numeric};
            config.layout={padding:{top:horizontal?2:21,right:horizontal?Math.max(32,fmt(Math.max(...total)).length*8+10):4}};
            plugins.push({
                id:'dmeasTotals',
                afterDatasetsDraw:chart=>{
                    const {ctx,scales:{x,y}}=chart;
                    ctx.save();
                    ctx.fillStyle='#243f54'; ctx.font='600 12px '+font;
                    ctx.textBaseline='middle'; ctx.textAlign=horizontal?'left':'center';
                    total.forEach((n,i)=>{
                        if (trend && (!n || chart.chartArea.width/total.length < fmt(n).length*7+6)) return;
                        const px=horizontal?x.getPixelForValue(n)+7:x.getPixelForValue(i);
                        const py=horizontal?y.getPixelForValue(i):y.getPixelForValue(n)-10;
                        ctx.fillText(fmt(n),px,py);
                    });
                    ctx.restore();
                }
            });
        }
        const chart=new window.Chart(canvas,{type:ring?'doughnut':'bar',data:{labels,datasets},options:config,plugins});
        views.set(kind,chart);
    }
    function updateTabs() {
        const key=document.getElementById('ac-key');
        if(!key) return;
        results.querySelectorAll('[data-measure]').forEach(b=>{
            b.setAttribute('aria-pressed', String(b.dataset.measure===measure));
        });
        const names=measure==='reports'?['verified','pending','rejected']:[measure];
        key.replaceChildren(...names.map(name=>{
            const swatch=document.createElement('span');
            swatch.className='ac-'+name;
            swatch.textContent=captions[name];
            return swatch;
        }));
        results.querySelector('[data-plot="trend"]').setAttribute('aria-label',
            captions[measure]+' by report period. Exact figures in the breakdown tables below.');
    }
    function fallback() {
        destroyCharts();
        const note=el('fallback');
        if (note) note.textContent='Charts unavailable. All figures are in the breakdown tables below.';
        results.querySelectorAll('.ac-tables details').forEach(d=>{d.open=true;});
    }
    function renderCharts() {
        if (!results.querySelector('[data-plot]')) return;
        if (!window.Chart) return fallback();
        results.classList.add('ac-ready');
        try {
            updateTabs();
            results.querySelectorAll('[data-plot]').forEach(makeChart);
        } catch {fallback();}
    }
    results.addEventListener('click',e=>{
        const btn=e.target.closest('[data-measure]');
        if(!btn || !views.has('trend') || btn.dataset.measure===measure) return;
        measure=btn.dataset.measure;
        const old=views.get('trend');
        const canvas=old.canvas;
        old.destroy();
        views.delete('trend');
        try {updateTabs();makeChart(canvas);} catch {fallback();}
    });
    function layoutForPrint(on) {
        printing=on;
        for (const chart of views.values()) {
            if (on) {
                const parent=chart.canvas.parentElement;
                chart.options.devicePixelRatio=2;
                chart.resize(parent.clientWidth,parent.clientHeight);
            } else {chart.options.devicePixelRatio=window.devicePixelRatio || 1;chart.resize();}
        }
    }
    window.addEventListener('beforeprint',()=>layoutForPrint(true));
    window.addEventListener('afterprint',()=>layoutForPrint(false));
    // Team minutes advance during an assignment. Preserve charts and focus when only the clock changes.
    function fingerprint(content) {
        const node=content.querySelector('[data-elapsed]');
        if (node) node.textContent='';
        return content.innerHTML.trim();
    }
    let prior=fingerprint(results.cloneNode(true));
    function refresh(html) {
        const temp=document.createElement('div');
        temp.innerHTML=html;
        const time=temp.querySelector('[data-elapsed]')?.textContent;
        const next=fingerprint(temp);
        if (next===prior) {
            if (time!=null && results.querySelector('[data-elapsed]')) results.querySelector('[data-elapsed]').textContent=time;
            return;
        }
        if (time!=null) temp.querySelector('[data-elapsed]').textContent=time;
        const active=document.activeElement;
        const tab=active?.dataset.measure;
        const saved=[...results.querySelectorAll('details')].map(d=>{
            const wrap=d.querySelector('.an-scroll');
            return {id:d.id,open:d.open,left:wrap.scrollLeft,focus:wrap===active?'.an-scroll':
                d.querySelector('summary')===active?'summary':null};
        });
        destroyCharts();
        results.replaceChildren(...temp.childNodes);
        prior=next;
        for(const {id,open,left,focus} of saved) {
            const detail=document.getElementById(id);
            if(!detail) continue;
            detail.open=open;
            detail.querySelector('.an-scroll').scrollLeft=left;
            if(focus) detail.querySelector(focus)?.focus({preventScroll:true});
        }
        renderCharts();
        if(tab) [...results.querySelectorAll('[data-measure]')].find(b=>b.dataset.measure===tab)?.focus({preventScroll:true});
    }
    renderCharts();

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
        activeDates();
        destroyCharts();
        prior='';
        results.replaceChildren();
        el('printable').replaceChildren();
        failure = 'Access changed. Reload and sign in again.';
        state();
    }
    async function poll() {
        if (printing || document.hidden || pending || stopped) return;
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
            if(printing) return;
            refresh(data.html);
            if (/^\d{4}-\d{2}-\d{2}$/.test(data.today)) {localToday=data.today;activeDates();}
            live.textContent='As of '+data.stamp+' · Sri Lanka';
            failure='';
            state();
        } catch {pause();}
        finally {clearTimeout(timeout);pending=null;}
    }
    // Derive calendar dates from the server's Sri Lanka date, including today's reports.
    const presets=document.getElementById('ac-presets');
    function range(key) {
        const offset=key==='month'?Number(localToday.slice(-2))-1:Number(key)-1;
        const begin=new Date(Date.parse(localToday+'T00:00:00Z')-offset*86400000);
        return [begin.toISOString().slice(0,10),localToday];
    }
    function activeDates() {
        if(!presets || !localToday) return;
        for(const button of presets.querySelectorAll('[data-days]')) {
            const [start,end]=range(button.dataset.days);
            button.setAttribute('aria-pressed',String(start===el('from').value && end===el('to').value));
            button.disabled=stopped;
        }
    }
    if(presets && localToday) {
        presets.hidden=false;
        presets.addEventListener('click',e=>{
            if (stopped || !e.target.dataset.days) return;
            const [from,to]=range(e.target.dataset.days);
            el('from').value=from;
            el('to').value=to;
            validate();
            filter.requestSubmit();
        });
    }
    function validate() {
        activeDates();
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
