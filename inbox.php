<?php
// Every Claude session of both setups as the inbox watcher last saw it (card #393). Read-only.
require __DIR__ . '/lib.php';
// Same DNS-rebinding guard as api.php.
if (!in_array(strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '')), ['localhost', '127.0.0.1', '[::1]'], true)) {
    http_response_code(403);
    exit('Use http://localhost/kanban.');
}
// The setup folder's name differs per PC: ~/.claude-<setup>.
$file = glob(strtr((string) getenv('USERPROFILE'), '\\', '/') . '/.claude*/inbox/status.json')[0] ?? null;
$status = $file ? json_decode((string) file_get_contents($file), true) : null;
$rows = inbox_rows(is_array($status) ? $status : null, time());
$h = fn($s) => htmlspecialchars((string) $s);
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="refresh" content="30">
    <title>Inbox</title>
    <script>
        try { if (localStorage.getItem('theme') === 'light') document.documentElement.dataset.theme = 'light'; } catch (e) {}
    </script>
    <link rel="stylesheet" href="style.css?v=<?= board_version() ?>">
</head>
<body>
    <header class="topbar">
        <h1>Inbox</h1>
        <a class="bar-btn" href="./">Board</a>
    </header>
    <main class="inbox">
        <?php if ($rows === null): ?>
            <p role="status">Watcher not running. Open Claude Desktop and type /inbox.</p>
        <?php elseif (!$rows): ?>
            <p role="status">No sessions.</p>
        <?php else: ?>
            <table>
                <thead><tr><th>Session</th><th>Side</th><th>State</th><th>For</th><th>Card</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr<?= $r['state'] === 'needs you' ? ' class="needs"' : '' ?>>
                        <td><?= $h($r['name']) ?></td>
                        <td><?= $h($r['side']) ?></td>
                        <td><?= $r['state'] ?></td>
                        <td><?= $r['minutes'] < 60 ? $r['minutes'] . ' min' : intdiv($r['minutes'], 60) . ' h ' . $r['minutes'] % 60 . ' min' ?></td>
                        <td><?= $r['card'] ? '#' . $r['card'] : '' ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        <?php endif ?>
    </main>
</body>
</html>
