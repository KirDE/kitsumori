'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {downloadThreads, extractPost, ThreadsError} = require('../scripts/libreget/threads.cjs');
const {limit, threadsOrigin, threadsPath, albumManifest, photoLimit} = require('../scripts/libreget/protocol.cjs');

const post = '/@fixture.user/post/Ab_C-02';
const short = '/share/Share_01';
const picture = 'https://scontent.cdninstagram.com/example.jpg?x=temporary';
const clip = 'https://video.xx.fbcdn.net/example.mp4?x=temporary';
const identity = {user:{username:'Fixture.User',is_private:false}, code:'Ab_C-02'};
const photo = {media_type:1,image_versions2:{candidates:[{url:picture,width:800,height:600}]}};
const video = {...photo,media_type:2,video_versions:[
    {url:clip + 'small',width:180,height:320}, {url:clip,width:1080,height:1920},
]};
const page = (...posts) => '<script>not JSON</script><script type="application/json">' +
    JSON.stringify({require:[{thread_items:posts.map(post => ({post}))}]}) + '</script>';
const shell = '<meta property="og:image" content="' + picture + '">' +
    page({...identity,code:'other',...video}, {...identity,user:{username:'other'},...photo});
const redirect = location => new Response(null, {status:302, headers:{location}});
const media = (type, data, size = data.length) => new Response(data, {
    headers:{'content-type':type, 'content-length':String(size)},
});

function fixture(t, replies) {
    const dir = fs.mkdtempSync('/tmp/threads-test-');
    t.after(() => fs.rmSync(dir, {recursive:true, force:true}));
    const calls = [], waits = [];
    const request = async (url, opts) => {
        calls.push(url);
        assert.equal(opts.redirect, 'manual');
        assert.equal(opts.credentials, 'omit');
        const headers = {'User-Agent':'KitsuMori/1.0'};
        if (url.startsWith(threadsOrigin + '/@')) {
            headers.Accept = 'text/html';
            headers['Accept-Language'] = 'en-GB,en;q=0.9';
        }
        assert.deepEqual(opts.headers, headers);
        assert(opts.signal instanceof AbortSignal);
        assert(replies.length, 'Unexpected HTTP call');
        return replies.shift();
    };
    const run = path => downloadThreads(path, dir, new AbortController().signal, request, async ms => waits.push(ms));
    return {dir, calls, waits, run};
}

test('A /t/ redirect negotiates HTML on the post only and downloads the MP4 directly', async t => {
    const bytes = Buffer.alloc(101461, 7);
    const {dir, calls, waits, run} = fixture(t, [
        new Response(null, {status:301, headers:{location:threadsOrigin + post}}),
        new Response(page({...identity,...video})), media('video/mp4', bytes),
    ]);
    assert.deepEqual(await run('/t/Control'), {post,title:'',items:[{type:'video',size:bytes.length}]});
    assert.deepEqual(calls, [threadsOrigin+'/t/Control', threadsOrigin+post, clip]);
    assert.deepEqual(waits, []);
    assert.deepEqual(fs.readFileSync(dir+'/item-0.mp4'), bytes);
});

test('Explicit region restrictions stop acquisition without retry, embed or CDN requests', async t => {
    const blocked = '<script>{"route":"BarcelonaGeoBlockRoute","root":"BarcelonaGeoBlockedErrorRoot"}</script>';
    for (const [source, replies, paths] of [
        [short, [redirect(post), new Response(blocked)], [short, post]],
        [short, [new Response(blocked)], [short]],
        [post, [new Response('BarcelonaGeoBlockRoute')], [post]],
        [post, [new Response('BarcelonaGeoBlockedErrorRoot.react')], [post]],
        [post, [new Response(shell), new Response(blocked)], [post,post+'/embed']],
    ]) {
        const {dir, calls, waits, run} = fixture(t, replies);
        await assert.rejects(run(source), error => error instanceof ThreadsError && error.message === 'region');
        assert.deepEqual(calls, paths.map(path => threadsOrigin + path));
        assert.deepEqual(waits, []);
        assert.deepEqual(fs.readdirSync(dir), []);
    }
});

test('Threads resolves on NAS, tries a public embed after a shell and preserves the mixed album', async t => {
    const embed = page({...identity,media_type:8,caption:{text:'Album <&>'},carousel_media:[video, photo]});
    const {dir, calls, waits, run} = fixture(t, [
        new Response(null, {status:429, headers:{'retry-after':'3'}}),
        redirect('https://threads.net/t/Test_1?xmt=tracking'),
        redirect('https://www.threads.com/@Fixture.User/post/Ab_C-02/?tracking#reply'),
        new Response(shell), new Response(embed),
        media('video/mp4', 'video'), media('image/jpeg','photo'),
    ]);
    const result = await run(short);
    assert.deepEqual(calls, [threadsOrigin + short, threadsOrigin + short, threadsOrigin + '/t/Test_1',
        threadsOrigin + post, threadsOrigin + post + '/embed', clip, picture]);
    assert.deepEqual(waits,[3000]);
    assert.deepEqual(result, {post,title:'Album <&>',items:[{type:'video',size:5},{type:'photo',size:5}]});
    assert.equal(fs.readFileSync(dir+'/item-0.mp4','utf8'),'video');
    assert.equal(fs.readFileSync(dir+'/item-1.jpg','utf8'),'photo');
    assert(!JSON.stringify(result).includes('temporary'));
});

test('Threads matches the exact public post and ignores reply media, previews and incomplete albums', async t => {
    assert.equal(extractPost(shell, post), null);
    for (const [slide, url] of [[video,clip],[photo,picture]]) {
        const {run, calls} = fixture(t,[new Response(page({...identity,...slide})),
            media(url === clip ? 'video/mp4' : 'image/png','file')]);
        assert.equal((await run(post)).items.length,1);
        assert.deepEqual(calls,[threadsOrigin+post,url]);
    }
    const empty = fixture(t,[new Response(shell),new Response(shell)]);
    await assert.rejects(empty.run(post), {name:'Error', message:'missing'});
    assert.deepEqual(empty.calls,[threadsOrigin+post,threadsOrigin+post+'/embed']);
    const blank = fixture(t,[new Response(''),redirect(post+'/embed/'),
        new Response(page({...identity,...video,carousel_media_count:0})),media('video/mp4','movie')]);
    assert.deepEqual((await blank.run(post)).items,[{type:'video',size:5}]);
    assert.deepEqual(blank.calls,[threadsOrigin+post,threadsOrigin+post+'/embed',threadsOrigin+post+'/embed/',clip]);
    await assert.rejects(fixture(t,[redirect(post+'X')]).run(post), {message:'redirect'});
    for (const item of [
        {...video,video_versions:[]}, {...video,has_drm:true}, {...photo,user:{...identity.user,is_private:true}},
        {...video,is_live:true}, {media_type:19}, {carousel_media:[photo,{}]},
        {carousel_media:[photo],carousel_media_count:2}, {carousel_media:Array(41).fill(photo)},
    ]) assert.throws(() => extractPost(page({...identity,...item}),post), ThreadsError);
});

test('A matching structured posting can supply attachments without a native post object', () => {
    const content = {'@type':'VideoObject',contentUrl:clip,thumbnailUrl:picture};
    const posting = {'@type':'SocialMediaPosting',url:'https://threads.net'+post,articleBody:'Title',
        associatedMedia:[content,{'@type':'ImageObject',contentUrl:picture}]};
    const jsonLd = data => '<script type="application/ld+json">'+JSON.stringify(data)+'</script>';
    assert.deepEqual(extractPost(jsonLd(posting),post), {title:'Title',slides:[
        {type:'video',url:clip},{type:'photo',url:picture},
    ]});
    assert.equal(extractPost(jsonLd({...posting,url:threadsOrigin+post+'X'}),post),null);
    assert.equal(extractPost(jsonLd({...posting,associatedMedia:null,image:picture}),post),null);
    assert.throws(() => extractPost(jsonLd({...posting,isAccessibleForFree:false}),post),ThreadsError);
    assert.throws(() => extractPost(jsonLd({...posting,associatedMedia:[{...content,contentUrl:null}]}),post),ThreadsError);
});

test('Threads accepts only safe paths, short redirects and HTTPS media on approved CDNs', async t => {
    for (const path of ['https://threads.com'+post,'//example.invalid/t/id','/share/../foo','/share/id?x',
        post+'#x',post+'/extra',post+'%2f',post+'\n','/t/'+'a'.repeat(2048),null,{}]) assert(!threadsPath(path));
    for (const target of ['http://threads.com'+post,'https://threads.com.evil.invalid'+post,
        'https://secret@threads.net'+post,'https://threads.net:443'+post,'//threads.com'+post,
        'https://www.threads.com/search?q=fixture','https://127.0.0.1/t/id','/t/id%2fother']) {
        const {run, calls} = fixture(t,[redirect(target)]);
        await assert.rejects(run(short), {message:'redirect'});
        assert.deepEqual(calls,[threadsOrigin+short]);
    }
    const loop = fixture(t,[redirect(short),redirect(short),redirect(short)]);
    await assert.rejects(loop.run(short), {message:'redirect'});
    assert.equal(loop.calls.length,3);
    const limited = fixture(t,[new Response(null,{status:429,headers:{'retry-after':'60'}})]);
    await assert.rejects(limited.run(short), {message:'rate'});
    assert.deepEqual(limited.waits,[]);
    for (const url of ['http://video.fbcdn.net/a', 'https://video.fbcdn.net.evil.invalid/a',
        'https://video.fbcdn.net@127.0.0.1/a','https://video.fbcdn.net:8443/a','https://127.0.0.1/a']) {
        assert.throws(() => extractPost(page({...identity,...video,video_versions:[{url}]}),post), ThreadsError);
    }
    for (const response of [redirect('https://example.invalid'),media('text/html','bad'),
        media('image/jpeg','x',photoLimit+1),media('image/jpeg','partial',99)]) {
        const {run,calls} = fixture(t,[new Response(page({...identity,...photo})),response]);
        await assert.rejects(run(post), ThreadsError);
        assert.deepEqual(calls,[threadsOrigin+post,picture]);
    }
});

test('Threads manifests bind the direct post and bound every file and the aggregate', () => {
    const slide = {type:'video',size:1};
    const album = {post,title:'Post',items:[slide]};
    assert.deepEqual(albumManifest(short,album),album);
    for (const items of [[],Array(41).fill(slide),[{type:'file',size:1}],[{type:'photo',size:photoLimit+1}],
        [{...slide,size:0}],[{...slide,size:0.5}],[slide,{...slide,size:limit-1}]]) {
        assert.throws(() => albumManifest(short,{...album,items}));
    }
    assert.throws(() => albumManifest(post,{...album,post:post+'X'}));
    assert.throws(() => albumManifest(short,{...album,post:short}));
    assert.throws(() => albumManifest(short,{...album,title:'a'.repeat(4097)}));
});
