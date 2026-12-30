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
const {session, connect, download} = require('../scripts/libreget/nas.cjs');
const {chunk, limit} = require('../scripts/libreget/protocol.cjs');

const token = 'a'.repeat(48);
const video = 'TEST1234567';
const bytes = Buffer.alloc(chunk * 2 + 41, 12);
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
    const enqueue = n => fs.writeFileSync(dir + '/' + key(n) + '.job', 'private');
    const run = async id => {
        const base = dir + '/' + id;
        if (!fs.existsSync(base + '.ready')) {
            offers.push(id);
            return {video};
        }
        received.push({id, data: fs.existsSync(base + '.ready/media') ? fs.readFileSync(base + '.ready/media') : null});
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
    for (const fault of ['cut', 'hash', 'size', 'lease']) {
        ws = client();
        await once(ws, 'open');
        ws.send('{"type":"sync"}');
        await until(() => messages.at(-1)?.type === 'job' && messages.at(-1).lease !== old);
        const lease = messages.at(-1).lease;
        const ended = once(ws, 'close');
        ws.send(JSON.stringify({type:'begin', lease: fault === 'lease' ? old : lease,
            size: fault === 'size' ? limit : 4, title: 'fixture'}));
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
    closed = session(ws, acquire);
    await until(() => received.length === 3);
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
});

test('downloader receives only a validated public video ID, no credentials or server context', async () => {
    const dir = fs.mkdtempSync('/tmp/youtube-tool-');
    const original = process.env.PATH;
    try {
        fs.writeFileSync(dir + '/yt-dlp', `#!/bin/sh
test -z "$BOT_PLATFORM_CONFIG_FILE$YOUTUBE_NAS_TOKEN_FILE" || exit 1
printf '%s\\n' "$@" > argv
echo '"Synthetic"'
`, {mode:0o700});
        process.env.PATH = dir + ':' + original;
        process.env.BOT_PLATFORM_CONFIG_FILE = 'secret';
        await assert.rejects(download('https://invalid/', dir));
        assert.equal(await download(video, dir), 'Synthetic');
        const args = fs.readFileSync(dir + '/argv', 'utf8').trim().split('\n');
        assert.equal(args.at(-1), 'https://www.youtube.com/watch?v=' + video);
        assert.match(args[args.indexOf('--match-filters')+1], /availability=public .*live_status=not_live .*age_limit<18/);
        for (const flag of ['--ignore-config','--no-plugin-dirs','--no-playlist','--max-filesize']) assert(args.includes(flag));
    } finally {
        process.env.PATH = original;
        delete process.env.BOT_PLATFORM_CONFIG_FILE;
        fs.rmSync(dir, {recursive:true, force:true});
    }
});
