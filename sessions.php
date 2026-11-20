<?php
require __DIR__ . '/lib.php';
// Version assets so an open app window never keeps running old code after an update.
$version = board_version();
$v = fn(string $f) => $f . '?v=' . $version;
header('Cache-Control: no-cache');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sessions · Kanban</title>
    <script>
        // Runs before paint so the saved theme never flashes; storage can be blocked, so default to dark.
        try { if (localStorage.getItem('theme') === 'light') document.documentElement.dataset.theme = 'light'; } catch (e) {}
    </script>
    <link rel="stylesheet" href="<?= $v('style.css') ?>">
</head>
<body>
    <header class="topbar">
        <h1>Sessions</h1>
        <a class="bar-btn sess-board" href="./">Board</a>
        <button type="button" id="theme" class="bar-btn" aria-label="Switch theme">Light</button>
    </header>
    <p id="sess-error" class="sess-error" role="alert" hidden>Can't reach the board. Trying again in a few seconds.</p>
    <main id="sessions" class="sess-list">
        <p class="sess-empty" hidden>No Claude sessions in the last 24 hours.</p>
    </main>
    <script src="<?= $v('sessions.js') ?>"></script>
    <script>
        (function () {
            const btn = document.getElementById('theme');
            const sync = () => { btn.textContent = document.documentElement.dataset.theme === 'light' ? 'Dark' : 'Light'; };
            btn.addEventListener('click', () => {
                const light = document.documentElement.dataset.theme !== 'light';
                if (light) document.documentElement.dataset.theme = 'light'; else delete document.documentElement.dataset.theme;
                try { localStorage.setItem('theme', light ? 'light' : 'dark'); } catch (e) {}
                sync();
            });
            sync();
        })();
    </script>
</body>
</html>
