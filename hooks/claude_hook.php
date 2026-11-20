<?php
// Claude Code hook for UserPromptSubmit, PreToolUse, PostToolUse, Notification, Stop and StopFailure: keeps each card's working dot right.
// Never disturbs Claude: exits 0 on any error, and prints only a new chat's card note (UserPromptSubmit stdout goes into
// Claude's context).
ini_set('display_errors', '0');
error_reporting(0);
try {
    require dirname(__DIR__) . '/config.php';
    require dirname(__DIR__) . '/lib.php';
    $in = json_decode(file_get_contents('php://stdin'), true, 32, JSON_THROW_ON_ERROR);
    // After a failed connect, skip the database for 60 s: each try costs ~2 s on every tool call.
    $down = sys_get_temp_dir() . '/kanban-hook-dbdown';
    if (is_array($in) && ($in['session_id'] ?? '') !== '' && @filemtime($down) < time() - 60) {
        try {
            $db = db();
        } catch (PDOException $e) {
            touch($down);
            throw $e;
        }
        @unlink($down);
        // The desktop app gives its chats this id (local_…); a terminal session has none, so the board can't open it.
        $in['kanban_desktop'] = str_starts_with((string) getenv('CLAUDE_CODE_HOST_SESSION_ID'), 'local_');
        $in['kanban_chat'] = getenv('CLAUDE_CODE_HOST_SESSION_ID') ?: null; // the chat id the Sessions page opens
        // The session's own pipe, for the Sessions page's Send; lib.php keeps them in a file, never the database.
        $in['kanban_sock'] = getenv('CLAUDE_CODE_MESSAGING_SOCKET') ?: null;
        $in['kanban_token'] = getenv('CLAUDE_CODE_MESSAGING_TOKEN') ?: null;
        $context = hook_event($db, $in);
        if ($context !== null) {
            echo $context, PHP_EOL;
        }
        if (($in['hook_event_name'] ?? '') === 'Stop') {
            backup_if_due($db); // covers days the PC stays on without a fresh login
        }
    }
} catch (Throwable) {
}
exit(0);
