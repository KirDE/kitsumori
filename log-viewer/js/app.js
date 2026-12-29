// Global State Management
const state = {
    authenticated: false,
    logTypes: [],
    availableLogs: {},
    activeType: '',
    activeMonth: '',
    searchQuery: '',
    activeLevel: '', // Filter by: success, info, warning, error or empty (all)
    currentPage: 1,
    limit: 50,
    totalEntries: 0
};

// DOM Elements
const DOM = {
    loginScreen: document.getElementById('login-screen'),
    loginForm: document.getElementById('login-form'),
    passwordInput: document.getElementById('password-input'),
    loginError: document.getElementById('login-error'),
    appLayout: document.getElementById('app-layout'),
    logoutButton: document.getElementById('logout-button'),
    tabsList: document.getElementById('log-type-tabs'),
    monthsList: document.getElementById('months-list'),
    searchBar: document.getElementById('search-bar'),
    levelBtns: document.querySelectorAll('.level-btn'),
    refreshBtn: document.getElementById('refresh-button'),
    logsListWrapper: document.getElementById('logs-list-wrapper'),
    paginationContainer: document.getElementById('pagination-container'),
    paginationInfo: document.getElementById('pagination-info'),
    prevPage: document.getElementById('prev-page'),
    nextPage: document.getElementById('next-page'),
    toast: document.getElementById('toast')
};

// Initialize App
document.addEventListener('DOMContentLoaded', () => {
    lucide.createIcons();
    checkAuthentication();
    setupEventListeners();
});

// Setup Event Listeners
function setupEventListeners() {
    // Login Handler
    DOM.loginForm.addEventListener('submit', (e) => {
        e.preventDefault();
        submitLogin(DOM.passwordInput.value);
    });

    // Logout Handler
    DOM.logoutButton.addEventListener('click', submitLogout);

    // Search input with debounce
    let debounceTimer;
    DOM.searchBar.addEventListener('input', (e) => {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(() => {
            state.searchQuery = e.target.value;
            state.currentPage = 1;
            loadEntries();
        }, 300);
    });

    // Level filters toggling
    DOM.levelBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            const level = btn.getAttribute('data-level');
            
            if (state.activeLevel === level) {
                // Toggle off
                state.activeLevel = '';
                btn.classList.remove('active');
            } else {
                // Clear others, toggle on this one
                DOM.levelBtns.forEach(b => b.classList.remove('active'));
                state.activeLevel = level;
                btn.classList.add('active');
            }
            state.currentPage = 1;
            loadEntries();
        });
    });

    // Refresh button
    DOM.refreshBtn.addEventListener('click', () => {
        loadEntries();
    });

    // Entry actions. The page's CSP forbids inline handlers.
    DOM.logsListWrapper.addEventListener('click', (e) => {
        const copyButton = e.target.closest('.copy-btn');
        if (copyButton) {
            copyLogContent(copyButton, copyButton.dataset.idx);
            return;
        }
        const header = e.target.closest('.log-header');
        if (header && (e.target.closest('.toggle-arrow') || !e.target.closest('.log-header-actions'))) {
            toggleEntry(header.dataset.idx);
        }
    });

    // Pagination buttons
    DOM.prevPage.addEventListener('click', () => {
        if (state.currentPage > 1) {
            state.currentPage--;
            loadEntries();
        }
    });

    DOM.nextPage.addEventListener('click', () => {
        if (state.currentPage * state.limit < state.totalEntries) {
            state.currentPage++;
            loadEntries();
        }
    });
}

// Fetch wrapper
async function apiCall(endpoint, options = {}) {
    try {
        const response = await fetch(endpoint, options);
        if (response.status === 401 && endpoint !== 'api.php?action=login') {
            // Unauthorized - show login
            showLoginScreen();
            return null;
        }
        return await response.json();
    } catch (err) {
        console.error('API call failed:', err);
        return null;
    }
}

// Check active authentication status
async function checkAuthentication() {
    const data = await apiCall('api.php?action=status');
    if (data && data.authenticated) {
        showAppLayout();
    } else {
        showLoginScreen();
    }
}

// Submit Login Password
async function submitLogin(password) {
    DOM.loginError.style.display = 'none';
    const data = await apiCall('api.php?action=login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ password })
    });

    if (data && data.success) {
        showAppLayout();
    } else {
        DOM.loginError.textContent = data?.error || 'Log viewer is temporarily unavailable. Please try again later.';
        DOM.loginError.style.display = 'block';
        DOM.passwordInput.classList.add('error');
        setTimeout(() => DOM.passwordInput.classList.remove('error'), 400);
    }
}

// Submit Logout
async function submitLogout() {
    const data = await apiCall('api.php?action=logout');
    if (data && data.success) {
        showLoginScreen();
    }
}

// UI transitions
function showLoginScreen() {
    DOM.loginScreen.classList.remove('opacity-0');
    DOM.loginScreen.classList.add('opacity-100');
    DOM.loginScreen.style.display = 'flex';
    DOM.appLayout.style.display = 'none';
    DOM.passwordInput.value = '';
    state.authenticated = false;
}

function showAppLayout() {
    DOM.loginScreen.classList.remove('opacity-100');
    DOM.loginScreen.classList.add('opacity-0');
    setTimeout(() => {
        DOM.loginScreen.style.display = 'none';
    }, 300);
    DOM.appLayout.style.display = 'flex';
    state.authenticated = true;
    loadInitData();
}

// Load initialization config (log types & months)
async function loadInitData() {
    const data = await apiCall('api.php?action=init');
    if (!data) return;

    state.logTypes = data.logTypes || [];
    state.availableLogs = data.availableLogs || {};

    if (state.logTypes.length > 0) {
        // Set default selected log type if empty or invalid
        if (!state.activeType || !state.logTypes.includes(state.activeType)) {
            state.activeType = state.logTypes[0];
        }
        
        // Set default selected month for that type
        const monthsForType = state.availableLogs[state.activeType] || [];
        if (monthsForType.length > 0) {
            state.activeMonth = monthsForType[0];
        } else {
            state.activeMonth = '';
        }

        renderTabs();
        renderMonths();
        loadEntries();
    } else {
        DOM.logsListWrapper.innerHTML = `
            <div class="no-entries py-20 text-center bg-white/2 border border-dashed border-borderGlass rounded-2xl text-textMuted">
                <i data-lucide="folder-open" class="w-12 h-12 mx-auto mb-4 opacity-50"></i>
                <p>No log files found in the logs directory.</p>
            </div>
        `;
        lucide.createIcons();
    }
}

// Render top log type tabs
function renderTabs() {
    DOM.tabsList.innerHTML = '';
    state.logTypes.forEach(type => {
        const btn = document.createElement('button');
        
        // Format type name nicely
        let displayName = type;
        let iconName = 'file-text';
        
        if (type === 'log') { displayName = 'Core Logs'; iconName = 'cpu'; }
        else if (type === 'instaLog') { displayName = 'Instagram Logs'; iconName = 'instagram'; }
        else if (type === 'gptLog') { displayName = 'ChatGPT Logs'; iconName = 'message-square'; }
        else if (type === 'geminiLog') { displayName = 'Gemini Logs'; iconName = 'sparkles'; }
        else if (type === 'spotifyLog') { displayName = 'Spotify Logs'; iconName = 'music'; }
        else if (type === 'hanabie_log') { displayName = 'Hanabie Logs'; iconName = 'shopping-bag'; }
        else if (type === 'alerts_log') { displayName = 'Alert Logs'; iconName = 'bell'; }
        
        btn.className = `tab-item px-5 py-2.5 bg-white/5 border border-white/10 rounded-xl text-textSecondary text-sm font-semibold cursor-pointer transition-all duration-300 flex items-center gap-2 hover:bg-white/10 hover:text-textPrimary hover:border-white/20`;
        
        if (state.activeType === type) {
            btn.className += ' bg-purple-600/20 border-accentPrimary text-accentPrimary shadow-[0_0_15px_rgba(168,85,247,0.15)] active-tab';
        }
        
        btn.innerHTML = `<i data-lucide="${iconName}" class="w-4 h-4"></i> ${displayName}`;
        
        btn.addEventListener('click', () => {
            if (state.activeType !== type) {
                state.activeType = type;
                
                // Set active month to first available for new type
                const months = state.availableLogs[type] || [];
                state.activeMonth = months.length > 0 ? months[0] : '';
                state.currentPage = 1;
                
                document.querySelectorAll('.tab-item').forEach(el => {
                    el.classList.remove('bg-purple-600/20', 'border-accentPrimary', 'text-accentPrimary', 'shadow-[0_0_15px_rgba(168,85,247,0.15)]', 'active-tab');
                });
                btn.classList.add('bg-purple-600/20', 'border-accentPrimary', 'text-accentPrimary', 'shadow-[0_0_15px_rgba(168,85,247,0.15)]', 'active-tab');
                
                renderMonths();
                loadEntries();
            }
        });
        
        DOM.tabsList.appendChild(btn);
    });
    lucide.createIcons({ attrs: { class: 'lucide-icon' } });
}

// Render months selection in sidebar
function renderMonths() {
    DOM.monthsList.innerHTML = '';
    const months = state.availableLogs[state.activeType] || [];
    
    if (months.length === 0) {
        DOM.monthsList.innerHTML = '<div class="text-textMuted text-xs p-2">No logs archive found</div>';
        return;
    }
    
    months.forEach(month => {
        const btn = document.createElement('button');
        btn.className = `month-item w-full p-4 rounded-xl bg-transparent border border-transparent text-textSecondary text-sm font-semibold cursor-pointer transition-all duration-200 flex items-center gap-3 hover:bg-white/5 hover:text-textPrimary`;
        
        if (state.activeMonth === month) {
            btn.className += ' bg-white/5 border-white/10 text-textPrimary font-bold active-month';
        }
        
        // Translate 2026-06 to readable month
        const [year, monthNum] = month.split('-');
        const dateObj = new Date(year, parseInt(monthNum) - 1, 1);
        const monthName = dateObj.toLocaleString('en-US', { month: 'long' });
        
        const iconColorClass = state.activeMonth === month ? 'text-accentPrimary' : 'text-textMuted';
        btn.innerHTML = `<i data-lucide="calendar" class="w-4 h-4 ${iconColorClass}"></i> ${monthName} ${year}`;
        
        btn.addEventListener('click', () => {
            if (state.activeMonth !== month) {
                state.activeMonth = month;
                state.currentPage = 1;
                
                document.querySelectorAll('.month-item').forEach(el => {
                    el.classList.remove('bg-white/5', 'border-white/10', 'text-textPrimary', 'font-bold', 'active-month');
                    const icon = el.querySelector('i');
                    if (icon) {
                        icon.classList.remove('text-accentPrimary');
                        icon.classList.add('text-textMuted');
                    }
                });
                btn.classList.add('bg-white/5', 'border-white/10', 'text-textPrimary', 'font-bold', 'active-month');
                const activeIcon = btn.querySelector('i');
                if (activeIcon) {
                    activeIcon.classList.remove('text-textMuted');
                    activeIcon.classList.add('text-accentPrimary');
                }
                
                loadEntries();
            }
        });
        
        DOM.monthsList.appendChild(btn);
    });
    lucide.createIcons();
}

// Fetch logs data and render list
async function loadEntries() {
    if (!state.activeType || !state.activeMonth) {
        DOM.logsListWrapper.innerHTML = `
            <div class="no-entries py-20 text-center bg-white/2 border border-dashed border-borderGlass rounded-2xl text-textMuted">
                <i data-lucide="file-warning" class="w-12 h-12 mx-auto mb-4 opacity-50"></i>
                <p>Please select a log type and month.</p>
            </div>
        `;
        DOM.paginationContainer.style.display = 'none';
        return;
    }

    // Show loading spinner
    DOM.logsListWrapper.innerHTML = `
        <div class="loading-overlay flex items-center justify-center p-20 text-textSecondary gap-3 text-base">
            <div class="spinner w-6 h-6 border-2 border-white/10 border-t-accentPrimary rounded-full animate-spin"></div>
            <span>Loading logs data...</span>
        </div>
    `;
    DOM.paginationContainer.style.display = 'none';

    const url = `api.php?action=get_entries&type=${state.activeType}&month=${state.activeMonth}&search=${encodeURIComponent(state.searchQuery)}&level=${state.activeLevel}&page=${state.currentPage}&limit=${state.limit}`;
    const data = await apiCall(url);
    
    if (!data) return;

    state.totalEntries = data.total;
    renderEntries(data.entries);
}

// Render log entries to main section
function renderEntries(entries) {
    DOM.logsListWrapper.innerHTML = '';
    
    if (entries.length === 0) {
        DOM.logsListWrapper.innerHTML = `
            <div class="no-entries py-20 text-center bg-white/2 border border-dashed border-borderGlass rounded-2xl text-textMuted">
                <i data-lucide="search-code" class="w-12 h-12 mx-auto mb-4 opacity-50"></i>
                <p>No log entries match the filters.</p>
            </div>
        `;
        lucide.createIcons();
        return;
    }

    entries.forEach((entry, idx) => {
        const card = document.createElement('div');
        card.className = 'log-card bg-bgGlass border border-borderGlass rounded-2xl overflow-hidden transition-all duration-300 hover:border-white/20 hover:shadow-[0_4px_20px_rgba(0,0,0,0.15)]';
        card.id = `log-card-${idx}`;
        
        // Format subtitle details if present
        const subtitleHTML = entry.subtitle ? `<span class="log-subtitle text-xs text-textSecondary">${escapeHTML(entry.subtitle)}</span>` : '';
        
        // Dynamic styling for badges
        let badgeColorsClass = '';
        if (entry.badge === 'success') badgeColorsClass = 'bg-success shadow-[0_0_10px_rgba(16,185,129,0.5)]';
        else if (entry.badge === 'info') badgeColorsClass = 'bg-info shadow-[0_0_10px_rgba(59,130,246,0.5)]';
        else if (entry.badge === 'warning') badgeColorsClass = 'bg-warning shadow-[0_0_10px_rgba(245,158,11,0.5)]';
        else if (entry.badge === 'error') badgeColorsClass = 'bg-error shadow-[0_0_10px_rgba(239,68,68,0.5)]';

        card.innerHTML = `
            <div class="log-header p-4 sm:p-5 flex flex-wrap items-center gap-x-3 gap-y-1 sm:gap-4 cursor-pointer select-none" data-idx="${idx}">
                <span class="log-badge w-2.5 h-2.5 rounded-full flex-shrink-0 ${badgeColorsClass}"></span>
                <div class="log-title-group flex-1 flex flex-col gap-1 min-w-0">
                    <span class="log-title text-[15px] font-semibold text-textPrimary ${entry.response_label ? '' : 'truncate'}" title="${escapeHTML(entry.title)}">${escapeHTML(entry.title)}</span>
                    ${subtitleHTML}
                </div>
                <span class="log-time w-full order-last pl-[22px] sm:w-auto sm:order-none sm:pl-0 text-xs md:text-sm text-textMuted font-medium tabular-nums">${escapeHTML(entry.timestamp)}${entry.response_label ? ' UTC' : ''}</span>
                <div class="log-header-actions flex items-center gap-3">
                    <button class="log-btn copy-btn bg-transparent border-none text-textMuted w-9 h-9 rounded-lg flex items-center justify-center cursor-pointer transition-all duration-200 hover:bg-white/5 hover:text-textPrimary" title="Copy Content" data-idx="${idx}">
                        <i data-lucide="copy" class="w-4 h-4"></i>
                    </button>
                    <button class="log-btn toggle-arrow bg-transparent border-none text-textMuted w-9 h-9 rounded-lg flex items-center justify-center cursor-pointer transition-all duration-200 hover:bg-white/5 hover:text-textPrimary" aria-label="Toggle log details" aria-expanded="false">
                        <i data-lucide="chevron-down" class="chevron-icon w-4.5 h-4.5 transition-transform duration-300 ease-out" style="width: 18px; height: 18px;"></i>
                    </button>
                </div>
            </div>
            <div class="log-body max-h-0 overflow-hidden transition-all duration-300 ease-out bg-black/10">
                <div class="log-body-content p-6 flex flex-col gap-5">
                    <!-- Details Metadata Grid -->
                    ${renderDetailsGrid(entry.details)}
                    
                    <!-- Custom HTML View helper (e.g. Telegram Bubble Mock) -->
                    ${renderTelegramPreview(entry)}
                    
                    ${entry.response_label
                        ? `<h3 class="text-sm font-semibold text-textPrimary">${escapeHTML(entry.response_label)}</h3>`
                        : renderMediaPreview(entry.content)}
                    
                    <!-- Raw Log Block -->
                    <div class="code-container relative bg-black/30 border border-white/5 rounded-2xl p-5 max-h-[65vh] overflow-auto">
                        <code class="code-block font-mono text-xs leading-relaxed text-slate-300 whitespace-pre-wrap break-all" id="raw-content-${idx}"></code>
                    </div>
                </div>
            </div>
        `;

        const code = card.querySelector('.code-block');
        if (entry.response_label) {
            // Format only on first expand/copy, before the delegated click handler.
            // Keep provider HTML and media URLs inert.
            card.querySelector('.log-header').addEventListener('click', () => {
                code.textContent = entry.content === '' ? '(empty body)' : formatResponse(entry.content);
            }, { once: true });
        } else {
            code.innerHTML = formatContent(entry.content);
        }
        DOM.logsListWrapper.appendChild(card);
    });

    // Update pagination values
    updatePagination();
    lucide.createIcons();
}

// Render meta fields
function renderDetailsGrid(details) {
    if (!details || Object.keys(details).length === 0) return '';
    
    let gridHTML = '<div class="details-grid grid grid-cols-[repeat(auto-fill,minmax(220px,1fr))] gap-4">';
    for (const [key, value] of Object.entries(details)) {
        gridHTML += `
            <div class="detail-item bg-white/5 border border-white/5 p-3 rounded-xl">
                <div class="detail-label text-[10px] font-bold text-textMuted uppercase tracking-wider mb-1">${escapeHTML(key)}</div>
                <div class="detail-value text-xs text-textPrimary break-all">${escapeHTML(value)}</div>
            </div>
        `;
    }
    gridHTML += '</div>';
    return gridHTML;
}

// Mock Telegram bubble if sender and message text is detected
function renderTelegramPreview(entry) {
    if (entry.details && entry.details['Sender'] && (entry.details['Message Text'] || entry.details['Callback Data'])) {
        const name = String(entry.details['Sender']);
        const letter = [...name][0].toUpperCase();
        const contentText = entry.details['Message Text'] || `Button clicked: ${entry.details['Callback Data']}`;
        const isCallback = !!entry.details['Callback Data'];
        
        return `
            <div class="telegram-preview bg-[#0e1621]/80 border border-white/5 rounded-2xl p-4 max-w-[550px] mb-2.5">
                <div class="tg-header flex items-center gap-2 mb-2">
                    <div class="tg-avatar w-7 h-7 rounded-full bg-gradient-to-tr from-indigo-600 to-cyan-500 flex items-center justify-center text-white text-xs font-bold">${escapeHTML(letter)}</div>
                    <span class="tg-sender-name text-xs font-bold text-[#5288c1]">@${escapeHTML(name)}</span>
                </div>
                <div class="tg-msg-bubble bg-[#182533] rounded-r-xl rounded-bl-xl px-3.5 py-2.5 text-slate-100 text-[14px] leading-relaxed shadow-[0_1px_2px_rgba(0,0,0,0.2)] break-words" style="${isCallback ? 'font-style: italic; opacity: 0.8; background: #1f2a36;' : ''}">
                    ${escapeHTML(contentText)}
                </div>
            </div>
        `;
    }
    return '';
}

// Render media images directly inside the viewer if found
function renderMediaPreview(content) {
    // Find proxy image links or normal jpg/png links
    const proxyRegex = /https:\/\/api-edge\.smvd\.xyz\/pub\/utils\/proxy_rotate\?u=([a-zA-Z0-9%_-]+)/gi;
    const imgRegex = /https?:\/\/[^\s"'()]+?\.(jpg|jpeg|png|webp|gif)/gi;
    
    let match;
    let previewHTML = '';
    
    // Limit to max 3 preview images
    let count = 0;
    
    // Check proxy URLs first
    while ((match = proxyRegex.exec(content)) !== null && count < 3) {
        try {
            const encodedUrl = match[1];
            const decodedUrl = decodeURIComponent(encodedUrl);
            // Decode from base64 if it's base64 encoded inside query param
            let finalUrl = decodedUrl;
            if (decodedUrl.match(/^[a-zA-Z0-9+/=]+$/)) {
                finalUrl = atob(decodedUrl);
            }
            // Log content is untrusted: never link to javascript: or data: URLs.
            if (!/^https?:\/\//i.test(finalUrl)) continue;
            
            previewHTML += `
                <div class="image-preview-container flex flex-col gap-2 max-w-[400px] bg-black/20 rounded-2xl p-3 border border-borderGlass">
                    <img src="${escapeHTML(match[0])}" alt="Log Attachment" loading="lazy" class="w-full rounded-xl object-cover max-h-[250px] border border-white/5">
                    <a href="${escapeHTML(finalUrl)}" target="_blank" title="${escapeHTML(finalUrl)}" class="text-accentPrimary text-xs truncate hover:underline flex items-center gap-1">
                        <i data-lucide="external-link" style="width:11px; height:11px; display:inline-block; vertical-align:middle; margin-right:4px;"></i> Original Attachment
                    </a>
                </div>
            `;
            count++;
        } catch (e) {}
    }
    
    // Reset index
    imgRegex.lastIndex = 0;
    
    // Check normal image URLs if no proxy images matched
    if (count === 0) {
        while ((match = imgRegex.exec(content)) !== null && count < 3) {
            previewHTML += `
                <div class="image-preview-container flex flex-col gap-2 max-w-[400px] bg-black/20 rounded-2xl p-3 border border-borderGlass">
                    <img src="${escapeHTML(match[0])}" alt="Log Attachment" loading="lazy" class="w-full rounded-xl object-cover max-h-[250px] border border-white/5">
                    <a href="${escapeHTML(match[0])}" target="_blank" class="text-accentPrimary text-xs truncate hover:underline flex items-center gap-1">
                        <i data-lucide="external-link" style="width:11px; height:11px; display:inline-block; vertical-align:middle; margin-right:4px;"></i> View Full Size
                    </a>
                </div>
            `;
            count++;
        }
    }
    
    return previewHTML;
}

// Formats/prettifies content (e.g. JSON spacing)
function formatContent(content) {
    if (content.startsWith('{') && content.endsWith('}')) {
        try {
            const parsed = JSON.parse(content);
            return escapeHTML(JSON.stringify(parsed, null, 4));
        } catch (e) {}
    }
    return escapeHTML(content);
}

// Reindent valid JSON without converting provider IDs to JS numbers, changing
// key order or losing duplicate keys. Non-JSON bodies stay plain text.
function formatResponse(body) {
    try { JSON.parse(body); } catch { return body; }
    let depth = 0;
    let text = '';
    const newline = () => '\n' + '  '.repeat(depth);
    for (let i = 0; i < body.length; i++) {
        const token = body[i];
        switch (token) {
            case '"': {
                const start = i;
                while (body[++i] !== '"') {
                    if (body[i] === '\\') i++;
                }
                text += JSON.stringify(JSON.parse(body.slice(start, i + 1)));
                break;
            }
            case '{': case '[':
                text += token;
                while (/\s/.test(body[i + 1])) i++;
                if (body[i + 1] === '}' || body[i + 1] === ']') {
                    text += body[++i];
                } else {
                    depth++;
                    text += newline();
                }
                break;
            case '}': case ']': depth--; text += newline() + token; break;
            case ',': text += ',' + newline(); break;
            case ':': text += ': '; break;
            default: if (!/\s/.test(token)) text += token;
        }
    }
    return text;
}

// Expand/Collapse entries
function toggleEntry(idx) {
    const card = document.getElementById(`log-card-${idx}`);
    if (card) {
        const expanded = card.classList.toggle('expanded');
        card.querySelector('.toggle-arrow').setAttribute('aria-expanded', String(expanded));
    }
}

// Update Pagination values and buttons
function updatePagination() {
    if (state.totalEntries === 0) {
        DOM.paginationContainer.style.display = 'none';
        return;
    }
    
    DOM.paginationContainer.style.display = 'flex';
    const start = (state.currentPage - 1) * state.limit + 1;
    const end = Math.min(state.currentPage * state.limit, state.totalEntries);
    
    DOM.paginationInfo.textContent = `Showing ${start}-${end} of ${state.totalEntries} entries`;
    
    DOM.prevPage.disabled = state.currentPage === 1;
    DOM.nextPage.disabled = end >= state.totalEntries;
}

// Copy content function
function copyLogContent(btn, idx) {
    const codeEl = document.getElementById(`raw-content-${idx}`);
    if (!codeEl) return;
    
    const rawText = codeEl.textContent;
    
    navigator.clipboard.writeText(rawText).then(() => {
        // Toast notifications
        showToast();
        
        // Visual Button Feedback
        const originalIcon = btn.innerHTML;
        btn.innerHTML = '<i data-lucide="check" class="w-4 h-4 text-success" style="color: #10b981;"></i>';
        lucide.createIcons();
        
        setTimeout(() => {
            btn.innerHTML = originalIcon;
            lucide.createIcons();
        }, 2000);
    }).catch(err => {
        console.error('Failed to copy text: ', err);
    });
}

// Toast alert visibility
function showToast() {
    DOM.toast.classList.add('show');
    // For Tailwind transition
    DOM.toast.classList.remove('translate-y-[100px]', 'opacity-0');
    DOM.toast.classList.add('translate-y-0', 'opacity-100');
    
    setTimeout(() => {
        DOM.toast.classList.remove('translate-y-0', 'opacity-100');
        DOM.toast.classList.add('translate-y-[100px]', 'opacity-0');
        setTimeout(() => DOM.toast.classList.remove('show'), 300);
    }, 2500);
}

// Simple HTML Escaper
function escapeHTML(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}
