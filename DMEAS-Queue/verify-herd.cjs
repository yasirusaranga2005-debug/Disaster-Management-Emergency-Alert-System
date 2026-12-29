// Local test only. Node 24. No dependency downloads and no printing of .env or channel contents.
'use strict';
const { readFileSync, existsSync, statSync } = require('node:fs');
const { parseEnv } = require('node:util');
const { isAbsolute, basename, join } = require('node:path');
const { homedir } = require('node:os');
const { spawn } = require('node:child_process');
const { randomBytes } = require('node:crypto');
function fail(text) { console.error('STOP | ' + text); process.exit(1); }
if (!existsSync('artisan') || !existsSync('.env')) fail('Open PowerShell in the Laravel web folder.');
if (typeof WebSocket === 'undefined' || !parseEnv) fail('Use Node 24.');
// Run from the Laravel web directory. No changes to PATH, .env or installed tools.
const args=process.argv.slice(2);
const socketOnly=args.length===1 && args[0]==='--socket-only';
const explicit=args.length===2 && args[0]==='--php';
if (args.length && !socketOnly && !explicit) fail('Use --php "absolute-path-to-php.exe", --socket-only or no options.');
const windows=process.platform==='win32';
const herd=join(homedir(), '.config', 'herd', 'bin', 'php85', 'php.exe');
const useHerd=windows && !explicit && existsSync(herd);
const php=explicit?args[1]:useHerd?herd:windows?'php.exe':'php';
if (!socketOnly && (explicit || useHerd)) {
    if (!isAbsolute(php) || (windows && basename(php).toLowerCase()!=='php.exe'))
        fail('Specify the full path to php.exe, not a .bat or .cmd launcher.');
    try {
        if (!statSync(php).isFile()) fail('The PHP path is not a file.');
    } catch { fail('The selected PHP file is missing or inaccessible. Check the PHP_BINARY path.'); }
    console.log(useHerd?'PHP | Herd php85/php.exe':'PHP | Explicit executable');
}
let env;
try { env = parseEnv(readFileSync('.env','utf8')); } catch { fail('Cannot read local configuration.'); }
const port = Number(env.REVERB_SERVER_PORT);
if (env.APP_ENV !== 'local' || env.REVERB_HOST !== '127.0.0.1' || env.REVERB_SERVER_HOST !== '127.0.0.1'
    || env.REVERB_SCHEME !== 'http' || !Number.isInteger(port) || port < 1 || port > 65535
    || port !== Number(env.REVERB_PORT) || !env.REVERB_APP_KEY) {
    fail('Check APP_ENV=local and local Reverb settings. Both addresses must be 127.0.0.1 and ports must match.');
}
const probe = randomBytes(16).toString('hex');
const channel = 'dmeas-probe-' + probe;
const url = 'ws://127.0.0.1:' + port + '/app/' + encodeURIComponent(env.REVERB_APP_KEY)
    + '?protocol=7&client=js&version=8.6.0';
const ws = new WebSocket(url);
let state = 'connect', expected, received, timer;
function timeout(ms, message) { clearTimeout(timer); timer=setTimeout(()=>fail(message),ms); }
timeout(8000,'No Reverb handshake. Check the server and port.');
function complete() {
    if (!expected || !received) return;
    if (received !== expected) fail('The event did not match the queued probe.');
    clearTimeout(timer);
    console.log('PASS | Database queue -> worker -> Reverb -> WebSocket');
    state='done';
    ws.close();
    setTimeout(()=>process.exit(0),300).unref();
}
function dispatch() {
    state='dispatch';
    timeout(45000,'No matching receipt. Check the [queue] and [reverb] output. Late probes expire automatically.');
    function launchFailed(error) {
        const code=/^[A-Z0-9_]+$/.test(error?.code||'')?error.code:'UNKNOWN';
        fail('Cannot start PHP (' + code + '). Check the executable with php -r "echo PHP_BINARY;" and pass its full path using --php.');
    }
    let child;
    try {
        child=spawn(php,['artisan','dmeas:queue-check','--probe='+probe,'--no-ansi','--no-interaction'],
        {shell:false,windowsHide:true,timeout:20000,stdio:['ignore','pipe','ignore']});
    } catch (error) { return launchFailed(error); }
    let text='';
    child.stdout.on('data',part=>{ if(text.length<8192) text+=part; });
    child.once('error',launchFailed);
    child.on('close',(status,signal)=>{
        if (signal) fail('PHP stopped before confirmation. Check the queue output before retrying.');

        const match=text.match(/^DMEAS_QUEUED=([0-9a-f]{32})\s*$/m);
        if(status!==0 || !match) {
            const db=text.match(/Database check failed \(([0-9]{1,5})\)/);
            fail('PHP started but queue submission was not confirmed (exit '+status+(db?', database '+db[1]:'')+'). Run php artisan dmeas:queue-check with the same PHP executable.');
        }
        expected=match[1];
        console.log('QUEUED | dmeas-live');
        complete();
    });
}
ws.onerror=()=>{ if(state!=='done') fail('Reverb is unavailable. Run composer run dev and check the port.'); };
ws.onclose=()=>{ if(state!=='done') fail('Reverb closed before confirmation.'); };
ws.onmessage=({data})=>{
    let m;
    try { m=JSON.parse(data); } catch { return fail('Unexpected WebSocket response.'); }
    if (m.event==='pusher:error') return fail('Reverb rejected the connection. Check the app configuration.');
    if (m.event==='pusher:ping') { ws.send(JSON.stringify({event:'pusher:pong',data:{}})); return; }
    if (state==='connect' && m.event==='pusher:connection_established') {
        state='subscribe';
        console.log('WebSocket OK');
        timeout(8000,'The temporary channel was not confirmed.');
        ws.send(JSON.stringify({event:'pusher:subscribe',data:{channel}}));
        return;
    }
    if (m.channel!==channel) return;
    if (state==='subscribe' && m.event==='pusher_internal:subscription_succeeded') {
        if (socketOnly) {
            clearTimeout(timer);
            state='done';
            console.log('Subscription OK | No job sent');
            ws.close();
            setTimeout(()=>process.exit(0),300).unref();
            return;
        }
        dispatch();
        return;
    }
    if (state==='dispatch' && m.event==='dmeas.queue.probe') {
        try {
            const value=typeof m.data==='string'?JSON.parse(m.data):m.data;
            if (typeof value?.receipt!=='string' || !/^[0-9a-f]{32}$/.test(value.receipt)) return;
            received=value.receipt;
        } catch { return; }
        complete();
    }
};
