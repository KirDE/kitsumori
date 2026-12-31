'use strict';

// Run after installing scripts/libreget dependencies. Real TLS + WebSocket, no network sockets.
const assert = require('node:assert/strict');
const {test} = require('node:test');
const fs = require('node:fs');
const {duplexPair} = require('node:stream');
const tls = require('node:tls');
const {once} = require('node:events');
const {execFileSync} = require('node:child_process');
const {setTimeout: delay} = require('node:timers/promises');
const {broker} = require('../scripts/libreget/broker.cjs');
const {DispatchWindow} = require('../scripts/libreget/dispatch.cjs');
const {session, connect, download} = require('../scripts/libreget/nas.cjs');
const {downloadThreads} = require('../scripts/libreget/threads.cjs');
const {chunk, limit, digest} = require('../scripts/libreget/protocol.cjs');

const token = 'a'.repeat(48);
const video = 'TEST1234567';
const bytes = Buffer.alloc(chunk * 2 + 41, 12);
const audio = Buffer.alloc(chunk + 5, 37);
const key = n => String(n).padStart(16, '0') + '-' + 'b'.repeat(32);

async function until(check) {
    for (let i = 0; i < 250; i++) {
        if (check()) return;
        await delay(10);
    }
    assert.fail('Timed out waiting for fixture');
}

test('reconciliation, push, reconnect, upload integrity and restart', {timeout: 20000}, async t => {
    const dir = fs.mkdtempSync('/tmp/youtube-test-');
    const config = {dir, path: '/test', token};
    execFileSync('openssl', ['req','-x509','-newkey','rsa:2048','-nodes','-days','1',
        '-subj','/CN=fixture.invalid','-addext','subjectAltName=DNS:fixture.invalid',
        '-keyout', dir + '/key', '-out', dir + '/cert'], {stdio: 'ignore'});
    const cert = fs.readFileSync(dir + '/cert');
    const received = [], offers = [], messages = [];
    const short = '/share/Share_01';
    const post = '/@fixture.user/post/Ab_C-02';
    const enqueueThreads = n => fs.writeFileSync(dir + '/' + key(n) + '.job',
        JSON.stringify({bot_name:'threads-fixture', requester:String(n), chat_id:-n, service:'threads'}));
    const enqueue = (n, owner = 'fixture', requester = String(n)) =>
        fs.writeFileSync(dir + '/' + key(n) + '.job', JSON.stringify({bot_name: owner, requester, chat_id: -n}));
    const run = async id => {
        const base = dir + '/' + id;
        if (!fs.existsSync(base + '.ready')) {
            offers.push(id);
            return JSON.parse(fs.readFileSync(base + '.job')).service === 'threads' ? {threads:short} : {video};
        }
        const ready = base + '.ready/';
        if (fs.existsSync(ready + 'album.json')) {
            received.push({id, album:JSON.parse(fs.readFileSync(ready + 'album.json')),
                photo:fs.readFileSync(ready + 'item-0.jpg'), video:fs.readFileSync(ready + 'item-1.mp4')});
        } else if (fs.existsSync(ready + 'failure')) {
            received.push({id, failure:fs.readFileSync(ready + 'failure', 'utf8')});
        } else if (fs.existsSync(ready + 'video')) {
            received.push({id, video: fs.readFileSync(ready + 'video'), audio: fs.readFileSync(ready + 'audio')});
        } else {
            received.push({id, data: fs.existsSync(ready + 'media') ? fs.readFileSync(ready + 'media') : null});
        }
        fs.unlinkSync(base + '.job');
        return {done: true};
    };
    const start = () => broker(config, run);
    let server = start();
    const proxy = tls.createServer({cert, key: fs.readFileSync(dir + '/key')}, socket => server.emit('connection', socket));
    const tlsConnect = tls.connect;
    t.mock.method(tls, 'connect', options => {
        assert.equal(options.rejectUnauthorized, true);
        const [client, remote] = duplexPair();
        client.on('close', () => remote.destroy());
        remote.on('close', () => client.destroy());
        proxy.emit('connection', remote);
        return tlsConnect({...options, socket: client, ca: cert});
    });
    function client(auth = token) {
        const ws = connect('wss://fixture.invalid/test', auth);
        ws.on('message', data => messages.push(JSON.parse(data)));
        return ws;
    }
    t.after(() => {
        server.close();
        proxy.close();
        fs.rmSync(dir, {recursive: true, force: true});
    });
    const acquire = async (id, tmp) => {
        assert.equal(id, video);
        fs.writeFileSync(tmp + '/media', bytes);
        return 'Fixture';
    };
    enqueue(1);
    assert.throws(() => connect('ws://fixture.invalid/test', token));
    assert.throws(() => connect('wss://fixture.invalid/test?x=1', token));
    assert.equal(await session(client('z'.repeat(48)), acquire), false);
    assert.deepEqual(offers, []);
    let ws = client();
    let closed = session(ws, acquire);
    await until(() => received.length === 1);
    assert.deepEqual(received[0], {id: key(1), data: bytes});
    assert.deepEqual(Object.keys(messages[1]).sort(), ['lease','type','video']);
    assert.equal(messages[2].type, 'ack');
    await delay(80);
    assert.equal(messages.length, 3);
    enqueue(2);
    await until(() => received.length === 2);
    assert.deepEqual(offers, [key(1), key(2)]);
    assert.equal(messages.filter(m => m.type === 'synced').length, 1);
    ws.terminate();
    await closed;
    await delay(40);

    // Interrupted upload, wrong digest, oversized body and stale lease never reach the processor.
    enqueue(3);
    let old;
    for (const fault of ['cut', 'hash', 'size', 'lease', 'pairSize', 'videoHash', 'earlyEnd', 'audioCut', 'audioHash']) {
        ws = client();
        await once(ws, 'open');
        ws.send('{"type":"sync"}');
        await until(() => messages.at(-1)?.type === 'job' && messages.at(-1).lease !== old);
        const lease = messages.at(-1).lease;
        const ended = once(ws, 'close');
        if (['cut','hash','size','lease'].includes(fault)) {
            ws.send(JSON.stringify({type:'begin', lease: fault === 'lease' ? old : lease,
                size: fault === 'size' ? limit : 4, title: 'fixture'}));
        } else {
            ws.send(JSON.stringify({type:'beginPair', lease, videoSize:4,
                audioSize:fault === 'pairSize' ? limit - 4 : 3, title:'fixture'}));
            if (fault !== 'pairSize') {
                ws.send(Buffer.alloc(4));
                ws.send(JSON.stringify({type:fault === 'earlyEnd' ? 'end' : 'endVideo', lease,
                    sha256:fault === 'videoHash' ? 'incorrect' : digest().update(Buffer.alloc(4)).digest('hex')}));
            }
            if (fault === 'audioCut' || fault === 'audioHash') {
                await until(() => fs.existsSync(dir + '/' + key(3) + '.part/audio'));
                assert(!fs.existsSync(dir + '/' + key(3) + '.ready'));
                if (fault === 'audioCut') {
                    ws.send(Buffer.alloc(2));
                    ws.terminate();
                } else {
                    ws.send(Buffer.alloc(3));
                    ws.send(JSON.stringify({type:'end', lease, sha256:'incorrect'}));
                }
            }
        }
        if (fault === 'cut') {
            ws.send(Buffer.alloc(2));
            await until(() => fs.existsSync(dir + '/' + key(3) + '.part/media'));
            ws.terminate();
        }
        if (fault === 'hash') {
            ws.send(Buffer.alloc(4));
            ws.send(JSON.stringify({type:'end', lease, sha256:'incorrect'}));
        }
        await ended;
        old = lease;
        await until(() => !fs.existsSync(dir + '/' + key(3) + '.part'));
        assert.equal(received.length, 2);
    }
    ws = client();
    closed = session(ws, async (id, tmp, signal, split) => {
        assert.equal(split, true);
        fs.writeFileSync(tmp + '/video', bytes);
        fs.writeFileSync(tmp + '/audio', audio);
        return 'Fixture';
    });
    await until(() => received.length === 3 && messages.at(-1)?.type === 'ack');
    assert.deepEqual(received[2], {id:key(3), video:bytes, audio});
    assert.deepEqual(messages.at(-1), {type:'ack', lease:messages.at(-2).lease});
    ws.terminate();
    await closed;
    await delay(40);
    server.close();
    await delay(20);

    // Crash between receipt and server processing. No NAS required for ready files.
    enqueue(4);
    fs.mkdirSync(dir + '/' + key(4) + '.ready');
    fs.writeFileSync(dir + '/' + key(4) + '.ready/media', bytes);
    enqueue(5);
    fs.mkdirSync(dir + '/' + key(5) + '.part');
    server = start();
    await until(() => received.length === 4);
    assert.deepEqual(received[3], {id: key(4), data: bytes});
    assert.equal(fs.existsSync(dir + '/' + key(5) + '.part'), false);
    ws = client();
    closed = session(ws, async () => { throw Error('private upstream text'); });
    await until(() => received.length === 5);
    assert.deepEqual(received[4], {id: key(5), data: null});
    ws.terminate();
    await closed;
    await delay(40);
    server.close();
    await delay(20);

    // At restart both already-uploaded work and queued downloads are backlogged.
    // The first bot's older files must not monopolize either stage.
    for (const n of [6, 7, 8]) {
        enqueue(n, n === 8 ? 'b' : 'a');
        fs.mkdirSync(dir + '/' + key(n) + '.ready');
    }
    fs.writeFileSync(dir + '/' + key(6) + '.ready/video', bytes);
    fs.writeFileSync(dir + '/' + key(6) + '.ready/audio', audio);
    for (const n of [9, 10]) enqueue(n, 'a', 'first');
    enqueue(11, 'a', 'second');
    for (const n of [12, 13]) enqueue(n, 'b');
    enqueue(14, 'c');
    server = start();
    await until(() => received.length === 8);
    assert.deepEqual(received[5], {id:key(6), video:bytes, audio});
    assert.deepEqual(received.slice(-3).map(r => r.id), [6, 8, 7].map(key));
    const before = offers.length;
    ws = client();
    await once(ws, 'open');
    ws.send('{"type":"sync"}');
    await until(() => offers.length === before + 1 && messages.at(-1)?.type === 'job');
    assert.equal(offers.at(-1), key(9));
    const disconnected = once(ws, 'close');
    ws.terminate();
    await disconnected;
    await until(() => !fs.existsSync(dir + '/' + key(9) + '.part'));

    // Reconnect must not give the interrupted bot another turn ahead of b and c.
    ws = client();
    closed = session(ws, acquire);
    await until(() => received.length === 14);
    assert.deepEqual(offers.slice(before), [9, 12, 14, 11, 13, 9, 10].map(key));
    assert.deepEqual(received.slice(-6).map(r => r.id), offers.slice(before + 1));
    assert(messages.filter(m => m.type === 'job').every(m => Object.keys(m).sort().join() === 'lease,type,video'));
    ws.terminate();
    await closed;
    await delay(40);
    server.close();
    await delay(20);

    // Two downloads for the same requester on different bots exhaust one window.
    // Retain the third job through a restart, then wake once without another push.
    t.mock.timers.enable({apis: ['Date', 'setTimeout'], now: Date.now() + 120_000});
    const offset = offers.length;
    enqueue(15, 'a', 'shared');
    server = start();
    ws = client();
    const hold = Promise.withResolvers();
    closed = session(ws, async (...args) => {
        await hold.promise;
        return acquire(...args);
    });
    await until(() => offers.length === offset + 1);
    enqueue(16, 'b', 'shared');
    enqueue(17, 'a', 'shared');
    await delay(30);
    assert.deepEqual(offers.slice(offset), [key(15)], 'Only one download while new jobs arrive');
    hold.resolve();
    await until(() => received.length === 16);
    assert.deepEqual(offers.slice(offset), [15, 16].map(key));
    assert(fs.existsSync(dir + '/' + key(17) + '.job'));
    ws.terminate();
    await closed;
    await delay(40);
    server.close();
    await delay(20);
    server = start();
    ws = client();
    closed = session(ws, acquire);
    await until(() => messages.at(-1)?.type === 'synced');
    enqueue(18, 'a', 'another');
    await until(() => received.length === 17);
    t.mock.timers.tick(59_999);
    assert.deepEqual(offers.slice(offset), [15, 16, 18].map(key));
    t.mock.timers.tick(1);
    await until(() => received.length === 18);
    assert.deepEqual(offers.slice(offset), [15, 16, 18, 17].map(key));
    ws.terminate();
    await closed;
    await delay(40);
    t.mock.timers.reset();

    // A legacy worker still receives video jobs, but cannot consume a Threads attempt.
    enqueueThreads(101);
    ws = client();
    await once(ws, 'open');
    ws.send('{"type":"sync"}');
    await until(() => messages.at(-1)?.type === 'synced');
    enqueue(102, 'legacy');
    await until(() => messages.at(-1)?.type === 'job');
    assert.equal(messages.at(-1).video, video);
    assert(!offers.includes(key(101)));
    ws.send(JSON.stringify({type:'failed',lease:messages.at(-1).lease}));
    await until(() => received.at(-1)?.id === key(102));
    ws.terminate();
    await delay(40);

    const album = {post, title:'Album', items:[{type:'photo',size:audio.length},{type:'video',size:bytes.length}]};
    for (const fault of ['crossProtocol','size','hash','cut']) {
        ws = client();
        await once(ws, 'open');
        const before = offers.length;
        ws.send('{"type":"sync","threads":true}');
        await until(() => offers.length > before && messages.at(-1)?.type === 'job');
        const offer = messages.at(-1);
        const lease = offer.lease;
        assert.deepEqual(offer, {type:'job',lease,threads:short});
        const ended = once(ws, 'close');
        if (fault === 'crossProtocol') {
            ws.send(JSON.stringify({type:'begin', lease, title:'Video', size:1}));
        } else if (fault === 'size') {
            ws.send(JSON.stringify({type:'beginAlbum',lease,...album,items:[album.items[0],{type:'video',size:limit-audio.length}]}));
        } else {
            ws.send(JSON.stringify({type:'beginAlbum',lease,...album}));
            ws.send(audio.subarray(0,chunk));
            ws.send(audio.subarray(chunk));
            ws.send(JSON.stringify({type:'endItem',lease,sha256:digest().update(audio).digest('hex')}));
            await until(() => fs.existsSync(dir + '/' + key(101) + '.part/item-1.mp4'));
            if (fault === 'cut') ws.terminate();
            else {
                for (let i=0; i<bytes.length; i+=chunk) ws.send(bytes.subarray(i,i+chunk));
                ws.send(JSON.stringify({type:'endItem',lease,sha256:'wrong'}));
            }
        }
        await ended;
        await until(() => !fs.existsSync(dir + '/' + key(101) + '.part'));
        assert(!fs.existsSync(dir + '/' + key(101) + '.ready'));
        assert(!received.some(r => r.id === key(101)));
    }

    ws = client();
    const page = {code:'Ab_C-02', user:{username:'fixture.user'}, caption:{text:'Album'}, carousel_media:[
        {media_type:1,image_versions2:{candidates:[{url:'https://example.cdninstagram.com/photo?token=private'}]}},
        {media_type:2,video_versions:[{url:'https://example.fbcdn.net/movie'}]},
    ]};
    const request = async url => {
        if (url.endsWith(short)) return new Response(null, {status:302, headers:{location:post}});
        if (received.at(-1)?.id === key(101)) return new Response('<html></html>');
        if (received.at(-1)?.id === key(103)) return new Response('<html>BarcelonaGeoBlockRoute BarcelonaGeoBlockedErrorRoot</html>');
        if (url.endsWith(post)) return new Response('<script>'+JSON.stringify(page)+'</script>');
        if (url.endsWith('token=private')) return new Response(audio, {headers:{'content-type':'image/jpeg'}});
        if (url.endsWith('movie')) return new Response(bytes, {headers:{'content-type':'video/mp4'}});
        throw Error('Unexpected request');
    };
    closed = session(ws, acquire, (path, tmp, signal) => downloadThreads(path, tmp, signal, request));
    await until(() => received.at(-1)?.id === key(101));
    assert.deepEqual(received.at(-1), {id:key(101), album, photo:audio, video:bytes});
    enqueueThreads(103);
    await until(() => received.at(-1)?.id === key(103));
    assert.deepEqual(received.at(-1), {id:key(103), failure:'missing'});
    enqueueThreads(105);
    await until(() => received.at(-1)?.id === key(105));
    assert.deepEqual(received.at(-1), {id:key(105), failure:'region'});
    ws.terminate();
    await closed;
    await delay(40);
    server.close();
    await delay(20);

    // A fully verified album survives restart without another NAS connection.
    enqueueThreads(104);
    const ready = dir + '/' + key(104) + '.ready';
    fs.mkdirSync(ready);
    fs.writeFileSync(ready + '/album.json', JSON.stringify(album));
    fs.writeFileSync(ready + '/item-0.jpg', audio);
    fs.writeFileSync(ready + '/item-1.mp4', bytes);
    server = start();
    await until(() => received.at(-1)?.id === key(104));
    assert.deepEqual(received.at(-1), {id:key(104), album, photo:audio, video:bytes});
});

test('download starts are bounded across requesters, chats, bots and restarts', t => {
    const dir = fs.mkdtempSync('/tmp/youtube-starts-');
    t.after(() => fs.rmSync(dir, {recursive:true, force:true}));
    const now = Date.now();
    t.mock.timers.enable({apis: ['Date'], now});
    const window = new DispatchWindow(dir);
    const job = n => ({file: key(n) + '.job', owner: n < 8 ? 'a' : 'b', chat: Math.floor(n / 4), requester: Math.floor(n / 2)});
    for (let n = 0; n < 16; ++n) {
        assert.equal(window.eligibleAt(job(n), now), now);
        window.record(job(n));
        if (n === 1) assert.equal(window.eligibleAt({...job(2), owner:'b', chat:7, requester:0}, now), now + 60_000);
        if (n === 3) assert.equal(window.eligibleAt({...job(4), chat:0}, now), now + 60_000);
        if (n === 7) assert.equal(window.eligibleAt({...job(8), owner:'a'}, now), now + 60_000);
    }
    const restored = new DispatchWindow(dir);
    assert.equal(restored.eligibleAt(job(0), now), now, 'Reconnect resumes a previously charged lease');
    const fresh = {...job(16), owner:'c'};
    assert.equal(restored.eligibleAt(fresh, now), now + 60_000);
    restored.refresh(now + 60_001, [key(0) + '.ready', key(1) + '.ready']);
    assert.equal(restored.eligibleAt({...fresh, requester:0}, now + 60_001), Infinity, 'Deferred uploads still count');
    assert.equal(restored.eligibleAt(fresh, now + 60_001), now + 60_001);
    restored.refresh(now + 60_001, []);
    assert.equal(restored.eligibleAt({...fresh, requester:0}, now + 60_001), now + 60_001);
});

test('NAS prefers 1080p and separate audio, then falls back to a combined stream', async () => {
    const dir = fs.mkdtempSync('/tmp/youtube-tool-');
    const original = process.env.PATH;
    const originalConfig = process.env.BOT_PLATFORM_CONFIG_FILE;
    try {
        fs.writeFileSync(dir + '/yt-dlp', `#!/bin/sh
test -z "$BOT_PLATFORM_CONFIG_FILE$YOUTUBE_NAS_TOKEN_FILE" || exit 1
for arg do
    case "$prev" in
        -o) name="$arg";;
        --format) format="$arg";;
    esac
    prev="$arg"
done
printf '%s\\n' "$@" > "$name.argv"
case "$format" in
    'bv[protocol=https][height<=1080]') printf 1080p > video;;
    'ba[protocol=https]')
        printf sound > audio
        if test -f no-audio; then exit 1; fi;;
    'b[protocol=https][height<=1080]') printf 360p > media;;
    *) exit 2;;
esac
echo '"Synthetic"'
`, {mode:0o700});
        process.env.PATH = dir + ':' + original;
        process.env.BOT_PLATFORM_CONFIG_FILE = 'secret';
        await assert.rejects(download('https://invalid/', dir));
        const argsFor = name => fs.readFileSync(dir + '/' + name + '.argv', 'utf8').trim().split('\n');
        assert.equal(await download(video, dir), 'Synthetic');
        assert.equal(fs.readFileSync(dir + '/video', 'utf8'), '1080p');
        assert.equal(fs.readFileSync(dir + '/audio', 'utf8'), 'sound');
        assert(!fs.existsSync(dir + '/media.argv'));
        const videoArgs = argsFor('video');
        assert(videoArgs.includes('--format-sort-force'));
        assert.equal(videoArgs[videoArgs.indexOf('-S') + 1], 'height,vcodec:h264',
            'Prefer H.264 only at equal height');
        const audioArgs = argsFor('audio');
        assert(!audioArgs.includes('-S'), 'Keep the default best-audio ranking');
        assert.equal(Number(audioArgs[audioArgs.indexOf('--max-filesize') + 1]), limit - 1 - 5);

        fs.writeFileSync(dir + '/no-audio', '');
        assert.equal(await download(video, dir), 'Synthetic');
        assert.equal(fs.readFileSync(dir + '/media', 'utf8'), '360p');
        assert(!fs.existsSync(dir + '/video') && !fs.existsSync(dir + '/audio'));
        for (const name of ['video', 'audio', 'media']) {
            const args = argsFor(name);
            if (name === 'media') assert(!args.includes('-S'), 'Keep the combined fallback ranking');
            assert.equal(args.at(-1), 'https://www.youtube.com/watch?v=' + video);
            assert.match(args[args.indexOf('--match-filters')+1], /availability=public .*live_status=not_live .*age_limit<18/);
            for (const flag of ['--ignore-config','--no-plugin-dirs','--no-playlist','--max-filesize']) assert(args.includes(flag));
        }
        fs.unlinkSync(dir + '/video.argv');
        await download(video, dir, undefined, false);
        assert(!fs.existsSync(dir + '/video.argv'), 'An older broker only accepts combined streams');
    } finally {
        process.env.PATH = original;
        if (originalConfig === undefined) delete process.env.BOT_PLATFORM_CONFIG_FILE;
        else process.env.BOT_PLATFORM_CONFIG_FILE = originalConfig;
        fs.rmSync(dir, {recursive:true, force:true});
    }
});
