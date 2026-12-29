(() => {
    'use strict';
    const el = id => document.getElementById('cm-'+id);
    const link = el('link'), root = document.getElementById('cm');
    if (!link) return;
    const role = link.dataset.role, badge = link.querySelector('b');
    const label = role === 'civilian' ? 'Announcements' : 'Messages';
    const node = (tag,value='',cls='') => {
        const n = document.createElement(tag);
        n.textContent = value;
        if (cls) n.className = cls;
        return n;
    };
    let tab = role === 'civilian' ? 'news':'chat', room = '', before = '';
    let live = false, ended = false, pending = null, writing = false, timer, signature = '';
    let state = null, attempt = null, drafts = new Map(), scope = '';
    const setInfo = text => { el('info').textContent = text; };
    function count(n) {
        badge.hidden = !n;
        badge.textContent = n > 99 ? '99+' : String(n);
        link.setAttribute('aria-label',label+', '+n+' unread');
    }
    function end() {
        ended = true;
        clearInterval(timer);
        pending?.abort();
        drafts.clear();
        state = attempt = null;
        count(0);
        if (!root) return;
        el('body').replaceChildren();
        el('live').textContent = 'Updates stopped';
        el('alert').textContent = 'Account access changed. Reload and sign in again.';
        el('alert').hidden = false;
    }
    const target = () => tab === 'news' ? el('target')?.value || '' : room ? 'chat:'+room : '';
    function draft(next) {
        if (scope === next) return;
        if (scope && el('text').value) drafts.set(scope,el('text').value);
        else drafts.delete(scope);
        scope = next;
        el('text').value = drafts.get(next) || '';
        attempt = null;
        setInfo('');
    }
    function controls() {
        if (!root || ended) return;
        const disabled = !live || writing;
        el('send').disabled = disabled || !target() || !el('text').value.trim();
        el('mark').disabled = disabled;
        el('limit').textContent = el('text').value.length+' / 1,000';
        el('text').disabled = writing;
        if (el('target')) el('target').disabled = writing;
        root.querySelectorAll('.cm-tabs button, .cm-pager button, #cm-list button').forEach(b=>b.disabled=writing);
    }
    function page(nextTab,nextRoom='',cursor='') {
        if (writing || ended) return;
        if (nextTab!==tab || (nextRoom && nextRoom!==room)) draft('');
        tab = nextTab;
        room = nextRoom;
        before = cursor;
        live = false;
        signature = '';
        el('body').hidden = true;
        el('live').textContent = 'Loading…';
        check(true);
    }
    function draw(data) {
        const change = JSON.stringify(data);
        if (signature === change) return;
        const first = signature === '';
        const stream = el('stream'), list = el('list');
        const top = stream.scrollTop;
        const atEnd = top + stream.clientHeight >= stream.scrollHeight-25;
        const chat = tab === 'chat';
        room = data.room || '';
        state = data;
        const current = data.rooms.find(r=>r.id===room);
        if (role!=='civilian') {
            el('chat').setAttribute('aria-pressed',String(chat));
            el('news').setAttribute('aria-pressed',String(!chat));
            const chatCount = data.unread-data.announcements;
            el('chat').textContent = 'Assignment chat'+(chatCount ? ' ('+chatCount+')':'');
            el('news').textContent = 'Announcements'+(data.announcements ? ' ('+data.announcements+')':'');
        }
        el('rooms').hidden = !chat;
        const roomTop = list.scrollTop;
        const focusedRoom = document.activeElement?.dataset?.room;
        list.replaceChildren();
        for (const r of data.rooms) {
            const b = node('button');
            b.dataset.room = r.id;
            b.setAttribute('aria-pressed',String(r.id===room));
            b.append(node('span',r.team+' '));
            if (r.unread) b.append(node('b',String(r.unread)));
            b.append(node('small',r.area),node('small',r.reference,'cm-ref'));
            b.onclick=()=>page('chat',r.id);
            list.append(b);
            if (focusedRoom===r.id) b.focus({preventScroll:true});
        }
        list.scrollTop = roomTop;
        if (!data.rooms.length) list.append(node('p','No active assignments.'));
        el('title').textContent = chat ? current?.team || 'Assignment chat' : role==='civilian' ? 'Incident updates':'Announcements';
        el('context').textContent = chat ? current ? current.office+' · '+current.reference :
            'A conversation opens when a team is assigned.' : role==='civilian' ? 'Newest first' : role==='officer' ? 'Newest first · Includes announcements you sent.' : 'Newest first · Assigned teams only.';
        el('older').hidden = !data.older;
        el('latest').hidden = !before;
        el('mark').hidden = !data.posts.some(p=>p.unread);
        const posts = chat ? [...data.posts].reverse() : data.posts;
        stream.replaceChildren();
        if (!posts.length) stream.append(node('p',chat ? current ? 'No messages yet. Start the conversation.' :
            'No active team conversation. Released assignments are no longer accessible here.' : 'No announcements yet.'));
        for (const p of posts) {
            const article = node('article','',''+(chat ? (p.mine ? 'mine':'') : 'news'));
            const head = node('div','','cm-row');
            head.append(node('strong',chat ? p.mine ? 'You' : p.by+' · '+p.role : p.audience));
            if (p.unread) head.append(node('span','Unread','cm-new'));
            article.append(head);
            if (!chat) article.append(node('small',p.reference,'cm-ref'));
            article.append(node('p',p.body),node('small',(chat ? '' : (p.mine?'You':p.by)+' · ')+p.time));
            stream.append(article);
        }
        if (el('target')) {
            const old = el('target').value;
            el('target').replaceChildren(new Option('Choose an audience…',''));
            for (const c of data.choices) el('target').add(new Option(c.label,c.target));
            if (data.choices.some(c=>c.target===old)) el('target').value=old;
            el('to').hidden = chat;
        }
        draft(target());
        // A revoked assignment must not leave its text in a draft for a new assignment.
        const allowed = new Set([...data.rooms.map(r=>'chat:'+r.id), ...data.choices.map(c=>c.target)]);
        for (const key of drafts.keys()) if (!allowed.has(key)) drafts.delete(key);
        el('compose').hidden = Boolean(before) || (chat ? !current : role!=='officer' || !data.choices.length);
        if (!chat && role==='officer' && !data.choices.length) setInfo('No eligible audience. Check active assignments, other linked officers or prior local alert recipients.');
        el('label').textContent = chat ? 'Message to this team and its assigned officer' : 'Announcement';
        el('send').textContent = chat ? 'Send message' : 'Publish announcement';
        el('body').hidden = false;
        stream.scrollTop = chat && (first||atEnd) ? stream.scrollHeight : first ? 0 : top;
        signature = change;
    }
    function offline(text) {
        if (ended) return;
        live = false;
        link.title = text;
        if (!root) return;
        el('live').textContent='Updates paused';
        el('alert').textContent=text;
        el('alert').hidden=false;
        controls();
    }
    async function check(force=false) {
        if (ended || document.hidden || writing || (pending && !force)) return;
        pending?.abort();
        const ctrl = pending = new AbortController();
        const timeout = setTimeout(()=>ctrl.abort(),12000);
        const url = new URL(root ? root.dataset.feed : link.dataset.count);
        if (root) {
            url.searchParams.set('tab',tab);
            if (room && tab==='chat') url.searchParams.set('room',room);
            if (before) url.searchParams.set('before',before);
        }
        try {
            const res=await fetch(url,{headers:{Accept:'application/json'},credentials:'same-origin',cache:'no-store',signal:ctrl.signal});
            if (ctrl!==pending || ended) return;
            if (res.redirected || [401,403,419].includes(res.status)) return end();
            if (root && room && res.status===404) {
                el('stream').replaceChildren();
                el('text').value='';
                drafts.delete(scope);
                state=attempt=null;
                count(0);
                return page('chat');
            }
            if (!res.ok) throw new Error();
            const data=await res.json();
            if (ctrl!==pending || ended) return;
            if (data.viewer!==link.dataset.viewer || data.role!==role) return end();
            count(data.unread);
            link.title = label;
            if (root) {
                draw(data);
                el('alert').hidden=true;
                el('live').textContent='Checked '+new Date().toLocaleTimeString('en-GB',{timeZone:'Asia/Colombo'})+' · Every 5 seconds';
                live=true;
                controls();
            }
        } catch {
            if (pending===ctrl) offline('Messages may be out of date. Reconnecting automatically.');
        } finally {
            clearTimeout(timeout);
            if (pending===ctrl) pending=null;
        }
    }
    function uuid() {
        if (crypto.randomUUID) return crypto.randomUUID();
        const b=crypto.getRandomValues(new Uint8Array(16));
        b[6]=(b[6]&15)|64;
        b[8]=(b[8]&63)|128;
        const h=Array.from(b,n=>n.toString(16).padStart(2,'0')).join('');
        return [h.slice(0,8),h.slice(8,12),h.slice(12,16),h.slice(16,20),h.slice(20)].join('-');
    }
    async function post(action,payload) {
        if (!live || writing || ended) return;
        writing=true;
        pending?.abort();
        pending=null;
        controls();
        setInfo('Saving…');
        const ctrl=new AbortController();
        const timer=setTimeout(()=>ctrl.abort(),15000);
        try {
            const res=await fetch(root.dataset[action],{method:'POST',credentials:'same-origin',cache:'no-store',
                signal:ctrl.signal,headers:{Accept:'application/json','Content-Type':'application/json',
                'X-CSRF-TOKEN':el('form').querySelector('[name="_token"]').value},body:JSON.stringify(payload)});
            if (res.redirected || [401,403,419].includes(res.status)) return end();
            if (res.status===404) {
                setInfo('Access changed. Check your assignment.');
                return;
            }
            const result=await res.json();
            if (!res.ok) {
                setInfo(res.status===422 ? result.message : res.status===409 ? 'Request changed. Check your latest messages.' :
                    'Could not save. Check the conversation and retry.');
                return;
            }
            if (action==='send') {
                attempt=null;
                drafts.delete(scope);
                el('text').value='';
                setInfo(result.created ? 'Sent.' : 'Already sent. No duplicate was created.');
                if (tab==='news') { el('target').value='';scope=''; }
                el('stream').scrollTop=tab==='chat' ? el('stream').scrollHeight : 0;
            } else setInfo('Marked as read.');
        } catch {
            setInfo('Save not confirmed. Check the latest messages. Retry unchanged text here to avoid duplicates.');
        } finally {
            clearTimeout(timer);
            writing=false;
            if (!ended) {controls();check(true);}
        }
    }
    if (root) {
        if (el('chat')) el('chat').onclick=()=>page('chat');
        if (el('news')) el('news').onclick=()=>page('news');
        if (el('target')) el('target').onchange=()=>{draft(target());controls();};
        el('text').oninput=controls;
        el('older').onclick=()=>page(tab,room,state.posts.at(-1).id);
        el('latest').onclick=()=>page(tab,room);
        el('mark').onclick=()=>post('read',{ids:state.posts.filter(p=>p.unread).map(p=>p.id)});
        el('form').onsubmit=e=>{
            e.preventDefault();
            const body=el('text').value.trim(), to=target();
            if (!body || !to || writing || !live) return;
            if (tab==='news') {
                const audience=state.choices.find(c=>c.target===to)?.label;
                if (!audience || !confirm('Publish to '+audience+'?\n\n'+body)) return;
            }
            if (!attempt || attempt.target!==to || attempt.body!==body)
                attempt={target:to,body,request_key:uuid(),confirm:tab==='news'};
            post('send',attempt);
        };
    }
    timer=setInterval(()=>check(),5000);
    document.addEventListener('visibilitychange',()=>{if(!document.hidden)check(true);});
    window.addEventListener('dmeas:messages', () => check());
    window.addEventListener('online',()=>check(true));
    window.addEventListener('offline',()=>offline('Offline. Reconnect to send or update messages.'));
    window.addEventListener('pageshow',e=>{if(e.persisted) check(true);});
    check();
})();
