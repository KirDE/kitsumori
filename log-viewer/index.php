<?php
// Only local assets. A link from a log must never load by itself.
header("Content-Security-Policy: default-src 'none'; script-src 'self'; connect-src 'self'; "
    . "style-src 'self'; img-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Log viewer · KitsuMori</title>
    <link rel="stylesheet" href="viewer.css?v=<?= filemtime(__DIR__.'/viewer.css') ?>">
    <script src="js/vendor/lucide-1.96.0.min.js" defer></script>
    <script src="js/app.js?v=<?= filemtime(__DIR__.'/js/app.js') ?>" defer></script>
</head>
<body>
    <main id="login-screen">
        <form id="login-form" method="post">
            <div class="brand"><span class="mark"><i data-lucide="activity"></i></span>KitsuMori</div>
            <h1>Log viewer</h1>
            <label for="password-input">Viewer password</label>
            <input id="password-input" type="password" autocomplete="current-password" required>
            <button type="submit" class="primary">Sign in <i data-lucide="arrow-right"></i></button>
            <p id="login-error" role="alert"></p>
        </form>
    </main>
    <div id="app-layout" hidden>
        <header>
            <div class="shell top">
                <div class="brand"><span class="mark"><i data-lucide="activity"></i></span>KitsuMori <span class="section">Log viewer</span></div>
                <div class="actions">
                    <button id="refresh-button" aria-label="Refresh" title="Refresh"><i data-lucide="refresh-cw"></i><span>Refresh</span></button>
                    <button id="logout-button" aria-label="Sign out" title="Sign out"><i data-lucide="log-out"></i><span>Sign out</span></button>
                </div>
            </div>
        </header>
        <div class="shell workspace">
            <aside>
                <h2>Log sources</h2>
                <nav id="log-type-tabs" aria-label="Log sources"></nav>
                <select id="mobile-type" aria-label="Log source"></select>
            </aside>
            <main id="viewer">
                <div class="heading">
                    <h1 id="current-title">Logs</h1>
                    <div class="scope">
                        <label><i data-lucide="bot"></i>
                            <select id="bot-list" aria-label="Bot"><option value="">All bots</option></select>
                        </label>
                        <label><i data-lucide="calendar-days"></i>
                            <select id="months-list" aria-label="Archive month"></select>
                        </label>
                    </div>
                </div>
                <div class="filters">
                    <label class="search"><i data-lucide="search"></i>
                        <input id="search-bar" type="search" aria-label="Search this month" placeholder="Search this month…" autocomplete="off">
                    </label>
                    <div class="levels" role="group" aria-label="Filter by level">
                        <button data-level="" aria-pressed="true">All</button>
                        <button data-level="error">Error</button>
                        <button data-level="warning">Warning</button>
                        <button data-level="success">Success</button>
                        <button data-level="info">Info</button>
                    </div>
                </div>
                <div id="pagination-container">
                    <span id="pagination-info" role="status"></span>
                    <div class="actions">
                        <button id="prev-page" title="Previous page" aria-label="Previous page"><i data-lucide="chevron-left"></i></button>
                        <button id="next-page" title="Next page" aria-label="Next page"><i data-lucide="chevron-right"></i></button>
                    </div>
                </div>
                <section id="logs-list-wrapper" aria-label="Log entries"></section>
                <div class="actions footer" hidden>
                    <button id="back-page"><i data-lucide="chevron-left"></i>Previous</button>
                    <button id="forward-page">Next<i data-lucide="chevron-right"></i></button>
                </div>
            </main>
        </div>
    </div>
    <div id="toast" role="status" hidden></div>
</body>
</html>
