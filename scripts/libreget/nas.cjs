'use strict';

const fs = require('node:fs');
const {execFile} = require('node:child_process');
const {promisify} = require('node:util');
const {setTimeout: delay} = require('node:timers/promises');
const {WebSocket} = require('ws');
const {limit, chunk, videoId, leaseId, tokenPattern, digest, threadsPath, threadsFailures, itemName, albumManifest} = require('./protocol.cjs');
const {downloadThreads, ThreadsError} = require('./threads.cjs');

function fileSize(path, budget) {
    const stat = fs.lstatSync(path);
    if (!stat.isFile() || stat.nlink !== 1 || stat.size <= 0 || stat.size > budget) throw Error();
    return stat.size;
}

async function download(video, dir, signal, split = true) {
    if (typeof video !== 'string' || !videoId.test(video)) throw Error();
    const deadline = performance.now() + 600_000;

    // Separate invocations keep merging off the NAS and limit audio to the remaining bytes.
    async function fetchTrack(name, format, budget) {
        const timeout = Math.floor(deadline - performance.now());
        if (timeout <= 0 || budget <= 0 || signal?.aborted) throw Error();
        const {stdout} = await promisify(execFile)('prlimit', [
            '--fsize=' + budget, '--', 'yt-dlp', '--ignore-config', '--no-plugin-dirs', '--no-cache-dir',
            '--no-playlist', '--no-progress', '--no-warnings', '--no-simulate', '--no-part', '--fixup', 'never',
            '--js-runtimes', 'node', '--socket-timeout', '20', '--retries', '2',
            '--match-filters', 'availability=public & live_status=not_live & age_limit<18 & !has_drm & id=' + video,
            '--max-filesize', String(budget), '--format', format,
            ...(name === 'video' ? ['--format-sort-force', '-S', 'height,vcodec:h264'] : []),
            '--print', 'after_move:%(title)j', '-o', name, '--', 'https://www.youtube.com/watch?v=' + video,
        ], {
            cwd: dir, signal, timeout, killSignal: 'SIGKILL', maxBuffer: 65536,
            env: {PATH: process.env.PATH, HOME: dir, TMPDIR: dir, LANG: 'C.UTF-8'},
        });
        const title = JSON.parse(stdout);
        if (typeof title !== 'string') throw Error();
        return {title: title.slice(0, 950), size: fileSize(dir + '/' + name, budget)};
    }

    if (split) {
        try {
            const picture = await fetchTrack('video', 'bv[protocol=https][height<=1080]', limit - 1);
            await fetchTrack('audio', 'ba[protocol=https]', limit - 1 - picture.size);
            return picture.title;
        } catch (error) {
            if (signal?.aborted) throw error;
            fs.rmSync(dir + '/video', {force: true});
            fs.rmSync(dir + '/audio', {force: true});
        }
    }
    return (await fetchTrack('media', 'b[protocol=https][height<=1080]', limit - 1)).title;
}

async function transfer(ws, {lease, video, threads}, signal, acquire, split) {
    const dir = fs.mkdtempSync('/tmp/youtube-');
    const send = data => new Promise((resolve, reject) => {
        ws.send(data, err => err ? reject(err) : resolve());
    });
    async function sendTrack(name, type) {
        const hash = digest();
        for await (const bytes of fs.createReadStream(dir + '/' + name, {highWaterMark: chunk, signal})) {
            hash.update(bytes);
            await send(bytes);
        }
        await send(JSON.stringify({type, lease, sha256: hash.digest('hex')}));
    }
    try {
        let header;
        try {
            if (threads) {
                const album = albumManifest(threads, await acquire(threads, dir, signal));
                for (const [i, item] of album.items.entries()) {
                    if (fileSize(dir + '/' + itemName(i, item.type), item.size) !== item.size) throw Error();
                }
                header = {type: 'beginAlbum', lease, ...album};
            } else {
                const title = await acquire(video, dir, signal, split);
                if (split && fs.existsSync(dir + '/video')) {
                    const videoSize = fileSize(dir + '/video', limit - 1);
                    const audioSize = fileSize(dir + '/audio', limit - 1 - videoSize);
                    header = {type: 'beginPair', lease, title, videoSize, audioSize};
                } else {
                    header = {type: 'begin', lease, title, size: fileSize(dir + '/media', limit - 1)};
                }
            }
        } catch (error) {
            const reason = threads && error instanceof ThreadsError && threadsFailures.has(error.message)
                ? error.message : undefined;
            if (!signal.aborted) await send(JSON.stringify({type: 'failed', lease, reason}));
            return;
        }
        await send(JSON.stringify(header));
        if (header.type === 'beginAlbum') {
            for (const [i, item] of header.items.entries()) await sendTrack(itemName(i, item.type), 'endItem');
        } else if (header.type === 'beginPair') {
            await sendTrack('video', 'endVideo');
            await sendTrack('audio', 'end');
        } else {
            await sendTrack('media', 'end');
        }
    } finally {
        fs.rmSync(dir, {recursive: true, force: true});
    }
}

function session(ws, acquire = download, acquireThreads = downloadThreads) {
    return new Promise(resolve => {
        const controller = new AbortController();
        let lease, transferDone, synced = false, split = false, threads = false, heartbeat;
        const reset = () => {
            clearTimeout(heartbeat);
            heartbeat = setTimeout(() => ws.terminate(), 70_000);
        };
        ws.on('open', () => {
            reset();
            ws.send('{"type":"sync","threads":true}');
        });
        ws.on('ping', reset);
        ws.on('message', (data, binary) => {
            try {
                const msg = JSON.parse(data);
                if (binary) throw Error();
                if (!synced && msg.type === 'synced') {
                    synced = true;
                    split = msg.split === true;
                    threads = msg.threads === true;
                } else if (synced && !lease && msg.type === 'job' && typeof msg.lease === 'string'
                    && leaseId.test(msg.lease)) {
                    if (msg.threads !== undefined) {
                        if (!threads || !threadsPath(msg.threads) || msg.video !== undefined) throw Error();
                    } else if (typeof msg.video !== 'string' || !videoId.test(msg.video)) throw Error();
                    lease = msg.lease;
                    transferDone = transfer(ws, msg, controller.signal, msg.threads ? acquireThreads : acquire, split)
                        .catch(() => ws.terminate());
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
