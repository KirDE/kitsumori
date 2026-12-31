'use strict';

const fs = require('node:fs');
const http = require('node:http');
const {randomBytes, timingSafeEqual} = require('node:crypto');
const {execFile} = require('node:child_process');
const {promisify} = require('node:util');
const {WebSocketServer, WebSocket} = require('ws');
const {limit, chunk, videoId, tokenPattern, digest, threadsPath, threadsFailures, itemName, albumManifest} = require('./protocol.cjs');
const {DispatchWindow, Rotation} = require('./dispatch.cjs');

const jobName = /^\d{16}-[a-f0-9]{32}\.job$/;

function broker({dir, path, token, php, cli}, run = async id => {
    const {stdout} = await promisify(execFile)(php, [cli, '--job', id], {timeout: 800_000, maxBuffer: 4096});
    return JSON.parse(stdout);
}) {
    if (!tokenPattern.test(token)) throw Error('Invalid credentials');
    const server = http.createServer((_, res) => res.writeHead(404).end());
    const wss = new WebSocketServer({noServer: true, maxPayload: chunk, perMessageDeflate: false});
    const expected = digest().update('Bearer ' + token).digest();
    let peer, active, busy = false, synced = false, alive = false;
    const blocked = new Set();
    const starts = new DispatchWindow(dir);
    const rotations = {ready: new Rotation(), pending: new Rotation()};
    let wake;

    server.on('upgrade', (req, socket, head) => {
        const supplied = digest().update(req.headers.authorization || '').digest();
        if (req.url !== path || !timingSafeEqual(expected, supplied) || peer) {
            socket.end('HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n');
            return;
        }
        wss.handleUpgrade(req, socket, head, connect);
    });

    function connect(ws) {
        peer = ws;
        alive = true;
        const handshake = setTimeout(() => ws.terminate(), 10_000);
        ws.on('pong', () => { alive = true; });
        ws.on('error', () => ws.terminate());
        ws.on('message', (data, binary) => {
            if (ws.readyState !== WebSocket.OPEN) return;
            try {
                if (!synced) {
                    const hello = JSON.parse(data);
                    if (binary || hello.type !== 'sync') throw Error();
                    ws.threads = hello.threads === true;
                    clearTimeout(handshake);
                    synced = true;
                    blocked.clear();
                    ws.send(JSON.stringify({type:'synced', split:true, threads:ws.threads}));
                    pump();
                    return;
                }
                receive(ws, data, binary);
            } catch {
                ws.terminate();
            }
        });
        ws.on('close', () => {
            clearTimeout(handshake);
            clearTimeout(wake);
            peer = undefined;
            synced = false;
            if (active) {
                clearTimeout(active.timeout);
                if (active.fd !== undefined) fs.closeSync(active.fd);
                fs.rmSync(active.part, {recursive: true, force: true});
                active = undefined;
            }
        });
    }

    function openTrack(a, name, size) {
        a.fd = fs.openSync(a.part + '/' + name, 'wx', 0o600);
        a.track = name;
        a.remaining = size;
        a.hash = digest();
    }

    function openItem(a) {
        const {type, size} = a.items[a.index];
        openTrack(a, itemName(a.index, type), size);
    }

    // Only the current socket may finish its single lease. Paths and destinations are server-owned.
    function receive(ws, data, binary) {
        const a = active;
        if (!a) throw Error();
        if (binary) {
            if (a.fd === undefined || !data.length || data.length > a.remaining) throw Error();
            if (fs.writeSync(a.fd, data) !== data.length) throw Error();
            a.hash.update(data);
            a.remaining -= data.length;
            return;
        }
        const msg = JSON.parse(data);
        if (msg.lease !== a.lease) throw Error();
        if (a.threads && msg.type === 'beginAlbum' && !a.track) {
            const album = albumManifest(a.threads, msg);
            fs.writeFileSync(a.part + '/album.json', JSON.stringify(album), {flag: 'wx', mode: 0o600});
            a.items = album.items;
            a.index = 0;
            openItem(a);
            return;
        }
        if (!a.threads && (msg.type === 'begin' || msg.type === 'beginPair') && !a.track) {
            const pair = msg.type === 'beginPair';
            const size = pair ? msg.videoSize : msg.size;
            if (!Number.isSafeInteger(size) || size <= 0 || size >= limit ||
                typeof msg.title !== 'string' || Buffer.byteLength(msg.title) > 4096) throw Error();
            if (pair) {
                if (!Number.isSafeInteger(msg.audioSize) || msg.audioSize <= 0 || msg.audioSize >= limit - size) throw Error();
                a.audioSize = msg.audioSize;
            }
            fs.writeFileSync(a.part + '/title', msg.title, {flag: 'wx', mode: 0o600});
            openTrack(a, pair ? 'video' : 'media', size);
            return;
        }
        if (a.track) {
            const video = a.track === 'video';
            if (msg.type !== (a.items ? 'endItem' : video ? 'endVideo' : 'end') || a.remaining !== 0 ||
                msg.sha256 !== a.hash.digest('hex')) throw Error();
            fs.fsyncSync(a.fd);
            fs.closeSync(a.fd);
            delete a.fd;
            if (a.items && ++a.index < a.items.length) {
                openItem(a);
                return;
            }
            if (video) {
                openTrack(a, 'audio', a.audioSize);
                return;
            }
        } else if (msg.type !== 'failed') {
            throw Error();
        } else if (a.threads && threadsFailures.has(msg.reason)) {
            fs.writeFileSync(a.part + '/failure', msg.reason, {flag: 'wx', mode: 0o600});
        }
        // An empty ready directory denotes a terminal acquisition failure.
        fs.renameSync(a.part, a.base + '.ready');
        clearTimeout(a.timeout);
        active = undefined;
        ws.send(JSON.stringify({type: 'ack', lease: a.lease}));
        pump();
    }

    function nextJob() {
        clearTimeout(wake);
        const online = synced && peer.readyState === WebSocket.OPEN;
        const queues = {ready: new Map(), pending: new Map()};
        const now = Date.now();
        let earliest = Infinity;
        const files = fs.readdirSync(dir).sort();
        starts.refresh(now, files);
        for (const file of files) {
            if (!jobName.test(file) || blocked.has(file)) continue;
            const ready = fs.existsSync(dir + '/' + file.slice(0, -4) + '.ready');
            if (!ready && !online) continue;
            const queue = ready ? queues.ready : queues.pending;
            try {
                const data = JSON.parse(fs.readFileSync(dir + '/' + file, 'utf8'));
                // An older worker must not spend attempts or start the Threads deadline.
                const threads = data.service === 'threads';
                if (!ready && threads && !peer.threads) continue;
                const owner = data.bot_name;
                if (typeof owner !== 'string' || !owner) throw Error();
                const requester = data.requester ?? digest().update('telegram:' + data.chat_id).digest('hex');
                const chat = digest().update('chat:' + data.chat_id).digest('hex');
                const job = {file, owner, requester, chat, threads};
                if (!ready) {
                    const at = starts.eligibleAt(job, now);
                    if (at > now) {
                        earliest = Math.min(earliest, at);
                        continue;
                    }
                }
                if (!queue.has(owner)) queue.set(owner, new Map());
                const users = queue.get(owner);
                if (!users.has(requester)) users.set(requester, job);
            } catch {
                blocked.add(file);
                console.error('youtube_job=deferred');
            }
        }

        // Drain uploads first, even offline. Keep the two rotations independent
        // so finishing an upload cannot advance another bot's download turn.
        if (queues.ready.size) return rotations.ready.next(queues.ready);
        if (queues.pending.size) return rotations.pending.next(queues.pending);
        // A single deadline wake-up for deferred work. New files can still wake us earlier.
        if (earliest !== Infinity) {
            wake = setTimeout(pump, Math.max(1, earliest - Date.now()));
        }
    }

    async function pump() {
        if (busy || active) return;
        busy = true;
        try {
            for (;;) {
                // Register the watcher before reconciliation. Drain again after every awaited
                // operation, including arrivals during processing and reconnects.
                const job = nextJob();
                if (!job) return;
                const {file} = job;
                const id = file.slice(0, -4);
                const base = dir + '/' + id;
                const ws = peer;
                try {
                    const result = await run(id);
                    if (result.done === true) {
                        fs.rmSync(base + '.ready', {recursive: true, force: true});
                        continue;
                    }
                    if (job.threads ? !threadsPath(result.threads)
                        : typeof result.video !== 'string' || !videoId.test(result.video)) throw Error();
                    if (!synced || peer !== ws || ws.readyState !== WebSocket.OPEN) continue;
                    const lease = randomBytes(16).toString('hex');
                    starts.record(job);
                    fs.mkdirSync(base + '.part', {mode: 0o700});
                    const source = job.threads ? {threads: result.threads} : {video: result.video};
                    active = {base, part: base + '.part', lease, ...source, timeout: setTimeout(() => ws.terminate(), 900_000)};
                    ws.send(JSON.stringify({type: 'job', lease, ...source}));
                    return;
                } catch {
                    // A broken tenant must not hold up the rest. Reconcile on next sync.
                    blocked.add(file);
                    console.error('youtube_job=deferred');
                }
            }
        } finally {
            busy = false;
        }
    }

    const heartbeat = setInterval(() => {
        if (!peer) return;
        if (!alive) return peer.terminate();
        alive = false;
        peer.ping();
    }, 25_000);
    const watcher = fs.watch(dir, (_, name) => {
        if (!name || jobName.test(name)) pump();
    });
    for (const name of fs.readdirSync(dir)) {
        const base = name.replace(/\.(part|ready)$/, '');
        if (!jobName.test(base + '.job')) continue;
        if (name.endsWith('.part') || (name.endsWith('.ready') && !fs.existsSync(dir + '/' + base + '.job'))) {
            fs.rmSync(dir + '/' + name, {recursive: true, force: true});
        }
    }
    pump();
    server.on('close', () => {
        clearInterval(heartbeat);
        clearTimeout(wake);
        watcher.close();
        peer?.terminate();
        wss.close();
    });
    return server;
}

if (require.main === module) {
    const settings = JSON.parse(fs.readFileSync(0, 'utf8'));
    broker(settings).listen(settings.port, '127.0.0.1');
}
module.exports = {broker};
