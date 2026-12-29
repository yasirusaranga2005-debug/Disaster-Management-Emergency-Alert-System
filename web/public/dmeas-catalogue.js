(() => {
    'use strict';
    const root = document.getElementById('cl');
    if (!root) return;
    const el = id => document.getElementById('cl-' + id);
    const {viewer, kind, home, url, label} = root.dataset;
    const dialog = el('dialog'), form = el('form'), query = el('q'), filter = el('filter');
    const pageSize = 8;
    let rows = JSON.parse(root.dataset.records), page = 1, current = null, pending = null;
    root.removeAttribute('data-records');
    let busy = false, stopped = false, generation = 0, polling = false, serial = 0, stale = false;
    const words = {add:'Add',rename:'Rename',disable:'Deactivate',enable:'Reactivate'};
    const canEdit = typeof dialog.showModal === 'function';
    const node = (tag,text,cls) => {
        const n=document.createElement(tag);
        n.textContent=text;
        if (cls) n.className=cls;
        return n;
    };
    function notify(name,text='') {
        const area=el(name);
        area.textContent=text;
        area.hidden=!text;
        if (name==='error' && text) dialog.scrollTop=0;
    }
    function deny() {
        stopped=true;
        rows=[]; current=pending=null;
        dialog.close();
        const n=node('p','Access changed. Sign in again to reopen Reporting lists.','cl-notice');
        n.setAttribute('role','alert');
        root.replaceChildren(n);
    }
    function message(text) {
        const e=new Error(text);
        e.expected=true;
        return e;
    }
    async function fetchData(path, body) {
        const abort=new AbortController(), timer=setTimeout(()=>abort.abort(),12000);
        const options={headers:{Accept:'application/json'},cache:'no-store',credentials:'same-origin',
            mode:'same-origin',redirect:'manual',signal:abort.signal};
        if (body) {
            options.method='POST';
            options.headers['Content-Type']='application/json';
            options.headers['X-CSRF-TOKEN']=form.querySelector('[name="_token"]').value;
            options.body=JSON.stringify(body);
        }
        try {
            const response=await fetch(path,options);
            if (stopped) throw new Error();
            if (response.type==='opaqueredirect' || [401,403,419].includes(response.status)) {
                deny(); throw new Error();
            }
            if (response.status===429) throw message('Too many requests. Please wait one minute.');
            if (response.status===409) throw message('The entry has changed or was already saved. Close and reopen it.');
            if (response.status===404) throw message('This entry is unavailable. Reload the list.');
            const data=await response.json();
            if (response.status===422) throw message(Object.values(data.errors||{}).flat()[0] || 'Check your entries.');
            if (!response.ok || stopped) throw new Error();
            if (data.viewer!==viewer || data.kind!==kind) { deny(); throw new Error(); }
            return data;
        } finally { clearTimeout(timer); }
    }
    function render() {
        const q=query.value.trim().toLowerCase();
        const active=rows.filter(row=>row.active).length;
        el('count').textContent=rows.length;
        el('totals').textContent=active+' active · '+(rows.length-active)+' inactive';
        const results=rows.filter(r=>r.name.toLowerCase().includes(q) && (!filter.value || Number(filter.value)===Number(r.active)));
        const count=results.length;
        const pages=Math.max(1,Math.ceil(count/pageSize));
        page=Math.min(pages,Math.max(1,page));
        const start=(page-1)*pageSize;
        const list=el('list');
        const focus=list.contains(document.activeElement) ? document.activeElement.dataset.id : null;
        list.replaceChildren();
        for (const row of results.slice(start,start+pageSize)) {
            const line=node('div','','cl-row');
            const status=node('span',row.active?'Active':'Inactive',row.active?'cl-on':'cl-off');
            const reports=node('span',row.reports), edits=node('span',row.version);
            reports.append(node('small',' reports')); edits.append(node('small',' changes'));
            const open=node('button','Manage','plain');
            open.setAttribute('aria-label','Manage '+row.name);
            open.dataset.id=row.id;
            open.hidden=!canEdit;
            open.addEventListener('click',()=>startDialog(row.id));
            line.append(node('strong',row.name),status,reports,edits,open);
            list.append(line);
            if (String(row.id)===focus) open.focus({preventScroll:true});
        }
        if (!count) list.append(node('p',rows.length?'No entries match these filters.':'No entries yet.','cl-empty'));
        el('page').textContent=count ? (start+1)+'–'+Math.min(start+pageSize,count)+' of '+count : '0 results';
        el('prev').disabled=page===1;
        el('next').disabled=page===pages;
    }
    function paused() {
        if (stopped) return;
        el('live').textContent='Updates paused';
        el('live').classList.add('cl-down');
        notify('warn','Unable to refresh. The list may be out of date. Retrying automatically.');
    }
    function guardDraft() {
        if (!dialog.open || !current || busy) return;
        const row=rows.find(r=>r.id===current.id);
        if (row && row.version===current.version && row.active===current.active && row.name===current.name) return;
        stale=true;
        el('review').disabled=el('save').disabled=true;
        notify('error','Another administrator changed this entry. Your draft is still here. Close and reopen to see the latest version.');
    }
    async function poll() {
        if (stopped || busy || polling || document.hidden) return;
        if (!navigator.onLine) { paused(); return; }
        const ticket=generation;
        polling=true;
        try {
            const data=await fetchData(home);
            if (stopped || busy || ticket!==generation) return;
            if (JSON.stringify(rows)!==JSON.stringify(data.rows)) {
                rows=data.rows;
                render();
            }
            guardDraft();
            notify('warn');
            el('live').classList.remove('cl-down');
            el('live').textContent='Live · Every 5 seconds';
        } catch { if (ticket===generation) paused(); }
        finally { if (ticket===generation) polling=false; }
    }
    function history(data) {
        el('history').hidden=false;
        const list=el('events');
        list.replaceChildren();
        if (!data.events.length) list.append(node('p','No changes recorded.'));
        for (const e of data.events) {
            const article=node('article','');
            article.append(node('strong','#'+e.version+' · '+e.action),
                node('small',e.when+' · '+e.actor),
                node('p',e.action==='Renamed'?e.before+' → '+e.after:e.after),
                node('p',e.reason,'cl-reason'));
            list.append(article);
        }
        el('newer').hidden=data.page<=1;
        el('older').hidden=data.page>=data.last;
        el('newer').onclick=()=>showHistory(data.page-1);
        el('older').onclick=()=>showHistory(data.page+1);
    }
    async function showHistory(number) {
        if (!current || stopped || busy) return;
        const ticket=++serial;
        try {
            const data=await fetchData(url+'/'+current.id+'?page='+number);
            if (ticket!==serial || stopped || !dialog.open || busy) return;
            if (data.version!==current.version) return notify('error','History changed. Reopen this entry.');
            history(data);
        } catch { if (!stopped && ticket===serial) notify('error','Unable to load earlier changes. Try again.'); }
    }
    function actionChanged() {
        const action=el('action').value, naming=['add','rename'].includes(action);
        el('names').hidden=!naming;
        el('name').required=naming;
        el('reasons').hidden=el('review').hidden=!action;
        el('reason').required=Boolean(action);
        el('hint').textContent=({
            add:'The entry becomes active immediately. No routing rule is created.',
            rename:'Only unused entries added here can be renamed.',
            disable:'New reports will no longer offer this option. Past records are kept.',
            enable:'New reports can use this option again. Check authority links separately.'
        })[action] || '';
        el('hint').hidden=!action;
    }
    async function startDialog(id) {
        if (busy || stopped || dialog.open) return;
        const ticket=++serial;
        stale=false; current=pending=null;
        form.reset();
        const action=el('action');
        action.replaceChildren();
        el('summary').replaceChildren();
        el('save').disabled=el('review').disabled=false;
        form.hidden=el('history').hidden=el('confirm').hidden=true;
        el('edit').hidden=false;
        el('loading').hidden=!id;
        el('title').textContent=(id?'Manage ':'Add ')+label;
        notify('error');
        dialog.showModal();
        dialog.scrollTop=0;
        if (id) {
            let data;
            try { data=await fetchData(url+'/'+id); }
            catch (e) {
                if (ticket===serial && !stopped) {
                    el('loading').hidden=true;
                    notify('error',e.expected?e.message:'Unable to load details. Reopen when connected.');
                }
                return;
            }
            if (ticket!==serial || stopped || !dialog.open) return;
            current=data;
            const area=el('summary');
            area.append(node('h3',data.name),node('p',(data.active?'Active':'Inactive')+' · '+data.total+' reports · '+data.open+' open'));
            if (data.rename) area.append(node('p',data.rename));
            if (data.active && data.blocked.length) area.append(node('div','Cannot deactivate. '+data.blocked.join(' · '),'cl-notice'));
            el('name').value=data.name;
            if (!data.rename) action.add(new Option('Rename','rename'));
            if (!data.active) action.add(new Option('Reactivate','enable'));
            else if (!data.blocked.length) action.add(new Option('Deactivate','disable'));
            history(data);
        } else action.add(new Option('Add','add'));
        el('actions').hidden=!id || !action.options.length;
        el('loading').hidden=true;
        form.hidden=false;
        actionChanged();
        if (!id) el('name').focus();
    }
    function back() {
        pending=null;
        el('title').textContent=(current?'Manage ':'Add ')+label;
        el('confirm').hidden=true;
        el('edit').hidden=false;
        el('history').hidden=!current;
        if (!stale) notify('error');
        dialog.scrollTop=0;
    }
    form.addEventListener('submit',event=>{
        event.preventDefault();
        if (stopped || busy || stale || pending || !dialog.open) return;
        const action=el('action').value;
        if (!action) return;
        const name=el('name').value.trim().replace(/ +/g,' '), reason=el('reason').value.trim();
        if (!reason || (['add','rename'].includes(action) && !name)) return notify('error','Provide a name and a reason.');
        if (action==='rename' && name===current.name) return notify('error','Enter a different name.');
        notify('error');
        pending={action,reason,confirmed:true};
        if (current) Object.assign(pending,{id:current.id,version:current.version});
        if (['add','rename'].includes(action)) pending.name=name;
        const text=action==='rename'?current.name+' → '+name:(pending.name||current.name);
        el('title').textContent='Review change';
        el('preview').replaceChildren(node('h3',words[action]+' '+label),node('p',text,'cl-change'),
            node('strong','Reason'),node('p',reason),node('p',el('hint').textContent+' This change will be recorded.'));
        el('edit').hidden=el('history').hidden=true;
        el('confirm').hidden=false;
        el('save').textContent='Confirm '+words[action].toLowerCase();
        el('back').focus();
        dialog.scrollTop=0;
    });
    async function commit() {
        if (stopped || busy || stale || !pending || !dialog.open) return;
        busy=true; generation++; polling=false; serial++;
        for (const key of ['save','back','close']) el(key).disabled=true;
        el('save').textContent='Saving…';
        let saved;
        try {
            saved=await fetchData(url,pending);
            if (stopped) return;
            dialog.close();
            page=1; query.value=saved.name; filter.value='';
            render();
            notify('done',saved.operation+' · '+saved.name+' · Change #'+saved.version+' saved.');
        } catch(e) {
            if (!stopped) {
                back();
                notify('error',e.expected?e.message:'Save not confirmed. Check the change history before retrying.');
            }
        } finally {
            busy=false;
            if (!stopped) {
                for (const key of ['save','back','close']) el(key).disabled=stale;
                el('close').disabled=false;
                await poll();
            }
        }
    }
    dialog.addEventListener('cancel',e=>{ if (busy) e.preventDefault(); });
    dialog.addEventListener('close',()=>{
        if (dialog.open) return;
        serial++;
        pending=current=null;
    });
    for (const name of ['close','cancel']) el(name).onclick=()=>dialog.close();
    el('action').onchange=actionChanged;
    el('back').onclick=back;
    el('save').onclick=commit;
    el('add').onclick=()=>startDialog(null);
    function criteria() {page=1;notify('done');render();}
    query.oninput=filter.onchange=criteria;
    el('clear').onclick=()=>{query.value=filter.value='';criteria();query.focus();};
    el('prev').onclick=()=>{page--;render();};
    el('next').onclick=()=>{page++;render();};
    el('add').hidden=!canEdit;
    el('tools').hidden=el('foot').hidden=el('live').hidden=false;
    el('live').textContent='Live · Every 5 seconds';
    window.addEventListener('offline',paused);
    window.addEventListener('online',poll);
    document.addEventListener('visibilitychange',()=>{if(!document.hidden)poll();});
    window.addEventListener('pageshow',event=>{if(event.persisted)location.reload();});
    render();
    setInterval(poll,5000);
})();
