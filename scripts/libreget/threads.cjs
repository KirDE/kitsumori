'use strict';

const fs = require('node:fs');
const {setTimeout: delay} = require('node:timers/promises');
const {limit, photoLimit, threadsOrigin, threadsPath, itemName} = require('./protocol.cjs');

class ThreadsError extends Error {}

const pageHeaders = {Accept:'text/html', 'Accept-Language':'en-GB,en;q=0.9'};

// Discard tracking and normalize the same aliases as MediaLink. Never fetch a
// Location verbatim, even when it came from one of the public short links.
function redirectPath(location) {
    if (typeof location !== 'string' || location.length > 2048 || /[\x00-\x20\x7f\\]/.test(location)) return null;
    const path = location.split(/[?#]/, 1)[0].replace(/^https:\/\/(?:www\.)?threads\.(?:com|net)(?=\/)/i, '')
        .replace(/\/$/, '').replace(/^\/@([\w.]+)\//, prefix => prefix.toLowerCase());
    return threadsPath(path) ? path : null;
}

function cdnUrl(url) {
    return typeof url === 'string' && url.length <= 8192 && !/[\x00-\x20\x7f\\#]/.test(url)
        && /^https:\/\/(?:[a-z0-9-]+\.)+(?:cdninstagram\.com|fbcdn\.net)\//i.test(url);
}

// A video thumbnail, avatar, link preview or quoted post is not an attachment.
function slide(item) {
    const video = item?.media_type === 2 || item?.video_versions?.length > 0;
    if (!item || item.is_private || item.user?.is_private || item.has_drm || item.is_live || item.media_type === 8 ||
        (!video && item.media_type != null && item.media_type !== 1)) throw new ThreadsError('media');
    const versions = video ? item.video_versions : item.image_versions2?.candidates;
    if (!Array.isArray(versions)) throw new ThreadsError('media');
    let best, area = -1;
    for (const version of versions) {
        if (!cdnUrl(version?.url)) continue;
        const pixels = (Number(version.width) || 0) * (Number(version.height) || 0);
        if (pixels > area) {
            area = pixels;
            best = version.url;
        }
    }
    if (!best) throw new ThreadsError('media');
    return {type: video ? 'video' : 'photo', url: best};
}

function* objects(value, depth = 0) {
    if (depth > 80 || !value || typeof value !== 'object') return;
    if (!Array.isArray(value)) yield value;
    for (const child of Object.values(value)) yield* objects(child, depth + 1);
}

// Only explicit attachments of a matching public posting. A generic schema
// image, thumbnailUrl or the publisher's logo does not establish ownership.
function structuredPost(node) {
    if (node.isAccessibleForFree === false) throw new ThreadsError('media');
    const attachments = node.associatedMedia ?? node.video;
    const items = Array.isArray(attachments) ? attachments : [attachments];
    if (!items.length || items.length > 40) throw new ThreadsError('media');
    const slides = items.map(item => {
        const type = item?.['@type'];
        if (!['ImageObject','VideoObject'].includes(type) || item.isAccessibleForFree === false ||
            !cdnUrl(item.contentUrl)) throw new ThreadsError('media');
        return {type:type === 'VideoObject' ? 'video' : 'photo', url:item.contentUrl};
    });
    return {title:typeof node.articleBody === 'string' ? node.articleBody.slice(0, 950).toWellFormed() : '', slides};
}

// Read data blocks only. Never evaluate page scripts or search the whole
// document for media URLs: the page can include unrelated replies and feeds.
function extractPost(html, post) {
    if (!threadsPath(post, true)) throw new ThreadsError('redirect');
    const [, handle, , code] = post.split('/');
    const scripts = /<script\b[^>]{0,2048}>/gi;
    let match, structured;
    while ((match = scripts.exec(html))) {
        const end = html.indexOf('</script>', scripts.lastIndex);
        if (end === -1) break;
        const body = html.slice(scripts.lastIndex, end);
        scripts.lastIndex = end + 9;
        if (!body.includes(code)) continue;
        let data;
        try { data = JSON.parse(body); } catch { continue; }
        for (const node of objects(data)) {
            if (node['@type'] === 'SocialMediaPosting' && redirectPath(node.url) === post &&
                (node.associatedMedia || node.video)) structured = node;
            if (node.code !== code || typeof node.user?.username !== 'string' ||
                '@' + node.user.username.toLowerCase() !== handle) continue;
            if (node.user.is_private || node.is_private || node.is_live || node.has_drm) throw new ThreadsError('media');
            if (!node.carousel_media && !node.video_versions && !node.image_versions2 && node.media_type !== 19) continue;
            const carousel = node.media_type === 8 || node.carousel_media_count > 0 || node.carousel_media?.length;
            const album = carousel ? node.carousel_media : [node];
            if (!Array.isArray(album) || !album.length || album.length > 40 ||
                (carousel && node.carousel_media_count != null && node.carousel_media_count !== album.length)) {
                throw new ThreadsError('media');
            }
            const title = typeof node.caption?.text === 'string' ? node.caption.text.slice(0, 950).toWellFormed() : '';
            return {title, slides: album.map(slide)};
        }
    }
    return structured ? structuredPost(structured) : null;
}

async function readBody(response, budget, write, allowEmpty = false) {
    if (allowEmpty && response.status === 200 && !response.body) return 0;
    const declared = response.headers.get('content-length');
    if (response.status !== 200 || !response.body || budget <= 0 ||
        (declared !== null && (!/^\d+$/.test(declared) || Number(declared) > budget))) {
        await response.body?.cancel();
        throw new ThreadsError(response.status === 429 ? 'rate' : 'media');
    }
    let size = 0;
    for await (const bytes of response.body) {
        size += bytes.length;
        if (size > budget) throw new ThreadsError('media');
        await write(bytes);
    }
    if ((!size && !allowEmpty) || (declared !== null && !response.headers.has('content-encoding') && size !== Number(declared))) {
        throw new ThreadsError('media');
    }
    return size;
}

function retryDelay(value) {
    if (!value) return 2000;
    const ms = /^\d+$/.test(value) ? Number(value) * 1000 : Date.parse(value) - Date.now();
    return Number.isFinite(ms) ? Math.max(ms, 2000) : Infinity;
}

async function downloadThreads(source, dir, signal, request = fetch, wait = delay) {
    if (!threadsPath(source)) throw new ThreadsError('redirect');
    const deadline = AbortSignal.any([signal, AbortSignal.timeout(600_000)]);
    const get = (url, timeout, headers) => request(url, {
        signal: AbortSignal.any([deadline, AbortSignal.timeout(timeout)]),
        credentials: 'omit', redirect: 'manual', referrerPolicy: 'no-referrer',
        headers: {'User-Agent':'KitsuMori/1.0', ...headers},
    });

    let post = source;
    let redirects = 0;
    let retry = true;
    let embed = false;
    let slash = '';
    let result;
    for (;;) {
        const short = !threadsPath(post, true);
        let response;
        try {
            response = await get(threadsOrigin + post + (embed ? '/embed' : '') + slash, 15_000,
                short ? undefined : pageHeaders);
        } catch (error) {
            if (!retry || deadline.aborted) throw error;
            retry = false;
            await wait(2000, undefined, {signal:deadline});
            continue;
        }
        const {status} = response;
        if ([301,302,303,307,308].includes(status) && response.headers.has('location')) {
            await response.body?.cancel();
            if (++redirects > 3) throw new ThreadsError('redirect');
            const location = response.headers.get('location');
            if (!short) {
                // A direct post or embed may add a trailing slash, never change the post.
                const target = post + (embed ? '/embed/' : '/');
                const path = location.split(/[?#]/, 1)[0];
                if (slash || (path !== target && path !== threadsOrigin + target)) throw new ThreadsError('redirect');
                slash = '/';
                continue;
            }
            const next = redirectPath(location);
            if (!next || (redirects === 3 && !threadsPath(next, true))) throw new ThreadsError('redirect');
            post = next;
            continue;
        }
        if (status === 200) {
            const chunks = [];
            await readBody(response, 8 * 1024 * 1024, bytes => chunks.push(bytes), true);
            const html = Buffer.concat(chunks).toString('utf8');
            // A blank app shell alone says nothing about regional availability.
            if (/\b(?:BarcelonaGeoBlockRoute|BarcelonaGeoBlockedErrorRoot)\b/.test(html)) {
                throw new ThreadsError('region');
            }
            if (!short) {
                result = extractPost(html, post);
                if (result) break;
                if (embed) throw new ThreadsError('missing');
                embed = true;
                slash = '';
                continue;
            }
        } else {
            await response.body?.cancel();
        }
        // A short link returning HTML without a redirect can be transient.
        const ms = retryDelay(response.headers.get('retry-after'));
        if (retry && ms <= 5000 && ((short && status >= 200 && status < 400) ||
            [408,429,500,502,503,504].includes(status))) {
            retry = false;
            await wait(ms, undefined, {signal:deadline});
            continue;
        }
        throw new ThreadsError(status === 429 ? 'rate' : short ? 'redirect' : 'missing');
    }

    let remaining = limit - 1;
    const items = [];
    for (const {type, url} of result.slides) {
        const response = await get(url, 180_000);
        const mime = response.headers.get('content-type')?.split(';')[0].trim().toLowerCase();
        if (response.status === 200 && !(type === 'video' ? mime === 'video/mp4'
            : ['image/jpeg','image/png','image/webp','image/avif'].includes(mime))) {
            await response.body?.cancel();
            throw new ThreadsError('media');
        }
        const budget = type === 'photo' ? Math.min(remaining, photoLimit) : remaining;
        const file = await fs.promises.open(dir + '/' + itemName(items.length, type), 'wx', 0o600);
        try {
            const size = await readBody(response, budget, bytes => file.writeFile(bytes));
            remaining -= size;
            items.push({type, size});
        } finally {
            await file.close();
        }
    }
    return {post, title:result.title, items};
}

module.exports = {downloadThreads, extractPost, ThreadsError};
