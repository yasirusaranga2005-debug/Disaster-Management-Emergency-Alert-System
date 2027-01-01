'use strict';
// Windows, Node 22+ | No npm dependencies. Launched only by Laravel's local dev command.
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const { execFile } = require('node:child_process');
const { promisify } = require('node:util');
const { createHash } = require('node:crypto');
const { setTimeout: wait } = require('node:timers/promises');

const runFile = promisify(execFile);
const IMAGE = 'ghcr.io/project-osrm/osrm-backend:latest';
const LABEL = 'lk.dmeas.osrm.dev';
const FILES = ['cells', 'cell_metrics', 'geometry', 'partition', 'mldgr', 'properties', 'fileIndex', 'ramIndex'];
// Two fixed reference points on the Sri Lanka road network. No user data used for checks.
const SAMPLE = '/route/v1/driving/80.539459,5.971479;80.548647,5.963724' +
    '?overview=false&radiuses=75;75&steps=false&generate_hints=false';

function validPort(x) {
    return typeof x === 'string' && /^[1-9][0-9]{3,4}$/.test(x) && Number(x) >= 1024 && Number(x) <= 65535;
}
function isLocalPipe(s) {
    return typeof s === 'string' && /^npipe:\/\/\/\/\.\/pipe\/(docker_engine|dockerDesktopLinuxEngine)$/i.test(s);
}
function projectKey(dir) {
    return createHash('sha256').update(dir.toLowerCase()).digest('hex').slice(0, 16);
}
function validDataset(dir) {
    if (!dir || !path.win32.isAbsolute(dir) || !/^[a-z]:[\\/]/i.test(dir)) return false;
    return FILES.every(suffix => {
        try {
            const file = fs.statSync(path.join(dir, 'lk.osrm.' + suffix));
            return file.isFile() && file.size > 0;
        } catch { return false; }
    });
}
function probe(port, timeout = 3500) {
    return new Promise(resolve => {
        // Treat errors other than an explicit connection refusal as an occupied port.
        const req = http.get({
            hostname: '127.0.0.1', port, family: 4, agent: false, path: SAMPLE,
            signal: AbortSignal.timeout(timeout), headers: { Accept: 'application/json' }
        }, res => {
            const chunks = [];
            let size = 0;
            res.on('error', () => resolve('busy'));
            res.on('aborted', () => resolve('busy'));
            if (res.statusCode !== 200) {
                resolve('busy');
                res.destroy();
                return;
            }
            res.on('data', data => {
                size += data.length;
                if (size > 65536) {
                    resolve('busy');
                    res.destroy();
                } else chunks.push(data);
            });
            res.on('end', () => {
                try {
                    const body = JSON.parse(Buffer.concat(chunks).toString('utf8'));
                    const route = body.routes?.[0];
                    if (body.code === 'Ok' && Number.isFinite(route?.distance) && route.distance > 0 &&
                        Number.isFinite(route.duration) && route.duration >= 0) return resolve('ready');
                } catch { /* Not an OSRM reply. */ }
                resolve('busy');
            });
        });
        req.on('error', e => resolve(e.code === 'ECONNREFUSED' ? 'free' : 'busy'));
    });
}

async function docker(args, timeout = 9000) {
    try {
        const result = await runFile('docker.exe', args, {
            shell: false, windowsHide: true, timeout, maxBuffer: 256 * 1024
        });
        return { ok: true, text: result.stdout.trim() };
    } catch (e) {
        return { ok: false, missing: e.code === 'ENOENT', text: String(e.stderr || '') };
    }
}

class Router {
    constructor(port, {
        cli = docker, check = probe, data = validDataset, env = process.env, directory = __dirname,
        platform = process.platform, log = console.log
    } = {}) {
        this.port = port;
        this.cli = cli;
        this.check = check;
        this.data = data;
        this.env = env;
        this.platform = platform;
        this.log = log;
        this.folder = env.LOCALAPPDATA ? path.win32.join(env.LOCALAPPDATA, 'DMEAS-OSRM-LK') : '';
        this.name = 'dmeas-osrm-lk-' + port;
        this.key = projectKey(directory);
        this.owned = null;
        this.attemptedDesktop = false;
        this.closed = false;
    }

    state(message, seconds = 20) {
        if (this.previous !== message) this.log(message);
        this.previous = message;
        return seconds;
    }

    async connect() {
        if (this.platform !== 'win32') {
            this.state('Automatic Docker startup requires Windows. A running local router can still be used.');
            return null;
        }
        if (this.env.DOCKER_HOST && !isLocalPipe(this.env.DOCKER_HOST)) {
            this.state('Non-local DOCKER_HOST. No Docker changes.');
            return null;
        }
        const r = await this.cli(['context', 'inspect']);
        if (!r.ok) {
            this.state(r.missing ? 'Docker CLI missing. Check Docker Desktop and PATH.' :
                'Cannot read the Docker context. Check Docker Desktop. Retrying.');
            return null;
        }
        let host;
        try { host = JSON.parse(r.text)[0].Endpoints.docker.Host; } catch {}
        if (!isLocalPipe(host)) {
            this.state('Select a local Windows Docker Desktop Linux context. No Docker changes.');
            return null;
        }
        // Pin engine operations to the inspected local pipe, even if the active context changes.
        return host;
    }

    engine(host, ...args) {
        return this.cli(['--host', host, ...args], 18000);
    }

    async tick() {
        const result = await this.check(this.port);
        if (this.closed) return 0;
        if (result === 'ready') {
            return this.state('READY | OSRM 127.0.0.1:' + this.port + ' | Sri Lanka route OK' +
                (this.owned ? '' : ' | existing service reused'), 30);
        }
        if (result !== 'free') {
            return this.state('Waiting for a valid local route on port ' + this.port +
                '. If this persists, check for a port conflict. No service stopped.', 10);
        }
        if (!this.data(this.folder)) {
            return this.state('Missing Sri Lanka MLD files. Check %LOCALAPPDATA%\\DMEAS-OSRM-LK. Retrying.', 30);
        }
        const host = await this.connect();
        if (!host || this.closed) return 15;
        const version = await this.engine(host, 'info', '--format', '{{.OSType}}');
        if (this.closed) return 0;
        if (!version.ok) {
            if (!this.attemptedDesktop && this.env.DMEAS_SKIP_DESKTOP_START !== '1') {
                this.attemptedDesktop = true;
                const started = await this.cli(['desktop', 'start', '--detach'], 15000);
                if (started.ok) return this.state('Starting Docker Desktop. Waiting for the engine...', 5);
            }
            return this.state('Waiting for Docker. Open Docker Desktop if needed. Other services can continue.', 10);
        }
        this.attemptedDesktop = true;
        if (version.text !== 'linux') return this.state('Switch Docker Desktop to Linux containers.', 30);
        const image = await this.engine(host, 'image', 'inspect', '--format', '{{.Id}}', IMAGE);
        if (!image.ok) return this.state('Local OSRM image missing. Use the same image that prepared lk.osrm.*.', 30);
        if (this.closed) return 0;
        const result2 = await this.check(this.port);
        if (this.closed || result2 !== 'free') return 2;
        const run = await this.engine(host, 'run', '--detach', '--rm', '--pull=never',
            '--name', this.name, '--label', LABEL + '=' + this.key, '--log-driver', 'none',
            '-p', '127.0.0.1:' + this.port + ':5000', '-v', this.folder + ':/data:ro',
            IMAGE, 'osrm-routed', '--algorithm', 'mld', '/data/lk.osrm');
        if (!run.ok || !/^[0-9a-f]{64}$/.test(run.text)) {
            if (/port.*(allocated|available|bind)|bind.*port|permission.*socket/i.test(run.text))
                return this.state('Cannot bind port ' + this.port + '. Check Windows port reservations and DMEAS_OSRM_PORT.', 30);
            if (/name .*in use|conflict/i.test(run.text))
                return this.state('The container name is in use. Waiting for its route check. Nothing stopped.', 15);
            return this.state('OSRM could not start. Check Docker drive sharing, the image and Sri Lanka files. Retrying.', 30);
        }
        this.owned = { id: run.text, host };
        return this.state('Starting Sri Lanka OSRM. Checking a local route...', 3);
    }

    // During shutdown only the ID returned by our own docker run is eligible.
    // An explicit --stop may also clean a leftover container from this project.
    async stop(explicit = false) {
        this.closed = true;
        if (!explicit && !this.owned) return true;
        const host = explicit ? await this.connect() : this.owned.host;
        if (!host) return false;
        const query = await this.engine(host, 'container', 'ls', '--no-trunc',
            '--filter', 'name=^/' + this.name + '$', '--filter', 'label=' + LABEL + '=' + this.key,
            '--format', '{{.ID}}');
        if (query.ok && !query.text) {
            if (explicit) this.log('No running OSRM container owned by this project.');
            return true;
        }
        if (!query.ok || !/^[0-9a-f]{64}$/.test(query.text) || (!explicit && query.text !== this.owned.id)) {
            this.log('Cannot confirm container ownership. Nothing stopped.');
            return false;
        }
        const r = await this.engine(host, 'stop', '--time', '5', query.text);
        this.log(r.ok ? 'Stopped the DMEAS OSRM container.' : 'Could not stop the DMEAS OSRM container.');
        return r.ok;
    }
}

async function main(args) {
    const [mode, raw] = args;
    if (args.length !== 2 || !['--watch', '--check', '--stop'].includes(mode) || !validPort(raw)) {
        console.error('Usage: node dmeas-osrm.cjs --watch|--check|--stop PORT (1024-65535)');
        return 2;
    }
    const port = Number(raw);
    if (mode === '--check') {
        const status = await probe(port);
        console.log(status === 'ready' ? 'PASS | OSRM 127.0.0.1:' + port + ' | Sri Lanka route OK' :
            status === 'free' ? 'OFFLINE | No listener on 127.0.0.1:' + port :
            'CHECK | Port ' + port + ' did not return a valid Sri Lanka route.');
        return status === 'ready' ? 0 : 1;
    }
    const router = new Router(port);
    if (mode === '--stop') return await router.stop(true) ? 0 : 1;
    const cancel = new AbortController();
    const close = () => { router.closed = true; cancel.abort(); };
    for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP', 'SIGBREAK']) process.on(signal, close);
    try {
        while (!router.closed) {
            let seconds;
            try { seconds = await router.tick(); }
            catch { seconds = router.state('OSRM startup check failed. Retrying in 30 seconds.', 30); }
            if (!router.closed) await wait(seconds * 1000, null, {signal: cancel.signal}).catch(() => {});
        }
    } finally { await router.stop(); }
    return 0;
}
module.exports = { Router, validPort, probe, isLocalPipe, validDataset, IMAGE, SAMPLE, LABEL };
if (require.main === module) {
    main(process.argv.slice(2)).then(code => { process.exitCode = code; }).catch(() => {
        console.error('OSRM check failed. Verify the local Docker settings.');
        process.exitCode = 1;
    });
}
