// Local, one-shot diagnostic. No browser storage, console logging or third-party scripts.
(() => {
    'use strict';
    const root=document.querySelector('#live');
    const {channel,key,port}=root.dataset;
    const token=document.querySelector('meta[name="csrf-token"]').content;
    const rows=[...root.querySelectorAll('li')];
    const button=document.querySelector('#run');
    const state=document.querySelector('#state');
    const note=document.querySelector('#note');
    let cancel=null;
    function row(i,status,label) {
        const item=rows[i];
        item.dataset.state=status;
        item.querySelector('b').textContent=label;
        item.querySelector('.dot').textContent=status==='pass'?'✓':status==='fail'?'!':String(i+1);
    }
    button.disabled=false;
    button.addEventListener('click',()=>{
        if (cancel) return;
        button.disabled=true;
        button.textContent='Checking…';
        state.textContent='Running';
        root.dataset.state=state.dataset.state='active';
        note.textContent='Keep this tab open while the test runs.';
        rows.forEach((_,i)=>row(i,'','Waiting'));
        const controller=new AbortController();
        let socket, index=0, stage='connect', timer, expected;
        const delivered=new Set();
        function end(pass,msg) {
            if(stage==='done') return;
            stage='done';
            clearTimeout(timer);
            controller.abort();
            if(socket) socket.close();
            row(index,pass?'pass':'fail',pass?'Passed':'Stopped');
            root.dataset.state=state.dataset.state=pass?'pass':'fail';
            state.textContent=pass?'PASS':'Stopped';
            note.textContent=msg;
            button.disabled=false;
            button.textContent='Run again';
            cancel=null;
        }
        cancel=()=>end(false,'The connection closed. Run the test again when you are ready.');
        function step(i,ms,message) {
            if(i>0) row(i-1,'pass','Passed');
            index=i;
            row(i,'active','Checking');
            clearTimeout(timer);
            timer=setTimeout(()=>end(false,message),ms);
        }
        function match() {
            if(stage==='receipt' && expected && delivered.has(expected)) {
                end(true,'The private receipt matched. This test connection is now closed.');
            }
        }
        async function post(url,body) {
            const response=await fetch(url,{
                method:'POST',mode:'same-origin',credentials:'same-origin',redirect:'error',
                cache:'no-store',signal:controller.signal,
                headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':token},
                body:JSON.stringify(body)
            });
            if(!response.ok){
                end(false,({
                    401:'Sign in again and reopen this page.',
                    403:'Access denied. Check your account and reload this page.',
                    419:'The session expired. Reload the page.',
                    429:'Too many checks. Wait a minute before trying again.',
                    503:'Check the local queue, database and Reverb settings.'
                })[response.status] || 'Request failed (HTTP '+response.status+'). Check the local server.');
                return null;
            }
            return response.json();
        }
        step(0,10000,'No connection. Check that Reverb is running.');
        try {
            if(location.protocol!=='http:' || !['127.0.0.1','localhost'].includes(location.hostname)
                || !/^[0-9]{1,5}$/.test(port) || !key) throw new Error();
            socket=new WebSocket('ws://127.0.0.1:'+port+'/app/'+encodeURIComponent(key)+'?protocol=7&client=js&version=8.6.0');
        } catch { end(false,'Use the local HTTP demo with Reverb running.'); return; }
        socket.onerror=socket.onclose=()=>end(false,'Connection lost. Check Reverb and run the test again.');
        socket.onmessage=async ({data})=>{
            if(stage==='done') return;
            try {
                const msg=JSON.parse(data);
                if(msg.event==='pusher:error'||msg.event==='pusher:subscription_error') {
                    end(false,'Reverb declined this connection or subscription. Check local settings.');return;
                }
                if(msg.event==='pusher:ping') {socket.send(JSON.stringify({event:'pusher:pong',data:{}}));return;}
                const decode=()=>typeof msg.data==='string'?JSON.parse(msg.data):msg.data;
                if(stage==='connect' && msg.event==='pusher:connection_established'){
                    const id=decode().socket_id;
                    if(typeof id!=='string'||!/^\d{1,24}\.\d{1,24}$/.test(id)) throw new Error();
                    stage='auth';
                    step(1,15000,'Authorization timed out. Check the Laravel server.');
                    const reply=await post('/broadcasting/auth',{socket_id:id,channel_name:channel});
                    if(stage!=='auth') return;
                    if(!reply || typeof reply.auth!=='string' || !reply.auth.startsWith(key+':')) {
                        end(false,'Channel authorization was not confirmed. Check BROADCAST_CONNECTION.');return;
                    }
                    stage='subscribe';
                    step(2,10000,'Reverb did not confirm the private subscription.');
                    socket.send(JSON.stringify({event:'pusher:subscribe',data:{channel,auth:reply.auth}}));
                    return;
                }
                if(msg.channel!==channel) return;
                if(stage==='subscribe' && msg.event==='pusher_internal:subscription_succeeded'){
                    stage='queue';
                    step(3,15000,'The test job was not confirmed. Check the local server.');
                    const reply=await post('/live-check/probe',{page:channel});
                    if(stage!=='queue') return;
                    if(typeof reply?.receipt!=='string'||!/^[0-9a-f]{32}$/.test(reply.receipt)) throw new Error();
                    expected=reply.receipt;
                    stage='receipt';
                    step(4,45000,'No matching receipt. Check the dmeas-live worker and Reverb.');
                    match();
                    return;
                }
                if((stage==='queue'||stage==='receipt') && msg.event==='dmeas.live.check'){
                    const value=decode()?.receipt;
                    if(typeof value==='string'&&/^[0-9a-f]{32}$/.test(value)){
                        if(delivered.size>32) delivered.clear();
                        delivered.add(value);
                        match();
                    }
                }
            } catch { end(false,'Check the connection and sign-in session. Reload the page before retrying.'); }
        };
    });
    window.addEventListener('pagehide',()=>cancel?.());
    window.addEventListener('offline',()=>cancel?.());
})();
