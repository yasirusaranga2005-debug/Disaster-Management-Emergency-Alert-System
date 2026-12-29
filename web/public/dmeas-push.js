(() => {
    'use strict';
    const box=document.getElementById('bp');
    if (!box) return;
    const el=id=>document.getElementById('bp-'+id);
    const {feed,worker,viewer,token}=box.dataset;
    const scope=new URL('/alerts/push-scope/',location.origin).href;
    const can=window.isSecureContext && 'serviceWorker' in navigator && 'PushManager' in window
        && 'Notification' in window && !!crypto.subtle && new URL(worker,location.href).origin===location.origin;
    let busy=false, current=null, checkTimer, ended=false;
    const buttons=['enable','stop','test','retry'];
    function text(name,value){
        el(name).hidden=!value;
        el(name).textContent=value || '';
    }
    function show(badge,message,...actions) {
        text('badge',badge);
        el('badge').classList.toggle('is-on',badge==='On');
        text('status',message);
        for(const id of buttons) el(id).hidden=!actions.includes(id);
    }
    function bytes(key) {
        const str=key.replace(/-/g,'+').replace(/_/g,'/');
        return Uint8Array.from(atob(str+'='.repeat((4-str.length%4)%4)),c=>c.charCodeAt(0));
    }
    async function digest(url) {
        const hash=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(url));
        return Array.from(new Uint8Array(hash),b=>b.toString(16).padStart(2,'0')).join('');
    }
    async function request(action='',data={}) {
        const opts={credentials:'same-origin',mode:'same-origin',redirect:'manual',cache:'no-store',headers:{Accept:'application/json'}};
        if(action){
            opts.method='POST';
            opts.headers['Content-Type']='application/json';
            opts.headers['X-CSRF-TOKEN']=token;
            opts.body=JSON.stringify(data);
        }
        const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),12000);
        try {
            const r=await fetch(feed+(action?'/'+action:''),{...opts,signal:controller.signal});
            if(r.type==='opaqueredirect' || [401,403,419].includes(r.status)) {ended=true;throw Error();}
            if(!r.ok) throw Object.assign(Error(),{code:r.status});
            const result=await r.json();
            if(!action && result.viewer!==viewer){ended=true;throw Error();}
            return result;
        } finally {clearTimeout(timer);}
    }
    async function registration() {
        if(!can) return null;
        const reg=await navigator.serviceWorker.getRegistration(scope);
        return reg?.scope===scope ? reg : null;
    }
    async function unsubscribe() {
        const reg=await registration();
        const old=await reg?.pushManager.getSubscription();
        if(old) await old.unsubscribe();
        for(const n of await reg?.getNotifications() || []) n.close();
    }
    async function sync() {
        clearTimeout(checkTimer);
        current=await request();
        text('test-status','');
        const stop=current.registered?['stop']:[];
        if(!can) return show('Unavailable','Use a browser with Web Push on HTTPS or a supported local development address. Your inbox still works.',...stop,'retry');
        if(!current.key) return show('Off','The server has not enabled device notifications. Your in-app alerts still work.',...stop,'retry');
        if(Notification.permission==='denied'){
            if(current.registered) await request('stop');
            return show('Blocked','Notifications are blocked. Change site permissions if you want to opt in. Your inbox is unchanged.','retry');
        }
        const reg=await registration(), sub=await reg?.pushManager.getSubscription();
        if(current.on && sub && Notification.permission==='granted' && await digest(sub.endpoint)===current.hash){
            show('On','Generic reminders until '+current.until+' (Sri Lanka) or sign-out. Keep the browser available.','test','stop');
            const waiting=['queued','retry','sending'].includes(current.test);
            if(waiting) {
                el('test').hidden=true;
                checkTimer=setTimeout(()=>run(sync),5000);
            }
            text('test-status',({
                queued:'Test queued. Close the DMEAS tab now. Allow at least 15 seconds plus a scheduler check.',
                sending:'Sending the test…',retry:'Temporary delivery problem. Another attempt is scheduled.',
                accepted:'Test accepted by the push provider. Check this device for the notification.',
                failed:'Test could not be sent. Check the server and try again.',
                expired:'Test expired. Check the scheduler before retrying.',
                skipped:'Test skipped. Check your subscription.'
            })[current.test]);
        } else if(current.registered){
            show('Check','This browser and the server no longer match. Turn off, then enable again.','stop','retry');
        } else {
            show('Off','Get a generic reminder even when this tab is closed. Enable for 24 hours on a personal device. Your browser may ask for permission.','enable');
        }
    }
    async function enable() {
        if(await Notification.requestPermission()!=='granted') return sync();
        const reg=await navigator.serviceWorker.register(worker,{scope,updateViaCache:'none'});
        const active=reg.installing || reg.waiting || reg.active;
        if(!active) throw Error();
        if(active.state!=='activated'){
            await new Promise((resolve,reject)=>{
                const timer=setTimeout(()=>reject(Error()),14000);
                active.addEventListener('statechange',()=>{
                    if(active.state==='activated'){clearTimeout(timer);resolve();}
                    if(active.state==='redundant'){clearTimeout(timer);reject(Error());}
                });
            });
        }
        const old=await reg.pushManager.getSubscription();
        if(old) await old.unsubscribe();
        const sub=await reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:bytes(current.key)});
        const {endpoint,keys}=sub.toJSON();
        try {await request('subscribe',{endpoint,keys,consent:true});}
        catch(e) {if([409,422,429].includes(e.code)) await sub.unsubscribe();throw e;}
        await sync();
    }
    async function run(fn) {
        if(busy || ended) return;
        busy=true;
        text('error','');
        buttons.forEach(id=>el(id).disabled=true);
        try {await fn();}
        catch(e) {
            if(ended) {
                clearTimeout(checkTimer);text('test-status','');
                show('Paused','Your account session changed. Reload and sign in again.');
            } else {
                el('retry').hidden=false;
                text('error',({
                    422:'This subscription format or provider is unsupported. Try a regular Chrome or Firefox window.',
                    409:'Registration changed. Check again before enabling.',
                    429:'Too many requests or devices. Wait before trying again.',
                    503:'Device notifications are unavailable. In-app updates still work.'
                })[e.code] || 'Unable to confirm. Check your connection, site permissions and browser support, then check again.');
            }
        } finally {
            busy=false;
            buttons.forEach(id=>el(id).disabled=false);
        }
    }
    el('enable').onclick=()=>run(enable);
    el('test').onclick=()=>run(async()=>{await request('test');await sync();});
    el('stop').onclick=()=>run(async()=>{await request('stop');try{await unsubscribe();}finally{await sync();}});
    el('retry').onclick=()=>run(sync);
    window.addEventListener('online',()=>run(sync));
    document.addEventListener('visibilitychange',()=>{if(!document.hidden)run(sync);});
    window.addEventListener('pageshow',e=>{if(e.persisted)run(sync);});
    box.hidden=false;
    run(sync);
})();
