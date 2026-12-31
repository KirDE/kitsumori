'use strict';

const {createHash} = require('node:crypto');

const limit = 1_900_000_000;
const chunk = 256 * 1024;
const videoId = /^[a-zA-Z0-9_-]{11}$/;
const leaseId = /^[a-f0-9]{32}$/;
const tokenPattern = /^[a-zA-Z0-9_-]{43,128}$/;
const digest = () => createHash('sha256');

const threadsOrigin = 'https://www.threads.com';
const photoLimit = 10_000_000;
const threadsFailures = new Set(['redirect', 'rate', 'missing', 'media', 'region']);
function threadsPath(value, direct = false) {
    return typeof value === 'string' && value.length + threadsOrigin.length <= 2048 &&
        (/^\/@[a-z0-9_]+(?:\.[a-z0-9_]+)*\/post\/[\w-]+$/.test(value) ||
            (!direct && /^\/(?:share|t)\/[\w-]+$/.test(value)));
}

// Neither peer accepts a filename, an arbitrary URL or a partial list from the other.
const itemName = (index, type) => 'item-' + index + (type === 'photo' ? '.jpg' : '.mp4');
function albumManifest(source, {post, items, title}) {
    if (!threadsPath(post, true) || (threadsPath(source, true) && source !== post) ||
        typeof title !== 'string' || Buffer.byteLength(title) > 4096 ||
        !Array.isArray(items) || !items.length || items.length > 40) throw Error();
    let total = 0;
    return {post, title, items: items.map(({type, size}) => {
        if (!['photo','video'].includes(type) || !Number.isSafeInteger(size) || size <= 0 ||
            (type === 'photo' && size > photoLimit) || (total += size) >= limit) throw Error();
        return {type, size};
    })};
}

module.exports = {limit, chunk, videoId, leaseId, tokenPattern, digest,
    threadsOrigin, threadsPath, threadsFailures, photoLimit, itemName, albumManifest};
