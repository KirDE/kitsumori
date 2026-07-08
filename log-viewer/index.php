<?php
/**
 * Log Viewer User Interface
 * Serves the responsive, premium dark-theme client interface.
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>KOBA-METAL BOT - Log Viewer</title>
    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=Fira+Code:wght@400;500&display=swap" rel="stylesheet">
    <!-- Lucide Icons -->
    <script src="https://unpkg.com/lucide@latest"></script>
    <!-- Tailwind CSS v3 Play CDN -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        bgPrimary: '#0a0812',
                        bgSecondary: '#110e22',
                        bgGlass: 'rgba(22, 18, 38, 0.7)',
                        borderGlass: 'rgba(255, 255, 255, 0.08)',
                        accentGlow: 'rgba(168, 85, 247, 0.35)',
                        accentPrimary: '#a855f7',
                        textPrimary: '#f8fafc',
                        textSecondary: '#94a3b8',
                        textMuted: '#64748b',
                        success: '#10b981',
                        successBg: 'rgba(16, 185, 129, 0.15)',
                        successBorder: 'rgba(16, 185, 129, 0.3)',
                        warning: '#f59e0b',
                        warningBg: 'rgba(245, 158, 11, 0.15)',
                        warningBorder: 'rgba(245, 158, 11, 0.3)',
                        error: '#ef4444',
                        errorBg: 'rgba(239, 68, 68, 0.15)',
                        errorBorder: 'rgba(239, 68, 68, 0.3)',
                        info: '#3b82f6',
                        infoBg: 'rgba(59, 130, 246, 0.15)',
                        infoBorder: 'rgba(59, 130, 246, 0.3)',
                    }
                }
            }
        }
    </script>
    <style type="text/tailwindcss">
        @layer base {
            body {
                @apply bg-bgPrimary text-textPrimary min-h-screen flex flex-col overflow-x-hidden;
                background-image: 
                    radial-gradient(circle at 10% 20%, rgba(138, 43, 226, 0.15) 0%, transparent 40%),
                    radial-gradient(circle at 90% 80%, rgba(233, 213, 255, 0.1) 0%, transparent 40%),
                    radial-gradient(circle at 50% 50%, rgba(15, 10, 28, 0.5) 0%, #030206 100%);
                background-attachment: fixed;
            }
            /* Custom Scrollbars */
            ::-webkit-scrollbar {
                width: 8px;
                height: 8px;
            }
            ::-webkit-scrollbar-track {
                background: rgba(10, 8, 18, 0.5);
            }
            ::-webkit-scrollbar-thumb {
                background: rgba(255, 255, 255, 0.1);
                @apply rounded;
            }
            ::-webkit-scrollbar-thumb:hover {
                background: rgba(255, 255, 255, 0.2);
            }
        }

        @keyframes floatIn {
            from {
                opacity: 0;
                transform: translateY(30px) scale(0.95);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        @keyframes shake {
            0%, 100% { transform: translateX(0); }
            25% { transform: translateX(-8px); }
            75% { transform: translateX(8px); }
        }

        .animate-floatIn {
            animation: floatIn 0.6s cubic-bezier(0.16, 1, 0.3, 1) forwards;
        }

        .animate-shake {
            animation: shake 0.4s ease;
        }

        /* Accordion Toggle Classes */
        .expanded .log-body {
            max-height: 2000px;
            @apply border-t border-borderGlass;
        }

        .expanded .chevron-icon {
            @apply rotate-180;
        }
    </style>
    <!-- Modular Application Script (Deferred execution) -->
    <script src="js/app.js" defer></script>
</head>
<body class="min-h-screen flex flex-col">

    <!-- Login Dialog Panel -->
    <div id="login-screen" class="fixed inset-0 flex items-center justify-center bg-[radial-gradient(circle_at_50%_50%,rgba(15,11,30,0.95)_0%,#030207_100%)] z-[9999] transition-opacity duration-300">
        <div class="login-card bg-bgGlass backdrop-blur-xl border border-borderGlass rounded-[24px] p-10 w-full max-w-[420px] shadow-[0_20px_50px_rgba(0,0,0,0.6),0_0_40px_var(--accent-glow)] text-center animate-floatIn">
            <h1 class="login-logo text-3xl font-extrabold bg-gradient-to-r from-accentPrimary to-purple-200 bg-clip-text text-transparent tracking-widest mb-2 uppercase">Koba-Metal</h1>
            <p class="login-subtitle color-textSecondary text-sm mb-8">Log Web Interface</p>
            <form id="login-form">
                <div class="input-group relative mb-6">
                    <input type="password" id="password-input" class="login-input w-full py-4 pl-12 pr-4 bg-white/5 border border-white/10 rounded-xl text-textPrimary text-sm outline-none transition-all duration-300 focus:bg-white/10 focus:border-accentPrimary focus:shadow-[0_0_15px_rgba(168,85,247,0.2)]" placeholder="Enter password..." required autocomplete="current-password">
                    <i data-lucide="lock" class="absolute left-4 top-1/2 -translate-y-1/2 text-textMuted transition-colors duration-300"></i>
                </div>
                <button type="submit" class="login-btn w-full py-4 bg-gradient-to-r from-purple-600 to-purple-800 border-none rounded-xl text-white font-semibold cursor-pointer transition-all duration-300 shadow-[0_4px_15px_rgba(139,92,246,0.3)] hover:-translate-y-0.5 hover:shadow-[0_6px_20px_rgba(139,92,246,0.5)] active:translate-y-0">Unlock Logs</button>
            </form>
            <div id="login-error" class="error-message text-error text-[13px] mt-3 hidden animate-shake">Incorrect password. Please try again.</div>
        </div>
    </div>

    <!-- Application Dashboard Layout -->
    <div id="app-layout" class="hidden flex-col min-h-screen">
        <header class="bg-black/60 backdrop-blur-md border-b border-borderGlass px-6 md:px-10 py-5 sticky top-0 z-50 flex justify-between items-center">
            <div class="header-left flex items-center gap-4">
                <span class="logo text-xl font-extrabold bg-gradient-to-r from-accentPrimary to-purple-200 bg-clip-text text-transparent tracking-wider uppercase">Koba-Metal Bot</span>
                <span class="badge bg-accentPrimary/15 border border-accentPrimary/30 text-accentPrimary px-2.5 py-1 rounded-full text-[11px] font-semibold tracking-wider">Console v1.0</span>
            </div>
            <div class="header-right flex items-center gap-5">
                <button class="logout-btn bg-transparent border border-white/10 text-textSecondary px-4 py-2 rounded-xl text-xs font-medium cursor-pointer flex items-center gap-2 transition-all duration-300 hover:border-error hover:text-error hover:bg-error/5" id="logout-button">
                    <i data-lucide="log-out" class="w-4 h-4"></i> Lock Screen
                </button>
            </div>
        </header>

        <!-- Top level tabs for Log type selection -->
        <div class="tabs-container bg-bgSecondary border-b border-borderGlass px-6 md:px-10 py-4 overflow-x-auto whitespace-nowrap">
            <div class="tabs-list flex gap-3" id="log-type-tabs">
                <!-- Log type buttons will be injected here -->
            </div>
        </div>

        <div class="dashboard-body flex flex-col md:flex-row flex-1 relative">
            <!-- Sidebar with Months -->
            <aside class="sidebar w-full md:w-[280px] bg-purple-950/5 md:border-r border-b md:border-b-0 border-borderGlass p-6 flex flex-shrink-0 flex-col gap-5">
                <div class="sidebar-title text-[13px] font-semibold text-textMuted uppercase tracking-wider mb-2">Archive Months</div>
                <div class="months-list flex flex-col gap-2" id="months-list">
                    <!-- Month list items will be injected here -->
                </div>
            </aside>

            <!-- Main Log items explorer -->
            <main class="main-panel flex-1 p-6 md:p-10 flex flex-col gap-6 min-w-0">
                <div class="filters-bar flex gap-4 items-center flex-wrap">
                    <div class="search-container relative flex-1 min-w-[260px]">
                        <i data-lucide="search" class="absolute left-4 top-1/2 -translate-y-1/2 text-textMuted w-4 h-4"></i>
                        <input type="text" class="search-input w-full py-3 pl-12 pr-4 bg-white/5 border border-borderGlass rounded-xl text-textPrimary text-sm outline-none transition-all duration-300 focus:bg-white/10 focus:border-white/20 focus:shadow-[0_0_15px_rgba(255,255,255,0.05)]" id="search-bar" placeholder="Search timestamp, title or content...">
                    </div>
                    <div class="level-filters flex gap-2">
                        <button class="level-btn px-4 py-2.5 bg-white/5 border border-borderGlass rounded-xl text-textSecondary text-xs font-semibold cursor-pointer transition-all duration-300 flex items-center gap-1.5 hover:bg-white/10 hover:text-textPrimary" data-level="success">
                            <span class="log-badge success w-2 h-2 rounded-full bg-success shadow-[0_0_8px_var(--success)]"></span> Success
                        </button>
                        <button class="level-btn px-4 py-2.5 bg-white/5 border border-borderGlass rounded-xl text-textSecondary text-xs font-semibold cursor-pointer transition-all duration-300 flex items-center gap-1.5 hover:bg-white/10 hover:text-textPrimary" data-level="info">
                            <span class="log-badge info w-2 h-2 rounded-full bg-info shadow-[0_0_8px_var(--info)]"></span> Info
                        </button>
                        <button class="level-btn px-4 py-2.5 bg-white/5 border border-borderGlass rounded-xl text-textSecondary text-xs font-semibold cursor-pointer transition-all duration-300 flex items-center gap-1.5 hover:bg-white/10 hover:text-textPrimary" data-level="warning">
                            <span class="log-badge warning w-2 h-2 rounded-full bg-warning shadow-[0_0_8px_var(--warning)]"></span> Warn
                        </button>
                        <button class="level-btn px-4 py-2.5 bg-white/5 border border-borderGlass rounded-xl text-textSecondary text-xs font-semibold cursor-pointer transition-all duration-300 flex items-center gap-1.5 hover:bg-white/10 hover:text-textPrimary" data-level="error">
                            <span class="log-badge error w-2 h-2 rounded-full bg-error shadow-[0_0_8px_var(--error)]"></span> Error
                        </button>
                    </div>
                    <button class="refresh-btn p-3 bg-white/5 border border-borderGlass rounded-xl text-textSecondary cursor-pointer transition-all duration-300 flex items-center justify-center hover:bg-white/10 hover:text-textPrimary hover:rotate-45" id="refresh-button" title="Reload entries">
                        <i data-lucide="rotate-cw" class="w-4 h-4"></i>
                    </button>
                </div>

                <!-- Log entries layout -->
                <div id="logs-list-wrapper" class="flex flex-col gap-3">
                    <!-- Loading or Content goes here -->
                </div>

                <!-- Footer Pagination -->
                <div class="pagination-container flex justify-between items-center py-4 mt-auto" id="pagination-container" style="display: none;">
                    <div class="pagination-info text-xs text-textMuted" id="pagination-info">Showing 0-0 of 0 entries</div>
                    <div class="pagination-buttons flex gap-2">
                        <button class="page-btn bg-white/5 border border-borderGlass text-textSecondary px-4 py-2 rounded-lg text-xs cursor-pointer transition-all duration-300 flex items-center gap-1.5 hover:bg-white/10 hover:text-textPrimary disabled:opacity-40 disabled:cursor-not-allowed" id="prev-page" disabled>
                            <i data-lucide="chevron-left" class="w-4 h-4"></i> Previous
                        </button>
                        <button class="page-btn bg-white/5 border border-borderGlass text-textSecondary px-4 py-2 rounded-lg text-xs cursor-pointer transition-all duration-300 flex items-center gap-1.5 hover:bg-white/10 hover:text-textPrimary disabled:opacity-40 disabled:cursor-not-allowed" id="next-page" disabled>
                            Next <i data-lucide="chevron-right" class="w-4 h-4"></i>
                        </button>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <!-- Copied feedback toast alert -->
    <div id="toast" class="toast fixed bottom-[30px] right-[30px] bg-success text-white px-6 py-3 rounded-xl text-sm font-semibold shadow-[0_10px_25px_rgba(16,185,129,0.3)] flex items-center gap-2 translate-y-[100px] opacity-0 transition-all duration-300 z-[10000]">
        <i data-lucide="check-circle-2" class="w-4.5 h-4.5"></i>
        <span>Content copied to clipboard!</span>
    </div>

</body>
</html>
