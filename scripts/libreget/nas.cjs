'use strict';

const fs = require('node:fs');
const {execFile} = require('node:child_process');
const {promisify} = require('node:util');
const {setTimeout: delay} = require('node:timers/promises');
const {WebSocket} = require('ws');
const {limit, chunk, videoId, leaseId, tokenPattern, digest} = require('./protocol.cjs');

async function download(video, dir, signal) {
    if (typeof video !== 'string' || !videoId.test(video)) throw Error();
    // Only a single direct, combined stream. No cookies, playlists, external plugins or post-processing.
    const {stdout} = await promisify(execFile)('prlimit', [
        '--fsize=' + (limit - 1), '--', 'yt-dlp', '--ignore-config', '--no-plugin-dirs', '--no-cache-dir',
        '--no-playlist', '--no-progress', '--no-warnings', '--no-simulate', '--fixup', 'never',
        '--js-runtimes', 'node', '--socket-timeout', '20', '--retries', '2',
        '--match-filters', 'availability=public & live_status=not_live & age_limit<18 & !has_drm & id=' + video,
        '--max-filesize', String(limit - 1), '--format', 'b[protocol=https][height<=1080]',
        '--print', 'after_move:%(title)j', '-o', 'media', '--', 'https://www.youtube.com/watch?v=' + video,
    ], {
        cwd: dir, signal, timeout: 600_000, killSignal: 'SIGKILL', maxBuffer: 65536,
        env: {PATH: process.env.PATH, HOME: dir, TMPDIR: dir, LANG: 'C.UTF-8'},
    });
    const title = JSON.parse(stdout);
    if (typeof title !== 'string') throw Error();
    return title.slice(0, 950);
}

async function transfer(ws, {lease, video}, signal, acquire) {
    const dir = fs.mkdtempSync('/tmp/youtube-');
    const send = data => new Promise((resolve, reject) => {
        ws.send(data, err => err ? reject(err) : resolve());
    });
    try {
        const path = dir + '/media';
        let title, size;
        try {
            title = await acquire(video, dir, signal);
            const stat = fs.lstatSync(path);
            size = stat.size;
            if (!stat.isFile() || stat.nlink !== 1 || size <= 0 || size >= limit) throw Error();
        } catch {
            if (!signal.aborted) await send(JSON.stringify({type: 'failed', lease}));
            return;
        }
        await send(JSON.stringify({type: 'begin', lease, title, size}));
        const hash = digest();
        for await (const bytes of fs.createReadStream(path, {highWaterMark: chunk, signal})) {
            hash.update(bytes);
            await send(bytes);
        }
        await send(JSON.stringify({type: 'end', lease, sha256: hash.digest('hex')}));
    } finally {
        fs.rmSync(dir, {recursive: true, force: true});
    }
}

function session(ws, acquire = download) {
    return new Promise(resolve => {
        const controller = new AbortController();
        let lease, transferDone, synced = false, heartbeat;
        const reset = () => {
            clearTimeout(heartbeat);
            heartbeat = setTimeout(() => ws.terminate(), 70_000);
        };
        ws.on('open', () => {
            reset();
            ws.send('{"type":"sync"}');
        });
        ws.on('ping', reset);
        ws.on('message', (data, binary) => {
            try {
                const msg = JSON.parse(data);
                if (binary) throw Error();
                if (!synced && msg.type === 'synced') {
                    synced = true;
                } else if (synced && !lease && msg.type === 'job' && typeof msg.lease === 'string'
                    && leaseId.test(msg.lease) && typeof msg.video === 'string' && videoId.test(msg.video)) {
                    lease = msg.lease;
                    transferDone = transfer(ws, msg, controller.signal, acquire).catch(() => ws.terminate());
                } else if (lease && msg.type === 'ack' && msg.lease === lease) {
                    lease = undefined;
                } else {
                    throw Error();
                }
            } catch {
                ws.terminate();
            }
        });
        ws.on('error', () => ws.terminate());
        ws.on('close', async () => {
            clearTimeout(heartbeat);
            controller.abort();
            await transferDone;
            resolve(synced);
        });
    });
}

function connect(url, token) {
    const target = new URL(url);
    if (target.protocol !== 'wss:' || target.username || target.password || target.search || target.hash
        || !tokenPattern.test(token)) throw Error();
    return new WebSocket(target, {
        headers: {Authorization: 'Bearer ' + token}, rejectUnauthorized: true,
        followRedirects: false, perMessageDeflate: false, handshakeTimeout: 15_000, maxPayload: 4096,
    });
}

async function main() {
    const token = fs.readFileSync(process.env.YOUTUBE_NAS_TOKEN_FILE, 'utf8').trim();
    let backoff = 1000;
    for (;;) {
        const synced = await session(connect(process.env.YOUTUBE_NAS_URL, token));
        if (synced) backoff = 1000;
        console.error('youtube_nas=disconnected');
        await delay(backoff + Math.random() * 500);
        backoff = Math.min(60_000, 2 * backoff);
    }
}

if (require.main === module) main().catch(() => {
    console.error('youtube_nas=start_failed');
    process.exitCode = 1;
});
module.exports = {session, connect, download};
