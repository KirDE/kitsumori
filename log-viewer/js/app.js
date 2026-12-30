'use strict';

const $ = selector => document.querySelector(selector);
const storageKey = 'log-viewer:' + location.pathname;
const sources = {
    log: ['Core', 'Cpu'], instaLog: ['Instagram', 'Camera'], gptLog: ['ChatGPT', 'MessageSquareText'],
    geminiLog: ['Gemini', 'Sparkles'], qwenLog: ['Qwen', 'Bot'], spotifyLog: ['Spotify', 'AudioLines'],
    alerts_log: ['Alerts', 'Bell'], hanabie_log: ['Shop', 'ShoppingBag'], archive: ['Other archives', 'Archive']
};
const sourceInfo = type => Object.hasOwn(sources, type) ? sources[type] : [type.replaceAll(/[_-]/g, ' '), 'Logs'];
const state = { type: '', month: '', bot: '', months: {}, page: 1, level: '', search: '' };
const list = $('#logs-list-wrapper');
let currentRequest, searchTimer, toastTimer;

function node(tag, className = '', text) {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
}

function icon(name) {
    return lucide.createElement(lucide[name] || lucide.Logs);
}

function button(label, symbol, handler) {
    const el = node('button');
    el.type = 'button';
    if (symbol) el.append(icon(symbol));
    el.append(label);
    el.addEventListener('click', handler);
    return el;
}

function toast(message) {
    clearTimeout(toastTimer);
    $('#toast').textContent = message;
    $('#toast').hidden = false;
    toastTimer = setTimeout(() => { $('#toast').hidden = true; }, 2500);
}

function apiUrl(action, args = {}) {
    return 'api.php?' + new URLSearchParams({action, ...args});
}

async function api(action, args = {}, options = {}) {
    const response = await fetch(apiUrl(action, args), {cache: 'no-store', ...options});
    const result = await response.json().catch(() => {
        throw new Error('Invalid response from the log viewer. Please try again.');
    });
    if (options.signal?.aborted) throw new DOMException('Cancelled', 'AbortError');
    if (response.status === 401 && action !== 'login') loginScreen('Sign in again to continue.');
    if (!response.ok || result.error) throw new Error(result.error || 'Unable to load logs.');
    return result;
}

function loginScreen(message = '') {
    currentRequest?.abort();
    clearTimeout(searchTimer);
    state.search = state.level = '';
    $('#search-bar').value = '';
    $('#password-input').value = '';
    $('#login-error').textContent = message;
    $('#app-layout').hidden = true;
    $('#login-screen').hidden = false;
    list.replaceChildren();
    $('#password-input').focus();
}

$('#login-form').addEventListener('submit', async event => {
    event.preventDefault();
    const submit = $('#login-form button');
    submit.disabled = true;
    try {
        await api('login', {}, {
            method: 'POST', headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({password: $('#password-input').value})
        });
        $('#password-input').value = '';
        showViewer();
    } catch (error) {
        loginScreen(error.message);
    } finally {
        submit.disabled = false;
    }
});

$('#logout-button').addEventListener('click', async () => {
    try {
        await api('logout');
        loginScreen();
    } catch (error) {
        toast(error.message);
    }
});

function showViewer() {
    $('#login-screen').hidden = true;
    $('#app-layout').hidden = false;
    try {
        const saved = JSON.parse(localStorage.getItem(storageKey));
        state.type = saved?.type || '';
        state.month = saved?.month || '';
        state.bot = typeof saved?.bot === 'string' ? saved.bot : '';
    } catch { /* Storage is optional. */ }
    state.page = 1;
    load(true);
}

function select(type, month = state.month) {
    state.type = type;
    const available = state.months[type] || [];
    state.month = available.includes(month) ? month : (available[0] || '');
    $('#mobile-type').value = type;
    $('#current-title').textContent = type ? sourceInfo(type)[0] + ' Logs' : 'Logs';
    for (const tab of document.querySelectorAll('#log-type-tabs button')) {
        tab.setAttribute('aria-current', String(tab.dataset.type === type));
    }
    const picker = $('#months-list');
    picker.replaceChildren();
    picker.disabled = !available.length;
    const format = new Intl.DateTimeFormat('en', {month: 'long', year: 'numeric'});
    for (const value of available) {
        picker.add(new Option(format.format(new Date(value + '-01T12:00:00')), value));
    }
    picker.value = state.month;
    if (type) {
        try {
            localStorage.setItem(storageKey, JSON.stringify({type, month: state.month, bot: state.bot}));
        } catch { /* Reload falls back to the first available source. */ }
    }
}

function catalogue({logTypes, availableLogs, bots = []}) {
    state.months = availableLogs;
    const picker = $('#bot-list');
    picker.replaceChildren(new Option('All bots', ''));
    for (const bot of bots) picker.add(new Option(bot, bot));
    // Keep an archived bot selected when it is no longer configured.
    if (state.bot && !bots.includes(state.bot)) picker.add(new Option(state.bot, state.bot));
    picker.value = state.bot;
    const nav = $('#log-type-tabs');
    const mobile = $('#mobile-type');
    nav.replaceChildren();
    mobile.replaceChildren();
    mobile.disabled = !logTypes.length;
    for (const type of logTypes) {
        const [name, symbol] = sourceInfo(type);
        const tab = button(name, symbol, () => changeType(type));
        tab.dataset.type = type;
        tab.setAttribute('aria-label', name + ' Logs');
        nav.append(tab);
        mobile.add(new Option(name + ' Logs', type));
    }
    select(logTypes.includes(state.type) ? state.type : (logTypes[0] || ''));
}

function changeType(type) {
    if (type === state.type) return;
    select(type);
    $('#search-bar').value = state.level = '';
    newPage();
}

function newPage(page = 1) {
    state.page = page;
    load();
}

function turnPage(direction) {
    newPage(state.page + direction);
    $('#viewer').scrollIntoView({block: 'start'});
}

function pagination(total, limit) {
    const start = (state.page - 1) * limit;
    const format = n => n.toLocaleString('en');
    $('#pagination-info').textContent = total
        ? format(start + 1) + '–' + format(Math.min(total, start + limit)) + ' of ' + format(total)
        : '0 entries';
    $('#prev-page').disabled = $('#back-page').disabled = start <= 0;
    $('#next-page').disabled = $('#forward-page').disabled = start + limit >= total;
    $('.footer').hidden = total <= limit;
}

function empty(message, retry) {
    const panel = node('div', 'empty');
    panel.append(icon(retry ? 'CircleAlert' : 'Inbox'), node('p', '', message));
    if (retry) panel.append(button('Try again', 'RefreshCw', () => load(true)));
    list.replaceChildren(panel);
}

async function load(refresh = false) {
    clearTimeout(searchTimer);
    currentRequest?.abort();
    currentRequest = new AbortController();
    const {signal} = currentRequest;
    list.replaceChildren();
    pagination(0, 0);
    $('#pagination-info').textContent = 'Loading…';
    for (const el of document.querySelectorAll('[data-level]')) {
        el.setAttribute('aria-pressed', String(el.dataset.level === state.level));
    }
    try {
        if (refresh || !state.type) catalogue(await api('init', {}, {signal}));
        if (!state.month) {
            pagination(0, 0);
            return empty('No log files available.');
        }
        state.search = $('#search-bar').value.trim();
        const {type, month, bot, page, search, level} = state;
        const result = await api('get_entries', {type, month, bot, page, search, level, limit: 25}, {signal});
        const picker = $('#bot-list');
        const listed = new Set(Array.from(picker.options, option => option.value));
        for (const owner of result.bots || []) {
            if (!listed.has(owner)) picker.add(new Option(owner, owner));
        }
        state.page = result.page;
        pagination(result.total, result.limit);
        if (!result.entries.length) return empty('No matching entries in this month.');
        const rows = result.entries.map(entry => card(entry, {type, month, bot, id: entry.id}, signal));
        list.replaceChildren(...rows);
    } catch (error) {
        if (signal.aborted) return;
        $('#pagination-info').textContent = 'Could not load entries';
        empty(error.message, true);
    }
}

$('#refresh-button').addEventListener('click', () => load(true));
$('#mobile-type').addEventListener('change', event => changeType(event.target.value));
$('#bot-list').addEventListener('change', event => {
    state.bot = event.target.value;
    select(state.type);
    newPage();
});
$('#months-list').addEventListener('change', event => {
    select(state.type, event.target.value);
    newPage();
});
$('#search-bar').addEventListener('input', () => {
    currentRequest?.abort();
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => newPage(), 260);
});
for (const el of document.querySelectorAll('[data-level]')) {
    el.addEventListener('click', () => {
        state.level = el.dataset.level;
        newPage();
    });
}
for (const id of ['#prev-page', '#back-page']) $(id).addEventListener('click', () => turnPage(-1));
for (const id of ['#next-page', '#forward-page']) $(id).addEventListener('click', () => turnPage(1));

function sizeLabel(bytes) {
    if (bytes < 1024) return bytes + ' B';
    return bytes < 1048576 ? (bytes / 1024).toFixed(1) + ' KiB' : (bytes / 1048576).toFixed(1) + ' MiB';
}

function card(entry, ref, signal) {
    const article = node('article', 'log-card');
    const header = node('button', 'log-header');
    const [day, clock] = entry.timestamp.split(' ');
    const time = node('time');
    time.dateTime = entry.timestamp.replace(' ', 'T');
    time.append(node('strong', '', clock), day);
    const summary = node('span', 'summary');
    const headline = node('span', 'headline');
    if (!ref.bot) {
        const origin = node('span', entry.bot ? 'origin' : 'origin unknown', entry.bot || 'Unattributed');
        origin.title = entry.bot || 'Platform or legacy record without a bot identity';
        headline.append(origin);
    }
    headline.append(node('strong', '', entry.title));
    summary.append(headline);
    const snippet = Object.values(entry.preview || {}).find(Boolean);
    if (entry.subtitle) summary.append(node('small', '', entry.subtitle));
    if (snippet && !entry.subtitle.includes(snippet.slice(0, 60))) {
        summary.append(node('small', 'snippet', snippet.slice(0, 160)));
    }
    header.append(time, node('span', 'badge ' + entry.badge, entry.badge), summary,
        node('span', 'size', sizeLabel(entry.bytes)), icon('ChevronDown'));
    const body = node('div', 'log-body');
    body.hidden = true;
    header.setAttribute('aria-expanded', 'false');
    header.addEventListener('click', () => {
        body.hidden = !body.hidden;
        header.setAttribute('aria-expanded', String(!body.hidden));
        article.classList.toggle('expanded', !body.hidden);
        if (!body.hidden && !body.childElementCount) showDetails(body, entry, ref, signal);
    });
    article.append(header, body);
    return article;
}

function showDetails(body, entry, ref, signal) {
    const metadata = node('dl');
    for (const [label, value] of Object.entries(entry.details)) {
        const pair = node('div');
        pair.append(node('dt', '', label), node('dd', '', value));
        metadata.append(pair);
    }
    if (metadata.childElementCount) body.append(metadata);
    for (const [label, value] of Object.entries(entry.preview || {})) {
        if (!value) continue;
        const preview = node('div', 'preview');
        const text = node('p', '', value);
        text.dir = 'auto';
        preview.append(node('h3', '', label), text);
        if (value.length > 240 || value.split('\n').length > 5) {
            const short = value.split('\n').slice(0, 5).join('\n').slice(0, 240) + '…';
            text.textContent = short;
            const toggle = button('Show more', '', () => {
                const expand = toggle.getAttribute('aria-expanded') === 'false';
                text.textContent = expand ? value : short;
                toggle.textContent = expand ? 'Show less' : 'Show more';
                toggle.setAttribute('aria-expanded', String(expand));
            });
            toggle.setAttribute('aria-expanded', 'false');
            preview.append(toggle);
        }
        body.append(preview);
    }

    const media = node('div', 'media');
    media.hidden = true;
    const raw = node('div');
    body.append(media, raw);
    async function openPart(part) {
        const tools = node('div', 'tools');
        const download = node('a', 'button');
        download.href = apiUrl('download', ref);
        download.download = '';
        download.append(icon('Download'), 'Download full');
        tools.append(node('h3', '', entry.response_label || 'Log content'), download);
        raw.replaceChildren(tools, node('p', '', 'Loading…'));
        try {
            const result = await api('entry', {...ref, part}, {signal});
            if (part === 0 && result.media?.length && !media.childElementCount) renderMedia(media, result.media);
            const {content, parts} = result;
            if (parts > 1) {
                const prev = button('', 'ChevronLeft', () => openPart(part - 1));
                const next = button('', 'ChevronRight', () => openPart(part + 1));
                prev.setAttribute('aria-label', 'Previous part');
                next.setAttribute('aria-label', 'Next part');
                prev.disabled = part === 0;
                next.disabled = part === parts - 1;
                const jump = node('input');
                jump.type = 'number';
                jump.min = '1';
                jump.max = String(parts);
                jump.value = String(part + 1);
                jump.setAttribute('aria-label', 'Part number');
                jump.addEventListener('keydown', event => {
                    if (event.key === 'Enter' && jump.value && jump.reportValidity()) openPart(jump.valueAsNumber - 1);
                });
                const pager = node('div', 'actions parts');
                pager.append(prev, 'Part', jump, 'of ' + parts, next);
                tools.append(pager);
            }
            const copy = button(parts > 1 ? 'Copy part' : 'Copy', 'Copy', async () => {
                try {
                    await navigator.clipboard.writeText(content);
                    toast('Copied to clipboard');
                } catch { toast('Clipboard unavailable'); }
            });
            tools.insertBefore(copy, download);
            const code = node('pre', 'code-block', parts === 1 ? formatResponse(content) : content);
            code.tabIndex = 0;
            raw.replaceChildren(tools, code);
        } catch (error) {
            if (signal.aborted) return;
            raw.replaceChildren(node('p', 'problem', error.message), button('Retry', 'RefreshCw', () => openPart(part)));
        }
    }
    openPart(0);
}

// Make media available as actions only. Never preload a remote URL or start a render.
function renderMedia(container, groups) {
    let group = 0, index = 0, actions;
    const more = button('More formats', 'ChevronDown', append);
    function append() {
        let budget = 40;
        more.remove();
        while (group < groups.length && budget > 0) {
            const {label, links} = groups[group];
            if (index === 0) {
                actions = node('div', 'actions');
                container.append(node('h3', '', label), actions);
            }
            while (index < links.length && budget-- > 0) {
                const variant = links[index++];
                let target;
                try { target = new URL(variant.url); } catch { continue; }
                if (!['https:', 'http:'].includes(target.protocol)) continue;
                const link = node('a', 'button');
                link.href = target.href;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                link.title = variant.url;
                link.append(node('span', '', variant.label), icon('ExternalLink'));
                actions.append(link);
            }
            if (index === links.length) {
                group++;
                index = 0;
            }
        }
        if (group < groups.length) container.append(more);
    }
    append();
    container.hidden = false;
}

// Only one bounded part can reach this formatter. Preserve integer literals and
// duplicate keys, and avoid expanding deeply nested JSON into megabytes of padding.
function formatResponse(body) {
    if (!body) return '(empty body)';
    if (!/^\s*[{[]/.test(body)) return body;
    try { JSON.parse(body); } catch { return body; }
    const tokens = body.match(/"(?:[^"\\]|\\.)*"|[{}[\],:]|[^\s{}[\],:"]+/g);
    if (!tokens || tokens.length > 5000) return body;
    let depth = 0, result = '';
    const newline = () => '\n' + '  '.repeat(depth);
    for (const [index, token] of tokens.entries()) {
        if (token === '[' || token === '{') {
            depth++;
            if (depth > 32) return body;
            result += token;
            if (!['}', ']'].includes(tokens[index + 1])) result += newline();
        } else if (token === ']' || token === '}') {
            depth--;
            if (!['{', '['].includes(tokens[index - 1])) result += newline();
            result += token;
        } else if (token === ',') result += token + newline();
        else if (token === ':') result += ': ';
        else result += token;
        if (result.length > 100000) return body;
    }
    return result;
}

lucide.createIcons();
api('status').then(result => result.authenticated ? showViewer() : $('#password-input').focus())
    .catch(error => loginScreen(error.message));
