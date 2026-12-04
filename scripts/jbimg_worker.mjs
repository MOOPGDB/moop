// MOOP gene-page track picture worker -- drains the jbimg queues and draws each request with
// jb2export (@jbrowse/img). Installed by scripts/install_jbrowse_cli.sh as
// /usr/local/lib/jbrowse-cli/moop/jbimg_worker.mjs and run by the moop-jbimg systemd service,
// which a .path unit starts whenever a request lands in a queue.
//
// WHY A SEPARATE SERVICE (2026-12-04): jb2export needs executable memory -- JBrowse 4.3 reads
// bigWig, bgzip and BAM through WebAssembly, and so does Node's own fetch (undici). SELinux denies
// php-fpm executable memory (httpd_execmem off), and the JBrowse CLI's workaround, node --jitless,
// switches WebAssembly OFF: every track then draws "Error: fetch failed". Rather than grant
// execmem to the whole web server, this one sandboxed service (systemd, not httpd_t) draws.
//
// PROTOCOL (one directory per site: {cache_path}/jbimg-queue/, written by lib/jbimg.php):
//   <id>.req          request (JSON), renamed into place whole by PHP:
//                     {assembly, loc, width, format: "svg"|"png", config: {...}, session: {...}}
//   <id>.work         claimed by this worker (renamed from .req -- two workers never share one)
//   <id>.out.svg|png  the picture (renamed into place whole)
//   <id>.done         {ok, error, ms} (JSON) -- written LAST; PHP waits for this file
// The .path unit watches *.req ONLY: a pattern that also matched results waiting for PHP would
// re-start the service in a loop until systemd gave up on it.
// PHP deletes .out/.done when it has read them; anything left over 10 minutes (PHP gave up,
// worker died) is swept here, so a queue can never fill up with leftovers.
//
// A failed track does NOT fail jb2export: it exits 0 and draws the error as red text -- with the
// track's full URL, signed token included. So any drawn "Error:" makes the result ok:false, the
// picture is withheld, and tokens are cut out of the reported message.
//
// Sites and the paths each may read: /etc/moop-jbimg.json, written by the installer.
//   {"queues": [{"site": "moop", "queue": "/var/www/moop-cache/jbimg-queue",
//                "roots": ["/var/www/html/moop/organisms"]}]}
// A request may only name local files under its site's roots or its own queue directory.

import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { spawn } from 'node:child_process';

const SITES_FILE = process.env.MOOP_JBIMG_SITES || '/etc/moop-jbimg.json';
const JB2EXPORT  = process.env.MOOP_JB2EXPORT
    || '/usr/local/lib/jbrowse-cli/lib/node_modules/@jbrowse/img/esm/bin.js';
const RENDER_TIMEOUT_MS = 45_000;       // one picture; a normal one takes 3-5 s
const STALE_MS          = 10 * 60_000;  // leftovers older than this are swept
const MAX_PASSES        = 200;          // drain loop bound -- the service always ends
const ID_RE   = /^[a-f0-9]{16,64}$/;
const LOC_RE  = /^[A-Za-z0-9_.|:-]{1,200}:\d{1,12}-\d{1,12}$/;

function log(msg) { process.stdout.write(`${new Date().toISOString()} ${msg}\n`); }

function loadSites() {
    const conf = JSON.parse(fs.readFileSync(SITES_FILE, 'utf8'));
    return (conf.queues || []).filter(q => q && typeof q.queue === 'string' && fs.existsSync(q.queue));
}

// Remove signed tokens from anything we report (error text can carry a full track URL).
function scrub(text) {
    return String(text).replace(/(token=)[^&\s"'<]+/gi, '$1…').slice(0, 500);
}

// Write a file so a reader never sees half of it.
function writeWhole(file, data) {
    const part = `${file}.part`;
    fs.writeFileSync(part, data, { mode: 0o660 });
    fs.renameSync(part, file);
}

// Every localPath in the config must resolve inside one of the allowed roots.
function checkLocalPaths(node, roots, where = 'config') {
    if (Array.isArray(node)) { node.forEach((v, i) => checkLocalPaths(v, roots, `${where}[${i}]`)); return; }
    if (!node || typeof node !== 'object') return;
    for (const [k, v] of Object.entries(node)) {
        if (k === 'localPath') {
            if (typeof v !== 'string') throw new Error(`${where}.localPath is not a string`);
            let real;
            try { real = fs.realpathSync(v); } catch { throw new Error(`file not found: ${path.basename(v)}`); }
            if (!roots.some(r => real === r || real.startsWith(r + path.sep))) {
                throw new Error(`file outside this site's data: ${path.basename(v)}`);
            }
        } else {
            checkLocalPaths(v, roots, `${where}.${k}`);
        }
    }
}

function validate(req, roots) {
    if (!req || typeof req !== 'object') throw new Error('request is not an object');
    if (typeof req.assembly !== 'string' || !/^[A-Za-z0-9_.-]{1,100}$/.test(req.assembly)) throw new Error('bad assembly');
    if (typeof req.loc !== 'string' || !LOC_RE.test(req.loc)) throw new Error('bad loc');
    const width = Number.isInteger(req.width) ? req.width : 1000;
    if (width < 200 || width > 3000) throw new Error('bad width');
    const format = req.format === 'png' ? 'png' : 'svg';
    if (!req.config || typeof req.config !== 'object') throw new Error('no config');
    if (!req.session || typeof req.session !== 'object') throw new Error('no session');
    checkLocalPaths(req.config, roots);
    checkLocalPaths(req.session, roots, 'session');
    return { width, format };
}

function runJb2export(args, timeoutMs) {
    return new Promise((resolve) => {
        const child = spawn(process.execPath, [JB2EXPORT, ...args], { stdio: ['ignore', 'pipe', 'pipe'] });
        let err = '';
        child.stdout.on('data', () => {});
        child.stderr.on('data', d => { if (err.length < 20_000) err += d; });
        const timer = setTimeout(() => child.kill('SIGKILL'), timeoutMs);
        child.on('close', (code, signal) => {
            clearTimeout(timer);
            resolve({ code, signal, err });
        });
    });
}

async function renderOne(q, id, roots) {
    const qdir = q.queue;
    const work = path.join(qdir, `${id}.work`);
    const started = Date.now();
    let result;
    const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'jbimg-'));
    try {
        const req = JSON.parse(fs.readFileSync(work, 'utf8'));
        const { width, format } = validate(req, roots);
        const cfg = path.join(tmp, 'config.json');
        const ses = path.join(tmp, 'session.json');
        const out = path.join(tmp, `out.${format}`);
        fs.writeFileSync(cfg, JSON.stringify(req.config));
        fs.writeFileSync(ses, JSON.stringify(req.session));
        const r = await runJb2export(['--config', cfg, '--session', ses, '--assembly', req.assembly,
            '--loc', req.loc, '--width', String(width), '--out', out], RENDER_TIMEOUT_MS);
        if (r.signal) throw new Error(`took longer than ${RENDER_TIMEOUT_MS / 1000} s`);
        if (r.code !== 0 || !fs.existsSync(out)) {
            const line = r.err.split('\n').find(l => /Error/.test(l)) || r.err.split('\n')[0] || `exit ${r.code}`;
            throw new Error(line.trim());
        }
        const data = fs.readFileSync(out);
        if (format === 'svg') {
            // A track that failed is drawn as red "Error: ..." text, exit status 0.
            const m = data.toString('utf8').match(/>(Error:[^<]*)</);
            if (m) throw new Error(`a track failed: ${m[1]}`);
        }
        if (data.length < 100) throw new Error('empty picture');
        writeWhole(path.join(qdir, `${id}.out.${format}`), data);
        result = { ok: true, ms: Date.now() - started };
    } catch (e) {
        result = { ok: false, error: scrub(e.message || e), ms: Date.now() - started };
    } finally {
        fs.rmSync(tmp, { recursive: true, force: true });
        fs.rmSync(work, { force: true });   // holds signed URLs -- never keep it
    }
    writeWhole(path.join(qdir, `${id}.done`), JSON.stringify(result));
    log(`${q.site || qdir} ${id} ${result.ok ? 'ok' : 'FAILED: ' + result.error} ${result.ms} ms`);
}

function sweep(qdir) {
    const now = Date.now();
    for (const f of fs.readdirSync(qdir)) {
        if (!/\.(req|work|done|part|svg|png)$/.test(f)) continue;
        const p = path.join(qdir, f);
        try {
            if (now - fs.statSync(p).mtimeMs > STALE_MS) { fs.rmSync(p, { force: true }); log(`swept ${p}`); }
        } catch { /* gone already */ }
    }
}

async function main() {
    const sites = loadSites();
    for (const q of sites) sweep(q.queue);
    for (let pass = 0; pass < MAX_PASSES; pass++) {
        let did = 0;
        for (const q of sites) {
            const roots = [q.queue, ...(q.roots || [])].map(r => { try { return fs.realpathSync(r); } catch { return null; } }).filter(Boolean);
            const ids = fs.readdirSync(q.queue)
                .filter(f => f.endsWith('.req'))
                .map(f => f.slice(0, -4)).filter(id => ID_RE.test(id));
            for (const id of ids) {
                try { fs.renameSync(path.join(q.queue, `${id}.req`), path.join(q.queue, `${id}.work`)); }
                catch { continue; }   // claimed elsewhere or withdrawn
                await renderOne(q, id, roots);
                did++;
            }
        }
        if (!did) return;
    }
}

main().catch(e => { log(`worker error: ${scrub(e.stack || e)}`); process.exit(1); });
