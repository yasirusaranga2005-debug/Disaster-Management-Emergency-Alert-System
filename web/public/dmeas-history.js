(() => {
    'use strict';
    const root = document.getElementById('ih');
    if (!root) return;
    const el = name => document.getElementById('ih-' + name);
    const form = el('form'), dialog = el('dialog'), live = el('live');
    const url = new URL(root.dataset.url, location.href);
    if (url.origin !== location.origin) return;
    let busy = false, stopped = false, polling = null, draft = null, conflict = false;
    let current = form ? JSON.parse(form.dataset.values) : null;
    let version = form ? Number(form.dataset.version) : null;
    let revision = form ? Number(form.dataset.revision) : null;
    let key = form?.dataset.key;
    let stamp = root.dataset.stamp;
    let awaitingRefresh = false;
    let lastList = '';
    function note(id, message = '') {
        el(id).textContent = message;
        el(id).hidden = !message;
    }
    function deny() {
        stopped = true;
        dialog?.close();
        root.replaceChildren();
        const info = document.createElement('p');
        info.setAttribute('role','alert');
        info.textContent = 'Access changed. Sign in again and reopen Incident history.';
        root.append(info);
    }
    function pause() {
        if (stopped) return;
        live.textContent = 'Updates paused';
        live.classList.add('ih-paused');
        note('warning','The server could not be reached. Displayed records may be out of date. Retrying automatically.');
    }
    function wording() {
        const value = el('value'), field = el('field');
        el('before').textContent = current[field.value] ?? 'Not supplied';
        value.maxLength = Number(field.selectedOptions[0].dataset.max);
        el('limit').textContent = value.value.length + ' / ' + value.maxLength;
    }
    function requireReview() {
        conflict = true;
        dialog.close();
        draft = null;
        el('review').disabled = true;
        el('rebase').hidden = false;
        note('message','Another change was saved. Your draft is still here. Check the current wording before continuing.');
    }
    function apply(data) {
        if (!form) {
            const list = el('list');
            if (data.html !== lastList && !list.contains(document.activeElement)) {
                list.innerHTML = data.html;
                lastList = data.html;
            }
            return;
        }
        if (!data.html) return;
        const changed = version !== data.version || revision !== data.revision;
        const wasOpen = el('status')?.open;
        el('record').innerHTML = data.html;
        if (wasOpen) el('status').open = true;
        stamp = data.stamp;
        version = data.version;
        revision = data.revision;
        current = data.current;
        if (changed) {
            key = data.key;
            if (dialog.open || el('value').value || el('reason').value) requireReview();
        }
        if (awaitingRefresh) {
            awaitingRefresh = false;
            if (!conflict) el('review').disabled = false;
            el('reload').hidden = true;
        }
        wording();
    }
    async function poll() {
        if (stopped || busy || polling || document.hidden) return;
        if (!navigator.onLine) { pause(); return; }
        const controller = new AbortController();
        polling = controller;
        const timeout = setTimeout(()=>controller.abort(),9000);
        const headers = {'Accept':'application/json'};
        if (stamp) headers['X-History-Version'] = stamp;
        try {
            const response = await fetch(url,{credentials:'same-origin',mode:'same-origin',cache:'no-store',
                redirect:'manual',headers,signal:controller.signal});
            if (stopped || busy || document.hidden || polling !== controller) return;
            if (response.type==='opaqueredirect' || [401,403,404,419].includes(response.status)) return deny();
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (stopped || busy || document.hidden || polling !== controller) return;
            if (data.viewer !== root.dataset.viewer || (form && data.reference !== root.dataset.reference)) return deny();
            apply(data);
            note('warning');
            live.classList.remove('ih-paused');
            live.textContent = 'Live · Every 5 seconds';
        } catch {
            if (!busy && !document.hidden && polling===controller) pause();
        } finally {
            clearTimeout(timeout);
            if (polling===controller) polling = null;
        }
    }
    async function save() {
        if (stopped || busy || conflict || !draft || !dialog.open) return;
        busy = true;
        polling?.abort();
        polling = null;
        const pending = draft;
        dialog.close();
        note('message','Saving…');
        const controls = [el('review'),el('field'),el('value'),el('reason')];
        controls.forEach(item=>item.disabled = true);
        const controller = new AbortController();
        const timeout = setTimeout(()=>controller.abort(),12000);
        let saved = false;
        try {
            const response = await fetch(form.action,{
                method:'POST', credentials:'same-origin',mode:'same-origin',redirect:'manual',
                signal:controller.signal,cache:'no-store',
                headers:{'Content-Type':'application/json','Accept':'application/json',
                    'X-CSRF-TOKEN':form.querySelector('[name="_token"]').value},
                body:JSON.stringify(pending)
            });
            if (response.type==='opaqueredirect' || [401,403,404].includes(response.status)) return deny();
            if (response.status===419) {
                note('message','Session expired. Reload this record before continuing.');
                el('reload').hidden = false;
                return;
            }
            if (response.status===409) {
                stamp = '';
                requireReview();
                return;
            }
            if (response.status===429) {note('message','Too many attempts. Wait a minute and check history.');return;}
            const result = await response.json();
            if (response.status===422) {
                note('message',Object.values(result.errors || {}).flat()[0] || 'Check the wording and reason.');
                return;
            }
            if (!response.ok || typeof result.created!=='boolean') throw new Error();
            saved = true;
            awaitingRefresh = true;
            note('message');
            el('value').value = '';
            el('reason').value = '';
            el('reload').hidden = false;
            note('saved',result.created ? 'Correction #'+result.version+' saved. The original is preserved.'
                : 'Correction #'+result.version+' is already in the history.');
            el('saved').scrollIntoView({block:'nearest'});
            stamp = '';
            if (Number(url.searchParams.get('part'))>1) {
                location.replace(el('reload').href+'#ih-ledger');
            }
        } catch {
            note('message','Save not confirmed. Check history when reconnected. Retry the same wording and reason only if needed.');
        } finally {
            clearTimeout(timeout);
            busy = false;
            draft = null;
            controls.forEach(item=>item.disabled = false);
            el('review').disabled = conflict || saved;
            await poll();
        }
    }
    if (form && dialog.showModal) {
        form.hidden = false;
        const value=el('value'), reason=el('reason'), field=el('field');
        let chosen = field.value;
        wording();
        field.addEventListener('change',()=>{
            if (value.value && !window.confirm('Discard the draft wording and switch fields?')) {
                field.value=chosen;return;
            }
            chosen=field.value;
            value.value=''; reason.value='';
            if (!conflict) note('message');
            wording();
        });
        value.addEventListener('input',wording);
        el('cancel').addEventListener('click',()=>dialog.close());
        el('save').addEventListener('click',save);
        el('rebase').addEventListener('click',()=>{
            if (!stamp) {note('message','Wait for the latest record or reload the page.');el('reload').hidden=false;poll();return;}
            conflict=false;
            el('rebase').hidden=true;
            el('review').disabled=false;
            note('message');
            wording();
            value.focus();
        });
        form.addEventListener('submit',event=>{
            event.preventDefault();
            if (busy || stopped || conflict || awaitingRefresh) return;
            note('saved'); note('message');
            const text = value.value.trim(), why = reason.value.trim();
            if (!text || !why) {note('message','Enter both the corrected wording and the reason.');return;}
            if (text === (current[field.value] || '').replace(/\r\n?/g,'\n').trim()) {
                note('message','Enter wording different from the current value.');return;
            }
            if (field.value!=='description' && /[\r\n]/.test(text)) {
                note('message','Use a single line for this field.');return;
            }
            draft = {field:field.value,value:text,reason:why,version,revision,key};
            el('preview-field').textContent = field.selectedOptions[0].textContent;
            el('preview-before').textContent = current[field.value] ?? 'Not supplied';
            el('preview-after').textContent = text;
            el('preview-reason').textContent = why;
            dialog.showModal();
        });
    }
    live.hidden = false;
    live.textContent = 'Live · Every 5 seconds';
    window.addEventListener('offline',pause);
    window.addEventListener('online',poll);
    window.addEventListener('pageshow',e=>{if (e.persisted) location.reload();});
    document.addEventListener('visibilitychange',()=>{if (document.hidden) polling?.abort(); else poll();});
    setInterval(poll,5000);
})();
