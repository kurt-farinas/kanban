<?php
const COLUMNS = ['todo', 'planning', 'building', 'review', 'test', 'live'];
const STUCK_DAYS = 3;
const STUCK_COLUMNS = ['planning', 'building', 'review', 'test'];

// Newest file time of the code the page runs; an open board reloads itself when this changes.
function board_version(): int
{
    $files = ['index.php', 'app.js', 'style.css', 'api.php', 'lib.php', 'sessions.php', 'sessions.js'];
    return max(array_map(fn($f) => (int) @filemtime(__DIR__ . '/' . $f), $files));
}

// ORDER BY c.col sorts by ENUM index, which is COLUMNS order.
const CARD_SELECT = 'SELECT c.id, c.title, c.col, c.position, c.blocked, c.blocked_reason,
        p.name AS project, p.color, p.folder, c.updated_by, c.updated_at,
        c.status, c.working_since, c.plan_path, c.request_id, c.live_at, c.section_id, s.name AS section,
        r.kind AS request_kind, r.requester AS request_requester,
        (SELECT COUNT(*) FROM notes n WHERE n.card_id = c.id) AS note_count,
        EXISTS (SELECT 1 FROM chat_links cl WHERE cl.card_id = c.id AND COALESCE(cl.desktop, 1) = 1) AS has_chat,
        GREATEST(c.updated_at, COALESCE((SELECT MAX(n.created_at) FROM notes n WHERE n.card_id = c.id), c.updated_at),
            COALESCE((SELECT MAX(e.created_at) FROM events e WHERE e.card_id = c.id), c.updated_at)) AS last_activity,
        NOW() AS now_at
    FROM cards c JOIN projects p ON p.id = c.project_id LEFT JOIN requests r ON r.id = c.request_id
        LEFT JOIN sections s ON s.id = c.section_id';
const CARD_ORDER = ' ORDER BY c.col, c.position, c.id';

function check_by(string $by): void
{
    if ($by !== 'user' && $by !== 'claude') {
        throw new InvalidArgumentException("Unknown author '$by' (use user or claude).");
    }
}

function check_col(string $col): void
{
    if (!in_array($col, COLUMNS, true)) {
        throw new InvalidArgumentException("Unknown column '$col' (use " . implode(', ', COLUMNS) . ').');
    }
}

function project_id(PDO $db, string $project): int
{
    $st = $db->prepare('SELECT id FROM projects WHERE LOWER(name) = LOWER(?)');
    $st->execute([$project]);
    $id = $st->fetchColumn();
    if ($id === false) {
        throw new InvalidArgumentException("Unknown project '$project'.");
    }
    return (int) $id;
}

function card_col(PDO $db, int $id, bool $lock = false): string
{
    $st = $db->prepare('SELECT col FROM cards WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$id]);
    $col = $st->fetchColumn();
    if ($col === false) {
        throw new InvalidArgumentException("No card #$id.");
    }
    return $col;
}

function list_cards(PDO $db, ?string $project = null): array
{
    if ($project === null) {
        $rows = $db->query(CARD_SELECT . CARD_ORDER)->fetchAll();
    } else {
        $st = $db->prepare(CARD_SELECT . ' WHERE c.project_id = ?' . CARD_ORDER);
        $st->execute([project_id($db, $project)]);
        $rows = $st->fetchAll();
    }
    // shortcut: every note goes out with each poll; move search to the server if notes reach the thousands.
    $notes = [];
    foreach ($db->query('SELECT card_id, body FROM notes ORDER BY id')->fetchAll() as $n) {
        $notes[$n['card_id']][] = $n['body'];
    }
    foreach ($rows as &$row) {
        $row['notes_text'] = implode("\n", $notes[$row['id']] ?? []);
    }
    unset($row);
    return array_map('with_stuck_days', $rows);
}

// Whole days since last activity, measured on the DB clock (now_at), or 0 when the card is not stuck.
function with_stuck_days(array $card): array
{
    $days = (new DateTime($card['last_activity']))->diff(new DateTime($card['now_at']))->days;
    $card['stuck_days'] = in_array($card['col'], STUCK_COLUMNS, true) && $card['working_since'] === null
        && $days >= STUCK_DAYS ? $days : 0;
    return $card;
}

function check_title(string $title): void
{
    if (trim($title) === '') {
        throw new InvalidArgumentException('Title is empty.');
    }
    if (mb_strlen($title) > 200) {
        throw new InvalidArgumentException('Title is longer than 200 characters.');
    }
}

function in_tx(PDO $db, callable $fn): mixed
{
    $db->beginTransaction();
    try {
        $r = $fn();
        $db->commit();
        return $r;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

// Copies the card title in, so the log still reads after the card is deleted.
function log_event(PDO $db, int $id, string $by, string $action, string $detail = ''): void
{
    $db->prepare('INSERT INTO events (card_id, card_title, author, action, detail) SELECT id, title, ?, ?, ? FROM cards WHERE id = ?')
        ->execute([$by, $action, mb_substr($detail, 0, 200), $id]);
}

function get_card(PDO $db, int $id): array
{
    $st = $db->prepare(CARD_SELECT . ' WHERE c.id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: throw new InvalidArgumentException("No card #$id.");
}

// New cards and requests, and cards moved in from another project, may not land in an archived project.
function check_not_archived(PDO $db, int $pid, string $project): void
{
    $st = $db->prepare('SELECT archived FROM projects WHERE id = ?');
    $st->execute([$pid]);
    if ($st->fetchColumn()) {
        throw new InvalidArgumentException("Project '$project' is archived. Un-archive it in Projects first.");
    }
}

function add_card(PDO $db, string $title, string $project, string $by, ?int $requestId = null, ?string $section = null): int
{
    check_by($by);
    check_title($title);
    $pid = project_id($db, $project);
    check_not_archived($db, $pid, $project);
    $sid = section_id($db, $pid, $project, $section)['id'];
    return in_tx($db, function () use ($db, $pid, $title, $by, $project, $requestId, $sid) {
        $st = $db->prepare("INSERT INTO cards (project_id, title, col, position, updated_by, request_id, section_id)
            SELECT ?, ?, 'todo', COALESCE(MAX(position) + 1, 0), ?, ?, ? FROM cards WHERE col = 'todo'");
        $st->execute([$pid, $title, $by, $requestId, $sid]);
        $id = (int) $db->lastInsertId();
        log_event($db, $id, $by, 'added', $project);
        return $id;
    });
}

// The board's edit form sends the title and project it was filled with; a different current value means
// Claude changed the card meanwhile. Fields are compared, not updated_at, so moves and notes do not conflict.
class CardConflict extends InvalidArgumentException {}

function edit_card(PDO $db, int $id, string $title, string $project, string $by,
    ?string $wasTitle = null, ?string $wasProject = null): void
{
    check_by($by);
    check_title($title);
    $pid = project_id($db, $project);
    in_tx($db, function () use ($db, $id, $pid, $title, $by, $project, $wasTitle, $wasProject) {
        card_col($db, $id, true);
        if ((int) $db->query('SELECT project_id FROM cards WHERE id = ' . (int) $id)->fetchColumn() !== $pid) {
            check_not_archived($db, $pid, $project); // a card already in an archived project can still be edited
        }
        $st = $db->prepare('SELECT c.title, p.name FROM cards c JOIN projects p ON p.id = c.project_id WHERE c.id = ? FOR UPDATE');
        $st->execute([$id]);
        [$curTitle, $curProject] = $st->fetch(PDO::FETCH_NUM);
        if (($wasTitle !== null && $wasTitle !== $curTitle) || ($wasProject !== null && $wasProject !== $curProject)) {
            throw new CardConflict('Claude changed this card while you were editing. Your edit was not saved.');
        }
        // Sections belong to one project, so a project change clears it; section_id is set first, before project_id changes.
        $db->prepare('UPDATE cards SET section_id = IF(project_id = ?, section_id, NULL), title = ?, project_id = ?,
                updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$pid, $title, $pid, $by, $id]);
        log_event($db, $id, $by, 'edited', $project);
    });
}

// --- Sections: a website's parts, in report order; a card carries at most one of its own project's ---

function list_sections(PDO $db, string $project): array
{
    $st = $db->prepare('SELECT id, name, position FROM sections WHERE project_id = ? ORDER BY position, id');
    $st->execute([project_id($db, $project)]);
    return $st->fetchAll();
}

// ['id' => …, 'name' => …] of $section in project $pid (case ignored); null or blank gives both null.
function section_id(PDO $db, int $pid, string $project, ?string $section): array
{
    if ($section === null || trim($section) === '') {
        return ['id' => null, 'name' => null];
    }
    $st = $db->prepare('SELECT id, name FROM sections WHERE project_id = ? ORDER BY position, id');
    $st->execute([$pid]);
    $rows = $st->fetchAll();
    foreach ($rows as $r) {
        if (mb_strtolower($r['name']) === mb_strtolower(trim($section))) {
            return ['id' => (int) $r['id'], 'name' => $r['name']];
        }
    }
    throw new InvalidArgumentException("Unknown section '$section' for $project. Sections: "
        . (implode(', ', array_column($rows, 'name')) ?: 'none'));
}

// Null or blank clears it.
function set_section(PDO $db, int $id, ?string $section, string $by): void
{
    check_by($by);
    in_tx($db, function () use ($db, $id, $section, $by) {
        card_col($db, $id, true);
        $card = get_card($db, $id);
        $s = section_id($db, project_id($db, $card['project']), $card['project'], $section);
        $db->prepare('UPDATE cards SET section_id = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$s['id'], $by, $id]);
        log_event($db, $id, $by, 'section', $s['name'] ?? 'none');
    });
}

// --- Projects editor: add and edit projects and their sections from the board (no delete) ---

const PROJECT_COLORS = ['purple', 'teal', 'coral', 'pink', 'blue', 'green', 'gold', 'slate'];

// Every project in id order with its card count and its sections (each with its card count), in report order.
function list_projects(PDO $db): array
{
    $projects = $db->query('SELECT p.id, p.name, p.folder, p.color, p.site_name, p.archived,
            (SELECT COUNT(*) FROM cards c WHERE c.project_id = p.id) AS card_count
        FROM projects p ORDER BY p.id')->fetchAll();
    $st = $db->prepare('SELECT s.id, s.name, s.position, (SELECT COUNT(*) FROM cards c WHERE c.section_id = s.id) AS card_count
        FROM sections s WHERE s.project_id = ? ORDER BY s.position, s.id');
    foreach ($projects as &$p) {
        $st->execute([$p['id']]);
        $p['sections'] = array_map(fn($s) => ['id' => (int) $s['id'], 'name' => $s['name'], 'position' => (int) $s['position'],
            'card_count' => (int) $s['card_count']], $st->fetchAll());
        $p['id'] = (int) $p['id'];
        $p['card_count'] = (int) $p['card_count'];
        $p['archived'] = (bool) $p['archived'];
    }
    return $projects;
}

// An existing folder on a drive (no UNC: it is stat'ed on every poll); returns its real path, so slashes and a
// trailing \ are normalised. Explorer's "Copy as path" quotes are dropped.
function check_folder(string $f): string
{
    $f = preg_replace('/^"(.*)"$/s', '$1', trim($f));
    $real = preg_match('#^[A-Za-z]:[\\\\/]#', $f) ? realpath($f) : false;
    if (mb_strlen($f) > 255 || ($real !== false && mb_strlen($real) > 255)) {
        throw new InvalidArgumentException('Folder path is longer than 255 characters.');
    }
    if ($real === false || !is_dir($real)) {
        throw new InvalidArgumentException("Folder must be an existing full path, like C:\\xampp\\htdocs\\my-site ($f).");
    }
    return $real;
}

// Checks name, folder, colour and report name; returns them cleaned up. $id is the project being edited, if any.
function check_project(PDO $db, ?int $id, string $name, string $folder, string $color, ?string $siteName): array
{
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 50) {
        throw new InvalidArgumentException('Project name must be 1 to 50 characters.');
    }
    // The column's collation decides, so case and accent variants ("Café", "cafe") count as the same name.
    $st = $db->prepare('SELECT id FROM projects WHERE name = ? AND id <> ?');
    $st->execute([$name, $id ?? 0]);
    if ($st->fetchColumn() !== false) {
        throw new InvalidArgumentException("A project with that name already exists ($name).");
    }
    if (!in_array($color, PROJECT_COLORS, true)) {
        throw new InvalidArgumentException("Unknown colour '$color' (use " . implode(', ', PROJECT_COLORS) . ').');
    }
    $siteName = $siteName === null || trim($siteName) === '' ? null : trim($siteName);
    if ($siteName !== null && mb_strlen($siteName) > 100) {
        throw new InvalidArgumentException('Report name is longer than 100 characters.');
    }
    return [$name, check_folder($folder), $siteName];
}

function add_project(PDO $db, string $name, string $folder, string $color, ?string $siteName, array $sections, string $by): int
{
    check_by($by);
    [$name, $folder, $siteName] = check_project($db, null, $name, $folder, $color, $siteName);
    return in_tx($db, function () use ($db, $name, $folder, $color, $siteName, $sections, $by) {
        $db->prepare('INSERT INTO projects (name, folder, color, site_name) VALUES (?, ?, ?, ?)')
            ->execute([$name, $folder, $color, $siteName]);
        $id = (int) $db->lastInsertId();
        log_request_event($db, $name, $by, 'project', "added $name");
        write_sections($db, $id, $name, $sections, $by);
        return $id;
    });
}

// Cards point at the project id, so a rename keeps them.
function edit_project(PDO $db, int $id, string $name, string $folder, string $color, ?string $siteName, string $by): void
{
    check_by($by);
    [$name, $folder, $siteName] = check_project($db, $id, $name, $folder, $color, $siteName);
    in_tx($db, function () use ($db, $id, $name, $folder, $color, $siteName, $by) {
        $st = $db->prepare('SELECT name, folder, color, site_name FROM projects WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $old = $st->fetch() ?: throw new InvalidArgumentException("No project #$id.");
        if ($old === ['name' => $name, 'folder' => $folder, 'color' => $color, 'site_name' => $siteName]) {
            return; // nothing changed: nothing to write or log
        }
        $db->prepare('UPDATE projects SET name = ?, folder = ?, color = ?, site_name = ? WHERE id = ?')
            ->execute([$name, $folder, $color, $siteName, $id]);
        log_request_event($db, $name, $by, 'project', $old['name'] === $name ? "edited $name" : "renamed {$old['name']} to $name");
    });
}

// Archiving only hides the project from new-card pickers and reports; its cards stay as they are.
function set_project_archived(PDO $db, int $id, bool $archived, string $by): void
{
    check_by($by);
    $st = $db->prepare('SELECT name FROM projects WHERE id = ?');
    $st->execute([$id]);
    $name = $st->fetchColumn() ?: throw new InvalidArgumentException("No project #$id.");
    $db->prepare('UPDATE projects SET archived = ? WHERE id = ?')->execute([(int) $archived, $id]);
    log_request_event($db, $name, $by, 'project', ($archived ? 'archived ' : 'un-archived ') . $name);
}

// $sections: the whole ordered list, each ['id' => ?int, 'name' => string]. An id renames, no id adds,
// a missing one is removed (refused while cards use it); positions follow the list.
function save_sections(PDO $db, int $projectId, array $sections, string $by): void
{
    check_by($by);
    in_tx($db, function () use ($db, $projectId, $sections, $by) {
        $st = $db->prepare('SELECT name FROM projects WHERE id = ? FOR UPDATE');
        $st->execute([$projectId]);
        $name = $st->fetchColumn();
        if ($name === false) {
            throw new InvalidArgumentException("No project #$projectId.");
        }
        write_sections($db, $projectId, $name, $sections, $by);
    });
}

// A MySQL UNIQUE-key violation (error 1062), e.g. two saves racing for one project or section name.
function is_duplicate_key(Throwable $e): bool
{
    return $e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1062;
}

// save_sections without its transaction, so add_project can run it inside its own.
function write_sections(PDO $db, int $pid, string $project, array $sections, string $by): void
{
    $want = [];
    foreach (array_values($sections) as $i => $s) {
        $n = trim((string) ($s['name'] ?? ''));
        if ($n === '' || mb_strlen($n) > 60) {
            throw new InvalidArgumentException('Section name must be 1 to 60 characters.');
        }
        $sid = $s['id'] ?? null;
        $sid = $sid === null || $sid === '' ? null : (int) $sid;
        if ($sid !== null && $sid < 1) {
            throw new InvalidArgumentException("Section id must be 1 or more (got $sid).");
        }
        $want[] = ['id' => $sid, 'name' => $n, 'position' => $i + 1];
    }
    $st = $db->prepare('SELECT s.id, s.name, s.position, (SELECT COUNT(*) FROM cards c WHERE c.section_id = s.id) AS used
        FROM sections s WHERE s.project_id = ? ORDER BY s.position, s.id FOR UPDATE');
    $st->execute([$pid]);
    $have = array_column($st->fetchAll(), null, 'id');
    $kept = array_filter(array_column($want, 'id'));
    if (count($kept) !== count(array_unique($kept))) {
        throw new InvalidArgumentException('A section is in the list twice.');
    }
    foreach ($kept as $sid) {
        if (!isset($have[$sid])) {
            throw new InvalidArgumentException("Section #$sid is not one of $project's.");
        }
    }
    $before = array_map(fn($s) => [(int) $s['id'], $s['name'], (int) $s['position']], array_values($have));
    foreach ($have as $sid => $s) {
        if (!in_array($sid, $kept, true) && $s['used'] > 0) {
            throw new InvalidArgumentException("Section {$s['name']} is used by {$s['used']} " . ($s['used'] == 1 ? 'card' : 'cards')
                . '; give those cards another section first.');
        }
    }
    $db->prepare('DELETE FROM sections WHERE project_id = ? AND id NOT IN (' . implode(',', [0, ...$kept]) . ')')->execute([$pid]);
    // Swapping two names would hit UNIQUE (project_id, name) halfway, so kept rows step through a placeholder name.
    $tmp = $db->prepare("UPDATE sections SET name = CONCAT('~', id) WHERE id = ?");
    foreach ($kept as $sid) {
        $tmp->execute([$sid]);
    }
    $upd = $db->prepare('UPDATE sections SET name = ?, position = ? WHERE id = ?');
    $ins = $db->prepare('INSERT INTO sections (project_id, name, position) VALUES (?, ?, ?)');
    // Removed rows are gone and kept ones hold placeholders, so a match is a name written earlier in this list;
    // the column's collation decides, so "Café" and "cafe" count as the same.
    $dup = $db->prepare('SELECT 1 FROM sections WHERE project_id = ? AND name = ?');
    $after = [];
    foreach ($want as $w) {
        $dup->execute([$pid, $w['name']]);
        if ($dup->fetchColumn() !== false) {
            throw new InvalidArgumentException("A section with that name already exists ({$w['name']}).");
        }
        if ($w['id'] !== null) {
            $upd->execute([$w['name'], $w['position'], $w['id']]);
        } else {
            $ins->execute([$pid, $w['name'], $w['position']]);
            $w['id'] = (int) $db->lastInsertId();
        }
        $after[] = [$w['id'], $w['name'], $w['position']];
    }
    if ($before !== $after) {
        log_request_event($db, $project, $by, 'project', "sections of $project: " . (implode(', ', array_column($want, 'name')) ?: 'none'));
    }
}

const REPORT_UNDERWAY = ['building', 'review', 'test'];
const REPORT_PLANNED = ['todo', 'planning']; // not started: feeds the report's "Recommended next action"

function check_date(string $d): void
{
    $dt = DateTime::createFromFormat('!Y-m-d', $d);
    if ($dt === false || $dt->format('Y-m-d') !== $d) {
        throw new InvalidArgumentException("Bad date '$d' (use YYYY-MM-DD).");
    }
}

// A project's cards for the president report, one group per section in report order, then "Other changes".
// Done = Live with live_at in [from, to]; underway = Building, Review or Test (the current column wins). Empty groups are left out.
function report_cards(PDO $db, string $project, string $from, string $to): array
{
    check_date($from);
    check_date($to);
    if ($from > $to) {
        throw new InvalidArgumentException("Start date $from is after end date $to.");
    }
    $st = $db->prepare('SELECT id, name, site_name FROM projects WHERE id = ?');
    $st->execute([project_id($db, $project)]);
    $p = $st->fetch();
    $groups = [];
    foreach (list_sections($db, $p['name']) as $s) {
        $groups[(int) $s['id']] = ['name' => $s['name'], 'other' => false, 'done' => [], 'underway' => [], 'planned' => []];
    }
    $groups[0] = ['name' => 'Other changes', 'other' => true, 'done' => [], 'underway' => [], 'planned' => []];

    $open = [...REPORT_UNDERWAY, ...REPORT_PLANNED];
    $in = implode(',', array_fill(0, count($open), '?'));
    $st = $db->prepare("SELECT id, title, col, live_at, section_id FROM cards
        WHERE project_id = ? AND ((col = 'live' AND live_at BETWEEN ? AND ?) OR col IN ($in))
        ORDER BY col, position, id");
    $st->execute([$p['id'], $from, $to, ...$open]);
    $notes = $db->prepare('SELECT body FROM notes WHERE card_id = ? ORDER BY id');
    foreach ($st->fetchAll() as $c) {
        $notes->execute([$c['id']]);
        $card = ['id' => (int) $c['id'], 'title' => $c['title'], 'col' => $c['col'], 'live_at' => $c['live_at'],
            'notes' => $notes->fetchAll(PDO::FETCH_COLUMN)];
        $key = isset($groups[(int) $c['section_id']]) ? (int) $c['section_id'] : 0;
        $groups[$key][$c['col'] === 'live' ? 'done' : (in_array($c['col'], REPORT_PLANNED, true) ? 'planned' : 'underway')][] = $card;
    }
    return ['site_name' => $p['site_name'], 'project' => $p['name'], 'from' => $from, 'to' => $to,
        'sections' => array_values(array_filter($groups, fn($g) => $g['done'] || $g['underway'] || $g['planned']))];
}

function delete_card(PDO $db, int $id, string $by): void
{
    check_by($by);
    in_tx($db, function () use ($db, $id, $by) {
        $col = card_col($db, $id, true);
        log_event($db, $id, $by, 'deleted', $col);
        $db->prepare('DELETE FROM cards WHERE id = ?')->execute([$id]);
        $st = $db->prepare('SELECT id FROM cards WHERE col = ? ORDER BY position, id FOR UPDATE');
        $st->execute([$col]);
        renumber($db, $st->fetchAll(PDO::FETCH_COLUMN), $id);
    });
}

function add_note(PDO $db, int $id, string $body, string $by): int
{
    check_by($by);
    if (trim($body) === '') {
        throw new InvalidArgumentException('Note is empty.');
    }
    if (mb_strlen($body) > 2000) {
        throw new InvalidArgumentException('Note is longer than 2000 characters.');
    }
    return in_tx($db, function () use ($db, $id, $body, $by) {
        card_col($db, $id);
        $db->prepare('INSERT INTO notes (card_id, author, body) VALUES (?, ?, ?)')->execute([$id, $by, $body]);
        $nid = (int) $db->lastInsertId();
        log_event($db, $id, $by, 'note', $body);
        return $nid;
    });
}

function list_notes(PDO $db, int $id): array
{
    card_col($db, $id);
    $st = $db->prepare('SELECT id, author, body, created_at FROM notes WHERE card_id = ? ORDER BY id');
    $st->execute([$id]);
    return $st->fetchAll();
}

// Not logged (changes often) and leaves updated_at alone; null or blank clears.
function set_status(PDO $db, int $id, ?string $text, string $by): void
{
    check_by($by);
    $text = $text === null || trim($text) === '' ? null : $text;
    if ($text !== null && mb_strlen($text) > 120) {
        throw new InvalidArgumentException('Status is longer than 120 characters.');
    }
    card_col($db, $id);
    $db->prepare('UPDATE cards SET status = ?, updated_at = updated_at WHERE id = ?')->execute([$text, $id]);
}

// Returns the real path of a .md file inside $folder (case and slash direction ignored), or throws.
function check_plan_path(string $path, string $folder): string
{
    $norm = fn($p) => strtolower(str_replace('\\', '/', $p));
    $real = realpath($path);
    $dir = realpath($folder);
    if ($real === false || $dir === false || !is_file($real)
        || !str_ends_with($norm($real), '.md') || !str_starts_with($norm($real), rtrim($norm($dir), '/') . '/')) {
        throw new InvalidArgumentException("Plan must be an existing .md file inside the project folder ($folder).");
    }
    return $real;
}

function set_plan(PDO $db, int $id, string $path, string $by): void
{
    check_by($by);
    $real = check_plan_path($path, get_card($db, $id)['folder']);
    in_tx($db, function () use ($db, $id, $real, $by) {
        $db->prepare('UPDATE cards SET plan_path = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$real, $by, $id]);
        log_event($db, $id, $by, 'plan', $real);
    });
}

// With $after: only events newer than that id, oldest first (for polling); without: the newest, newest first.
function list_events(PDO $db, int $limit = 50, ?int $after = null): array
{
    $sql = 'SELECT id, card_id, card_title, author, action, detail, created_at FROM events';
    if ($after !== null) {
        $st = $db->prepare("$sql WHERE id > ? ORDER BY id LIMIT " . max(1, $limit));
        $st->execute([$after]);
        return $st->fetchAll();
    }
    return $db->query("$sql ORDER BY id DESC LIMIT " . max(1, $limit))->fetchAll();
}

function move_card(PDO $db, int $id, string $col, string $by, ?int $position = null): void
{
    check_col($col);
    check_by($by);
    if ($position !== null && $position < 0) {
        throw new InvalidArgumentException('Position must be 0 or more.');
    }
    retry_deadlock(fn() => move_card_once($db, $id, $col, $by, $position));
}

// Concurrent moves in opposite directions can deadlock; InnoDB rolls one back, so retry it (3 tries).
function retry_deadlock(callable $fn): mixed
{
    for ($try = 1; ; $try++) {
        try {
            return $fn();
        } catch (PDOException $e) {
            if ($try >= 3 || ($e->errorInfo[1] ?? 0) !== 1213) {
                throw $e;
            }
        }
    }
}

function move_card_once(PDO $db, int $id, string $col, string $by, ?int $position): void
{
    $db->beginTransaction();
    try {
        $from = card_col($db, $id, true);
        $st = $db->prepare('SELECT id FROM cards WHERE col = ? AND id <> ? ORDER BY position, id FOR UPDATE');
        $st->execute([$col, $id]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        $position = min($position ?? count($ids), count($ids));
        if ($from === $col) {
            $st = $db->prepare('SELECT position FROM cards WHERE id = ?');
            $st->execute([$id]);
            if ((int) $st->fetchColumn() === $position) { // dropped where it was: nothing to write or log
                $db->commit();
                return;
            }
        }
        array_splice($ids, $position, 0, [$id]);

        $db->prepare('UPDATE cards SET col = ?, position = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$col, $position, $by, $id]);
        renumber($db, $ids, $id);
        if ($col === 'live' && $from !== 'live') {
            $db->prepare('UPDATE cards SET live_at = CURDATE(), updated_at = updated_at WHERE id = ?')->execute([$id]);
        }
        log_event($db, $id, $by, 'moved', "$from → $col");
        if ($from !== $col) {
            $st = $db->prepare('SELECT id FROM cards WHERE col = ? ORDER BY position, id FOR UPDATE');
            $st->execute([$from]);
            renumber($db, $st->fetchAll(PDO::FETCH_COLUMN), $id);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

// Sets positions 0..n-1 in list order; neighbours keep their updated_at, the moved card is skipped.
function renumber(PDO $db, array $ids, int $skip): void
{
    $st = $db->prepare('UPDATE cards SET position = ?, updated_at = updated_at WHERE id = ?');
    foreach ($ids as $i => $cid) {
        if ((int) $cid !== $skip) {
            $st->execute([$i, $cid]);
        }
    }
}

function set_blocked(PDO $db, int $id, ?string $reason, string $by): void
{
    check_by($by);
    $blocked = $reason !== null && trim($reason) !== '';
    if ($blocked && mb_strlen($reason) > 500) {
        throw new InvalidArgumentException('Blocked reason is longer than 500 characters.');
    }
    in_tx($db, function () use ($db, $id, $blocked, $reason, $by) {
        card_col($db, $id, true);
        $db->prepare('UPDATE cards SET blocked = ?, blocked_reason = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([(int) $blocked, $blocked ? $reason : null, $by, $id]);
        log_event($db, $id, $by, $blocked ? 'blocked' : 'unblocked', $blocked ? $reason : '');
    });
    if ($blocked) {
        notify("Card #$id needs you", $reason);
    }
}

// --- Requests: what people asked for; each becomes one or more cards linked by cards.request_id ---

const REQUEST_KINDS = ['do', 'change', 'remove'];

// A request has no card, so its event carries card_id NULL and the request text as the title.
function log_request_event(PDO $db, string $body, string $by, string $action, string $detail): void
{
    $db->prepare('INSERT INTO events (card_id, card_title, author, action, detail) VALUES (NULL, ?, ?, ?, ?)')
        ->execute([mb_substr($body, 0, 200), $by, $action, mb_substr($detail, 0, 200)]);
}

function add_request(PDO $db, string $body, string $requester, string $project, string $kind, string $by): int
{
    check_by($by);
    if (trim($body) === '' || mb_strlen($body) > 500) {
        throw new InvalidArgumentException('Request text must be 1 to 500 characters.');
    }
    if (trim($requester) === '' || mb_strlen($requester) > 100) {
        throw new InvalidArgumentException('Who asked must be 1 to 100 characters.');
    }
    if (!in_array($kind, REQUEST_KINDS, true)) {
        throw new InvalidArgumentException("Unknown kind '$kind' (use do, change or remove).");
    }
    $pid = project_id($db, $project);
    check_not_archived($db, $pid, $project);
    $requester = trim($requester);
    return in_tx($db, function () use ($db, $body, $requester, $pid, $kind, $by, $project) {
        $db->prepare('INSERT INTO requests (body, requester, project_id, kind) VALUES (?, ?, ?, ?)')
            ->execute([$body, $requester, $pid, $kind]);
        $id = (int) $db->lastInsertId();
        log_request_event($db, $body, $by, 'request', "$kind · $requester · $project");
        return $id;
    });
}

// Newest first; state is new (no cards), done (every card in Live) or in_progress.
function list_requests(PDO $db): array
{
    $rows = $db->query("SELECT r.id, r.body, r.requester, r.kind, r.created_at, p.name AS project, p.color,
            COALESCE(SUM(c.col = 'live'), 0) AS cards_live,
            COUNT(c.id) AS cards_total
        FROM requests r JOIN projects p ON p.id = r.project_id LEFT JOIN cards c ON c.request_id = r.id
        GROUP BY r.id ORDER BY r.id DESC")->fetchAll();
    foreach ($rows as &$r) {
        $r['cards_total'] = (int) $r['cards_total'];
        $r['cards_live'] = (int) ($r['cards_live'] ?? 0);
        $r['state'] = $r['cards_total'] === 0 ? 'new' : ($r['cards_live'] === $r['cards_total'] ? 'done' : 'in_progress');
    }
    return $rows;
}

function requesters(PDO $db): array
{
    return $db->query('SELECT DISTINCT requester FROM requests ORDER BY requester')->fetchAll(PDO::FETCH_COLUMN);
}

function card_from_request(PDO $db, int $requestId, string $title, string $by): int
{
    $st = $db->prepare('SELECT p.name FROM requests r JOIN projects p ON p.id = r.project_id WHERE r.id = ?');
    $st->execute([$requestId]);
    $project = $st->fetchColumn();
    if ($project === false) {
        throw new InvalidArgumentException("No request #$requestId.");
    }
    return add_card($db, $title, $project, $by, $requestId);
}

function delete_request(PDO $db, int $id, string $by): void
{
    check_by($by);
    in_tx($db, function () use ($db, $id, $by) {
        $st = $db->prepare('SELECT body, requester FROM requests WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $r = $st->fetch() ?: throw new InvalidArgumentException("No request #$id.");
        $st = $db->prepare('SELECT COUNT(*) FROM cards WHERE request_id = ?');
        $st->execute([$id]);
        if ($st->fetchColumn() > 0) {
            throw new InvalidArgumentException('This request has cards; delete its cards first.');
        }
        log_request_event($db, $r['body'], $by, 'request_deleted', $r['requester']);
        $db->prepare('DELETE FROM requests WHERE id = ?')->execute([$id]);
    });
}

// --- Live from DEPLOYMENTS.md: a verified deploy entry naming "Card: #N" (or "card #N" in its heading) moves card N to Live ---

// One section: [date, title, card ids, entry key], or null when it is not a dated, verified, UTF-8 entry.
// The key is the heading's date + time only, so editing an entry's title later does not apply it again.
function parse_deploy_entry(string $section): ?array
{
    $lines = explode("\n", str_replace("\r", '', $section));
    if (!mb_check_encoding($section, 'UTF-8')
        || !preg_match('/^##[ \t]+(\d{4})-(\d{2})-(\d{2})(?:[ \t]+(\d{1,2}:\d{2}))?\s*(.*)$/u', $lines[0], $h)
        || !checkdate((int) $h[2], (int) $h[3], (int) $h[1])
        || !deploy_verified($lines)) {
        return null;
    }
    $parts = preg_split('/\s+[—-]\s+/u', preg_replace('/^[—-]\s*/u', '', trim($h[5])));
    $title = preg_replace('/\s*\(cards?:?\s*#[^)]*\)\s*$/iu', '', trim(end($parts)));
    $ids = [];
    foreach ([$lines[0], ...preg_grep('/^\s*-\s*Cards?:/iu', $lines)] as $line) {
        if (preg_match_all('/\bcards?:?\s*(#\d{1,9}(?:(?:\s*(?:,|&|\band\b)\s*|\s+)#\d{1,9})*)/iu', $line, $m)) {
            preg_match_all('/#(\d+)/', implode(' ', $m[1]), $n);
            array_push($ids, ...array_map('intval', $n[1]));
        }
    }
    $date = "$h[1]-$h[2]-$h[3]";
    return [$date, $title, array_unique($ids), trim("$date $h[4]")];
}

// The first "- Verified:" line has text, or a more indented non-empty line right under it,
// and that text is not "none", "not …", "no …", "skipped", "pending" or an untouched "<template>".
function deploy_verified(array $lines): bool
{
    foreach ($lines as $i => $line) {
        if (preg_match('/^([ \t]*)-[ \t]*Verified:(.*)$/iu', $line, $m)) {
            $text = trim($m[2]);
            $next = $lines[$i + 1] ?? '';
            if ($text === '' && trim($next) !== '' && strspn($next, " \t") > strlen($m[1])) {
                $text = preg_replace('/^[-*+][ \t]*/', '', trim($next));
            }
            return $text !== '' && !preg_match('/^(?:none|not|no\b|skipped|pending|<)/iu', $text);
        }
    }
    return false;
}

// Reads each project's DEPLOYMENTS.md whose mtime changed since the last run; returns how many cards moved to Live.
// Each entry/card pair applies once (deploy_applied), so a card moved back out of Live stays out.
function sync_deployments(PDO $db): int
{
    clearstatcache();
    $seen = $db->query('SELECT file, mtime, size FROM deploy_sync')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    $moved = 0;
    foreach ($db->query('SELECT id, folder FROM projects')->fetchAll() as $p) {
        $folder = rtrim(trim($p['folder']), '\\/');
        if ($folder === '') {
            continue; // a blank folder would read \DEPLOYMENTS.md
        }
        $file = $folder . DIRECTORY_SEPARATOR . 'DEPLOYMENTS.md';
        $stat = @stat($file);
        // mtime has 1-second resolution, so the size also catches a rewrite within the same second
        if ($stat === false || $stat['size'] > 5 * 1024 * 1024
            || ((int) ($seen[$file]['mtime'] ?? -1) === $stat['mtime'] && (int) $seen[$file]['size'] === $stat['size'])) {
            continue;
        }
        $text = @file_get_contents($file);
        if ($text === false) {
            continue;
        }
        foreach (preg_split('/^(?=##[ \t])/m', preg_replace('/^\xEF\xBB\xBF/', '', $text)) as $section) {
            $entry = parse_deploy_entry($section);
            if ($entry === null) {
                continue;
            }
            [$date, $title, $ids, $key] = $entry;
            foreach ($ids as $id) {
                $moved += (int) retry_deadlock(fn() => sync_card_live($db, $file, sha1($key), $id, (int) $p['id'], $date, $title));
            }
        }
        $db->prepare('INSERT INTO deploy_sync (file, mtime, size) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE mtime = VALUES(mtime), size = VALUES(size)')->execute([$file, $stat['mtime'], $stat['size']]);
    }
    return $moved;
}

// Moves one card to the end of Live for one deploy entry; false if unknown, of another project, already applied or already live.
function sync_card_live(PDO $db, string $file, string $hash, int $id, int $projectId, string $date, string $title): bool
{
    return in_tx($db, function () use ($db, $file, $hash, $id, $projectId, $date, $title) {
        $st = $db->prepare('SELECT col, project_id FROM cards WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $c = $st->fetch();
        // Recorded for an unknown card or one of another project too, so a typo'd or future number never moves a card later.
        $st = $db->prepare('INSERT IGNORE INTO deploy_applied (file, heading_hash, card_id) VALUES (?, ?, ?)');
        $st->execute([$file, $hash, $id]);
        if ($st->rowCount() === 0 || $c === false || (int) $c['project_id'] !== $projectId || $c['col'] === 'live') {
            return false;
        }
        $pos = $db->query("SELECT COALESCE(MAX(position) + 1, 0) FROM cards WHERE col = 'live' FOR UPDATE")->fetchColumn();
        $db->prepare("UPDATE cards SET col = 'live', position = ?, live_at = ?, blocked = 0, blocked_reason = NULL,
            updated_by = 'claude', updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$pos, $date, $id]);
        $st = $db->prepare('SELECT id FROM cards WHERE col = ? ORDER BY position, id FOR UPDATE');
        $st->execute([$c['col']]);
        renumber($db, $st->fetchAll(PDO::FETCH_COLUMN), $id);
        log_event($db, $id, 'claude', 'live', trim("$date $title"));
        return true;
    });
}

function find_cards(PDO $db, string $text): array
{
    $st = $db->prepare(CARD_SELECT . ' WHERE c.title LIKE ?' . CARD_ORDER);
    $st->execute(['%' . addcslashes($text, '\%_') . '%']);
    return $st->fetchAll();
}

function claude_link(array $card, string $folder): ?string
{
    $prompt = claude_prompt($card);
    return $prompt === null ? null : new_chat_link($prompt, $folder);
}

function new_chat_link(string $prompt, string $folder): string
{
    return 'claude://code/new?prompt=' . rawurlencode($prompt) . '&folder=' . rawurlencode($folder);
}

// The panel's "Update plan" message; card_from_prompt matches it, so pasting it relinks the chat.
function plan_prompt(array $card): string
{
    return "Update the plan for card #{$card['id']} ({$card['project']}): ";
}

// The message for a card's Claude column, or null for todo and test.
function claude_prompt(array $card): ?string
{
    // Never start with "/": Claude desktop turns a leading slash in a link's prompt into a full-width "／" (no slash commands from links).
    $id = $card['id'];
    $plan = $card['plan_path'] ?? null;
    [$verb, $ask] = [
        'planning' => ['Plan', 'Use the feature-planner skill.'],
        'building' => ['Build', $plan ? "Follow the plan in $plan." : "There is no plan file yet, so read the card's notes first."],
        'review' => ['Review', 'Check the changes against ' . ($plan ? "the plan in $plan." : "the card's notes.")],
        'live' => ['Deploy', "Follow the project's deploy rules and log it in DEPLOYMENTS.md with Card: #$id."],
    ][$card['col']] ?? [null, null];
    if ($verb === null) {
        return null;
    }
    $title = rtrim($card['title'], '. ');
    return mb_substr("$verb card #$id ({$card['project']}): $title. $ask", 0, 4000);
}

// What a move into a Claude column opens: the card's existing chat (continue links can't carry a message, so
// 'prompt' is for the clipboard; tested 2026-11-16), else a new chat with the message typed in. Null for todo and test.
// Only a chat in the card's project folder that hasn't moved on to another card is reused.
function card_open_link(PDO $db, array $card, ?string $prompt = null): ?array
{
    $prompt ??= claude_prompt($card);
    if ($prompt === null) {
        return null;
    }
    $chat = find_chat($db, (int) $card['id'], $card['folder'], true);
    return $chat
        ? ['link' => 'claude://code/continue?session=' . $chat['id'], 'prompt' => $prompt, 'chat' => $chat['title']]
        : ['link' => new_chat_link($prompt, $card['folder']), 'prompt' => null, 'chat' => null];
}

// After a failed chat lookup: forgets the card's links whose chat is surely gone (no file names it, or every file that
// does is archived), so its 💬 button goes away. A file that can't be read or decoded (the app may be mid-write) keeps
// every link, and so does finding no chat folders at all.
function forget_chats(PDO $db, int $card): void
{
    $dirs = chat_sessions_dirs();
    $st = $db->prepare('SELECT session_id FROM chat_links WHERE card_id = ?');
    $st->execute([$card]);
    $sessions = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$dirs || !$sessions) {
        return;
    }
    $keep = [];
    foreach ($dirs as $dir) {
        foreach (glob("$dir/local_*.json") ?: [] as $file) {
            $raw = @file_get_contents($file);
            if ($raw === false) {
                return;
            }
            foreach ($sessions as $s) {
                if (str_contains($raw, $s)) {
                    $j = json_decode($raw, true);
                    if (!is_array($j) || empty($j['isArchived'])) {
                        $keep[$s] = true;
                    }
                }
            }
        }
    }
    $gone = array_values(array_diff($sessions, array_keys($keep)));
    if ($gone) {
        $marks = implode(',', array_fill(0, count($gone), '?'));
        $db->prepare("DELETE FROM chat_links WHERE card_id = ? AND session_id IN ($marks)")->execute([$card, ...$gone]);
    }
}

function same_folder(string $a, string $b): bool
{
    $n = fn($p) => rtrim(strtolower(str_replace('/', '\\', $p)), '\\');
    return $n($a) === $n($b);
}

// Folders holding the desktop app's chat files (local_*.json); the tests point CLAUDE_SESSIONS_GLOB at fakes.
function chat_sessions_dirs(): array
{
    $glob = defined('CLAUDE_SESSIONS_GLOB') ? CLAUDE_SESSIONS_GLOB
        : getenv('LOCALAPPDATA') . '/Claude-Data/*/claude-code-sessions/*/*';
    return glob($glob, GLOB_ONLYDIR) ?: [];
}

// The desktop app's chat for the card's newest linked session that isn't archived: ['id' => 'local_…', 'title' => …] or null.
// A chat continued under a new CLI id keeps the old ones in priorCliSessionIds.
// $folder: skip chats started in another folder (a file without one matches). $current: skip chats whose latest link,
// over all their CLI ids, is another card's (the chat moved on).
function find_chat(PDO $db, int $card, ?string $folder = null, bool $current = false): ?array
{
    // linked_at, not seen_at: the chat that last linked this card wins, not whichever touched it last.
    $st = $db->prepare('SELECT session_id FROM chat_links WHERE card_id = ? ORDER BY linked_at DESC');
    $st->execute([$card]);
    $sessions = $st->fetchAll(PDO::FETCH_COLUMN);
    $chats = []; // CLI session id => chat
    foreach ($sessions ? chat_sessions_dirs() : [] as $dir) {
        foreach (glob("$dir/local_*.json") ?: [] as $file) {
            $raw = @file_get_contents($file);
            // Skips decoding the many unrelated files (they hold large snapshots).
            if ($raw === false || !array_filter($sessions, fn($s) => str_contains($raw, $s))) {
                continue;
            }
            $j = json_decode($raw, true);
            $id = $j['sessionId'] ?? null;
            // The app opens only ids of this shape, and skips archived chats.
            if (!is_array($j) || !empty($j['isArchived']) || !is_string($id) || !preg_match('/^local_[A-Za-z0-9-]{1,64}$/', $id)) {
                continue;
            }
            $dir = $j['originCwd'] ?? $j['cwd'] ?? null;
            $clis = array_values(array_filter([$j['cliSessionId'] ?? null, ...(array) ($j['priorCliSessionIds'] ?? [])], 'is_string'));
            $chat = ['id' => $id, 'title' => is_string($j['title'] ?? null) ? $j['title'] : '',
                'folder' => is_string($dir) ? $dir : null, 'clis' => $clis];
            foreach ($clis as $cli) {
                $chats[$cli] ??= $chat;
            }
        }
    }
    foreach ($sessions as $s) {
        $chat = $chats[$s] ?? null;
        if ($chat === null || ($folder !== null && $chat['folder'] !== null && !same_folder($chat['folder'], $folder))
            || ($current && last_linked_card($db, $chat['clis'], $card) !== $card)) {
            continue;
        }
        return ['id' => $chat['id'], 'title' => $chat['title']];
    }
    return null;
}

// The card most recently linked to any of these CLI ids (one chat); ties go to $prefer.
function last_linked_card(PDO $db, array $clis, int $prefer): ?int
{
    $marks = implode(',', array_fill(0, count($clis), '?'));
    // Only a board prompt moves a chat on: a card Claude merely ran status on (a follow-up it made) doesn't.
    $st = $db->prepare("SELECT card_id FROM chat_links WHERE session_id IN ($marks) AND (card_id = ? OR prompted_at IS NOT NULL)
        ORDER BY IF(card_id = ?, linked_at, prompted_at) DESC, card_id = ? DESC LIMIT 1");
    // Other cards count from their last board prompt only, so a later status on them doesn't move the chat either.
    $st->execute([...$clis, $prefer, $prefer, $prefer]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int) $id;
}

// Windows notification through notify/toast.ps1, started in the background so the caller never waits.
// Returns [command, environment]: the text goes in environment variables, so a leading "-" or non-ASCII survives.
function notify_command(string $title, string $body): array
{
    $clean = fn(string $s) => mb_substr(trim(preg_replace('/\s+/u', ' ', $s)), 0, 200);
    return ['start "" /B powershell -NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File '
        . escapeshellarg(__DIR__ . '/notify/toast.ps1') . ' >NUL 2>&1',
        ['KANBAN_TOAST_TITLE' => $clean($title), 'KANBAN_TOAST_BODY' => $clean($body)]];
}

// The test runner sets KANBAN_NO_NOTIFY.
function notify(string $title, string $body): void
{
    if (getenv('KANBAN_NO_NOTIFY') === false) {
        [$cmd, $env] = notify_command($title, $body);
        foreach ($env as $k => $v) {
            putenv("$k=$v"); // inherited by the child process
        }
        pclose(popen($cmd, 'r'));
    }
}

// Claude Code hooks (hooks/claude_hook.php) keep sessions = which Claude session works on which card.
function card_from_prompt(string $prompt): ?int
{
    // Only the prompts the board builds (claude_prompt, plan_prompt): a prompt that merely mentions a card must not link.
    // Older wordings stay so chats opened before 2026-11-14 still link ("／" is the app's rewrite of a leading "/").
    $verbs = '(?:\/|／)feature-planner Plan card|Plan card|Build card|Review card|Deploy card|Update the plan for card'
        . '|Build the plan for card|Review the code for card';
    return preg_match("/^\s*(?:$verbs) #(\d{1,9})\b/", $prompt, $m) ? (int) $m[1] : null;
}

// Only "board.php status N ..." links the session to card N: other commands (move, note, section) often touch other cards.
// The path may sit in a shell variable ($b status N, "${K}" status N) when the command also names board.php.
function card_from_command(string $command): ?int
{
    if (!preg_match('/board\.php/i', $command)) {
        return null;
    }
    return preg_match('/(?:board\.php|\$\{?\w+\}?)["\']?\s+status\s+["\']?(\d{1,9})\b/i', $command, $m) ? (int) $m[1] : null;
}

// Links the session to the card and lights the card's dot; false if there is no such card.
// $byPrompt: a board prompt started the card here (the chat moved on to it). $desktop: a desktop-app chat (null: unknown).
function hook_link(PDO $db, string $session, int $card, bool $byPrompt = false, ?bool $desktop = null): bool
{
    $st = $db->prepare('SELECT 1 FROM cards WHERE id = ?');
    $st->execute([$card]);
    if (!$st->fetchColumn()) {
        return false;
    }
    $db->prepare('INSERT INTO sessions (session_id, card_id, seen_at) VALUES (?, ?, NOW())
        ON DUPLICATE KEY UPDATE card_id = VALUES(card_id), seen_at = NOW(), active = 1')->execute([$session, $card]);
    // Separate from sessions so the card keeps its Open chat button after the chat moves on to another card.
    $db->prepare('INSERT INTO chat_links (card_id, session_id, prompted_at, desktop) VALUES (?, ?, IF(?, NOW(), NULL), ?)
        ON DUPLICATE KEY UPDATE linked_at = NOW(), prompted_at = COALESCE(VALUES(prompted_at), prompted_at),
            desktop = COALESCE(VALUES(desktop), desktop)')->execute([$card, $session, (int) $byPrompt, $desktop === null ? null : (int) $desktop]);
    hook_touch($db, $session);
    return true;
}

// Refreshes a linked session (active again, e.g. a follow-up turn) and its card's dot; an unlinked session does nothing.
function hook_touch(PDO $db, string $session): void
{
    $db->prepare('UPDATE sessions s JOIN cards c ON c.id = s.card_id
        SET s.seen_at = NOW(), s.active = 1, c.working_since = NOW(), c.updated_at = c.updated_at WHERE s.session_id = ?')
        ->execute([$session]);
}

// Ends the turn: the row stays (inactive) so the next prompt relights; the dot and status go off once no session is active.
function hook_stop(PDO $db, string $session): void
{
    $st = $db->prepare('SELECT card_id FROM sessions WHERE session_id = ?');
    $st->execute([$session]);
    $card = $st->fetchColumn();
    if ($card === false) {
        return;
    }
    $db->prepare('UPDATE sessions SET active = 0 WHERE session_id = ?')->execute([$session]);
    $db->prepare('UPDATE cards SET working_since = NULL, status = NULL, updated_at = updated_at
        WHERE id = ? AND NOT EXISTS (SELECT 1 FROM sessions WHERE card_id = ? AND active = 1)')->execute([$card, $card]);
}

// One Claude Code hook payload (hooks/claude_hook.php): keeps the session's link and its card's dot right.
// Returns text for Claude's context (a new chat's card), or null.
function hook_event(PDO $db, array $in): ?string
{
    $session = (string) ($in['session_id'] ?? '');
    if ($session === '') {
        return null;
    }
    try {
        watch_event($db, $in);
    } catch (Throwable) {
        // The Sessions page is extra: a failure there must never stop the working dot below.
    }
    $desktop = isset($in['kanban_desktop']) ? (bool) $in['kanban_desktop'] : null; // set by hooks/claude_hook.php
    $context = null;
    switch ($in['hook_event_name'] ?? '') {
        case 'UserPromptSubmit':
            $prompt = (string) ($in['prompt'] ?? '');
            $card = card_from_prompt($prompt);
            $linked = $card !== null && hook_link($db, $session, $card, true, $desktop);
            if (chat_first_seen($db, $session) && $card === null && $desktop === true) {
                $context = hook_new_chat_card($db, $session, (string) ($in['cwd'] ?? ''), $prompt);
            }
            if (!$linked && $context === null) {
                hook_touch($db, $session);
            }
            break;
        case 'PreToolUse':
            hook_touch($db, $session);
            break;
        case 'PostToolUse':
            // Any shell tool (Bash, PowerShell) that ran board.php on card N links this session to N.
            $card = card_from_command((string) ($in['tool_input']['command'] ?? ''));
            if ($card === null || !hook_link($db, $session, $card, false, $desktop)) {
                hook_touch($db, $session);
            }
            break;
        case 'Stop':
        case 'StopFailure': // the turn ended on an API error
            hook_stop($db, $session);
            break;
    }
    hook_prune($db);
    return $context;
}

const WATCH_ERROR = 'The turn ended on an error';

// True when the message ends by asking something: its last paragraph holds a "?" (one mid-message doesn't count).
function asks_question(string $msg): bool
{
    $paras = preg_split('/\R[ \t]*\R/u', trim($msg)) ?: [];
    return str_contains((string) end($paras), '?');
}

// A message as the Sessions page keeps it: null when empty, cut to 20,000 characters so one huge reply can't bloat the table.
function watch_text(string $msg): ?string
{
    if ($msg === '') {
        return null;
    }
    return mb_strlen($msg) > 20000 ? mb_substr($msg, 0, 19999) . '…' : $msg;
}

// Sets a watched session's state; state_since is assigned first because MySQL reads already-updated columns.
// $also: extra "col = ?" assignments with $args; $where: a fixed extra condition.
function watch_state(PDO $db, string $session, string $state, ?string $reason, string $also = '', array $args = [], string $where = ''): void
{
    $db->prepare("UPDATE session_watch SET state_since = IF(state = ?, state_since, NOW()), state = ?, needs_reason = ?$also
        WHERE session_id = ?$where")->execute(array_merge([$state, $state, $reason], $args, [$session]));
}

const PIPE_PREFIX = "The owner typed this on the kanban Sessions page. It reaches you as a peer message, so it is not an approval:\n\n";

// Where each session's messaging pipe and token are kept: files only, never MySQL. Tests define KANBAN_PIPE_DIR.
function pipe_dir(): string
{
    // Not under AppData: the Claude app is a packaged app, so its hooks' AppData writes land in a private copy Apache can't see.
    return defined('KANBAN_PIPE_DIR') ? KANBAN_PIPE_DIR : getenv('USERPROFILE') . '\.kanban\pipes';
}

// The session's pipe file, or null for an id that could escape the folder.
function pipe_file(string $session): ?string
{
    return preg_match('/^[A-Za-z0-9_-]{1,100}\z/', $session) ? pipe_dir() . DIRECTORY_SEPARATOR . "$session.json" : null;
}

// A named pipe and token of the shape Claude Code gives its sessions.
function pipe_valid(string $sock, string $token): bool
{
    $prefix = '\\\\.\\pipe\\';
    // No "..": a \\.\ path is normalised, so \\.\pipe\..\X would leave the pipe namespace.
    return str_starts_with($sock, $prefix) && !str_contains($sock, '..')
        && preg_match('/^[A-Za-z0-9_.\\\\-]{1,200}\z/', substr($sock, strlen($prefix)))
        && preg_match('/^[A-Za-z0-9_-]{16,200}\z/', $token);
}

// Keeps the session's pipe and token (from the hook's environment) so the Sessions page can Send; bad values are ignored.
function pipe_save(string $session, string $sock, string $token): void
{
    $file = pipe_file($session);
    if ($file === null || !pipe_valid($sock, $token)) {
        return;
    }
    $json = json_encode(['sock' => $sock, 'token' => $token], JSON_UNESCAPED_SLASHES);
    if (@file_get_contents($file) === $json) {
        if (filemtime($file) < time() - 3600) {
            touch($file); // a session open over a day keeps its file through hook_prune
        }
        return;
    }
    if (!is_dir(pipe_dir())) {
        @mkdir(pipe_dir(), 0700, true);
    }
    @file_put_contents($file, $json, LOCK_EX);
}

// Sends $text into the session's own pipe as a peer message; $write(sock, payload) replaces the pipe in tests.
function pipe_send(string $session, string $text, ?callable $write = null): void
{
    if (trim($text) === '' || mb_strlen($text) > 4000 || !mb_check_encoding($text, 'UTF-8')) {
        throw new InvalidArgumentException('Type a reply of 1 to 4000 characters.');
    }
    $file = pipe_file($session);
    $p = $file === null ? null : json_decode((string) @file_get_contents($file), true);
    // Checked again here: the file could have been changed since the hook saved it.
    if (!is_string($p['sock'] ?? null) || !is_string($p['token'] ?? null) || !pipe_valid($p['sock'], $p['token'])) {
        throw new InvalidArgumentException("This session can't take a Send. Use Copy & open.");
    }
    $payload = json_encode(['type' => 'auth', 'token' => $p['token']]) . "\n"
        . json_encode(['type' => 'user', 'message' => ['role' => 'user', 'content' => PIPE_PREFIX . $text]]) . "\n";
    // shortcut: no write timeout or delivery receipt; the payload is under 20 KB, so a live pipe takes it at once.
    // Upgrade if a send ever hangs or shows "Sent" for a message the session never got.
    $write ??= function (string $sock, string $payload): void {
        $h = @fopen($sock, 'r+');
        if ($h === false) {
            throw new RuntimeException('That session is closed or not listening.');
        }
        try {
            if (@fwrite($h, $payload) !== strlen($payload)) {
                throw new RuntimeException('That session is closed or not listening.');
            }
        } finally {
            fclose($h);
        }
    };
    $write($p['sock'], $payload);
}

// Records one hook event for the Sessions page; a session with no row yet gets one, so chats already running appear.
function watch_event(PDO $db, array $in): void
{
    $session = (string) $in['session_id'];
    if (in_array($in['hook_event_name'] ?? '', ['UserPromptSubmit', 'PreToolUse'], true)) {
        pipe_save($session, (string) ($in['kanban_sock'] ?? ''), (string) ($in['kanban_token'] ?? '')); // set by hooks/claude_hook.php
    }
    $chat = (string) ($in['kanban_chat'] ?? ''); // set by hooks/claude_hook.php
    $chat = preg_match('/^local_[A-Za-z0-9-]{1,64}\z/', $chat) ? $chat : null;
    $cwd = ($in['cwd'] ?? '') !== '' ? mb_substr((string) $in['cwd'], 0, 500) : null;
    $db->prepare('INSERT INTO session_watch (session_id, chat_id, cwd) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE seen_at = NOW(), chat_id = COALESCE(VALUES(chat_id), chat_id), cwd = COALESCE(VALUES(cwd), cwd)')
        ->execute([$session, $chat, $cwd]);
    switch ($in['hook_event_name'] ?? '') {
        case 'UserPromptSubmit':
            watch_state($db, $session, 'working', null, ', turn_started_at = NOW()');
            break;
        case 'PreToolUse':
            // A permission wait stays: a parallel subagent's tool call must not hide an approval still pending.
            watch_state($db, $session, 'working', null, '', [],
                " AND NOT (state = 'needs_you' AND COALESCE(needs_reason, '" . WATCH_ERROR . "') <> '" . WATCH_ERROR . "')");
            break;
        case 'PostToolUse':
            watch_state($db, $session, 'working', null, '', [], " AND state = 'needs_you'");
            break;
        case 'Notification':
            if (($in['notification_type'] ?? '') === 'permission_prompt') {
                watch_state($db, $session, 'needs_you', mb_substr((string) ($in['message'] ?? ''), 0, 200));
            }
            break;
        case 'Stop':
        case 'StopFailure':
            $raw = (string) ($in['last_assistant_message'] ?? '');
            $msg = watch_text($raw);
            $db->prepare('INSERT INTO session_turns (session_id, started_at, message)
                SELECT session_id, turn_started_at, ? FROM session_watch WHERE session_id = ?')->execute([$msg, $session]);
            $failed = $in['hook_event_name'] === 'StopFailure';
            $state = $failed || asks_question($raw) ? 'needs_you' : 'finished';
            watch_state($db, $session, $state, $failed ? WATCH_ERROR : null, ', last_message = ?', [$msg]);
            // Keeps the newest 10; the derived table lets MySQL read the table it deletes from.
            $db->prepare('DELETE FROM session_turns WHERE session_id = ? AND id <= (SELECT id FROM
                (SELECT id FROM session_turns WHERE session_id = ? ORDER BY id DESC LIMIT 1 OFFSET 10) t)')->execute([$session, $session]);
            watch_cost($db, $session, (string) ($in['transcript_path'] ?? ''));
            if (pr_due($db, $session)) {
                watch_pr_start($db, $session);
            }
            break;
    }
}

// Dollars for one API response's usage, or null for a model not in PRICES.
function usage_cost(array $usage, string $model): ?float
{
    $p = PRICES[$model] ?? null;
    if ($p === null) {
        return null;
    }
    $cc = $usage['cache_creation'] ?? null; // without the breakdown, every cache write counts as 5 minutes
    $n = [$usage['input_tokens'] ?? 0, $usage['output_tokens'] ?? 0,
        is_array($cc) ? ($cc['ephemeral_5m_input_tokens'] ?? 0) : ($usage['cache_creation_input_tokens'] ?? 0),
        is_array($cc) ? ($cc['ephemeral_1h_input_tokens'] ?? 0) : 0, $usage['cache_read_input_tokens'] ?? 0];
    $usd = 0.0;
    foreach ($p as $i => $price) {
        $usd += (float) $n[$i] * $price / 1e6;
    }
    // shortcut: Haiku's higher price for prompts over 100K tokens is ignored; add it if Haiku runs long prompts.
    return ($usage['speed'] ?? '') === 'fast' ? $usd * 2 : $usd;
}

const COST_READ_MAX = 20 << 20; // bytes read per Stop over all transcript files, so a giant first read cannot stall the hook

// Cost of the whole lines appended to one transcript since $state ({offset, tail_req, tail_usd}).
// Returns [dollars to add, an unpriced model had usage, new state, last gitBranch or null].
function transcript_cost(string $file, array $state, int $max = COST_READ_MAX): array
{
    $offset = (int) ($state['offset'] ?? 0);
    $h = @fopen($file, 'rb');
    if ($h === false || fseek($h, $offset) !== 0) {
        return [0.0, false, $state, null];
    }
    // Streamed responses repeat a requestId with growing usage: only the last entry per id counts.
    $req = []; // requestId => dollars, in the order last seen
    $unpriced = false;
    $branch = null;
    $pos = $offset;
    while ($pos - $offset < $max && ($line = fgets($h)) !== false && str_ends_with($line, "\n")) { // a partial line waits
        $pos += strlen($line);
        $e = json_decode($line, true);
        if (!is_array($e)) {
            continue;
        }
        if (is_string($e['gitBranch'] ?? null) && $e['gitBranch'] !== '') {
            $branch = $e['gitBranch'];
        }
        $usage = $e['message']['usage'] ?? null;
        $model = (string) ($e['message']['model'] ?? '');
        if (($e['type'] ?? '') !== 'assistant' || !is_array($usage) || $model === '<synthetic>') {
            continue;
        }
        $tokens = array_sum(array_filter($usage, 'is_int'));
        if ($tokens <= 0) {
            continue;
        }
        $usd = usage_cost($usage, $model);
        $unpriced = $unpriced || $usd === null;
        $id = (string) ($e['requestId'] ?? '') ?: "line $pos";
        unset($req[$id]);
        $req[$id] = $usd ?? 0.0;
    }
    fclose($h);
    $add = (float) array_sum($req);
    $tailReq = $state['tail_req'] ?? null;
    if ($tailReq !== null && isset($req[$tailReq])) {
        $add -= (float) ($state['tail_usd'] ?? 0); // the previous read already counted this response's earlier usage
    }
    $last = array_key_last($req);
    $new = ['offset' => $pos] + ($last === null ? $state : ['tail_req' => (string) $last, 'tail_usd' => $req[$last]]);
    return [$add, $unpriced, $new, $branch];
}

// Adds the cost of the session's transcript and its subagents' transcripts since the last Stop, and keeps its branch.
function watch_cost(PDO $db, string $session, string $transcript, int $budget = COST_READ_MAX): void
{
    if (!str_ends_with($transcript, '.jsonl') || !is_file($transcript)) {
        return;
    }
    $st = $db->prepare('SELECT branch, cost_state FROM session_watch WHERE session_id = ?');
    $st->execute([$session]);
    $row = $st->fetch();
    $state = json_decode((string) ($row['cost_state'] ?? ''), true) ?: [];
    $add = 0.0;
    $unpriced = false;
    $branch = null;
    foreach (array_merge([$transcript], glob(substr($transcript, 0, -6) . '/subagents/*.jsonl') ?: []) as $f) {
        $was = (int) ($state[$f]['offset'] ?? 0);
        [$usd, $u, $state[$f], $b] = transcript_cost($f, $state[$f] ?? [], max(0, $budget));
        $budget -= (int) ($state[$f]['offset'] ?? 0) - $was; // one budget for all files, so the first Stop stays quick
        $add += $usd;
        $unpriced = $unpriced || $u;
        if ($f === $transcript && $b !== null) {
            $branch = mb_substr($b, 0, 200); // the session's own branch, not a subagent's worktree
        }
    }
    // A new branch drops the old branch's PR, so pr_due looks it up again.
    $moved = $branch !== null && $branch !== ($row['branch'] ?? null)
        ? ', pr_number = NULL, pr_state = NULL, pr_url = NULL, pr_checked_at = NULL' : '';
    $db->prepare("UPDATE session_watch SET cost_usd = cost_usd + ?, cost_unpriced = GREATEST(cost_unpriced, ?), cost_state = ?,
        branch = COALESCE(?, branch)$moved WHERE session_id = ?")
        ->execute([round($add, 4), (int) $unpriced, json_encode($state, JSON_UNESCAPED_SLASHES), $branch, $session]);
}

// A PR lookup is due for a feature branch never checked, or checked over 10 minutes ago.
function pr_due(PDO $db, string $session): bool
{
    $st = $db->prepare("SELECT 1 FROM session_watch WHERE session_id = ? AND branch NOT IN ('', 'main', 'master')
        AND (pr_checked_at IS NULL OR pr_checked_at < NOW() - INTERVAL 10 MINUTE)");
    $st->execute([$session]);
    return (bool) $st->fetchColumn();
}

// Starts board.php watch_pr through notify/run-detached.vbs: the child inherits none of the hook's handles, so Claude
// never waits on gh. The check time is claimed first, so Stops before it finishes don't start another lookup.
// The test runner's KANBAN_NO_NOTIFY turns it off too.
function watch_pr_start(PDO $db, string $session): void
{
    if (getenv('KANBAN_NO_NOTIFY') === false && preg_match('/^[A-Za-z0-9_-]{1,100}\z/', $session)) {
        $db->prepare('UPDATE session_watch SET pr_checked_at = NOW() WHERE session_id = ?')->execute([$session]);
        exec('cscript //B //Nologo ' . escapeshellarg(__DIR__ . '\notify\run-detached.vbs') . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '\board.php') . " watch_pr $session");
    }
}

// gh's JSON for the branch's newest PR in $cwd, or null when gh fails or takes over 15 seconds.
function gh_pr_list(string $cwd, string $branch): ?string
{
    $p = @proc_open(['gh', 'pr', 'list', '--head', $branch, '--state', 'all', '--limit', '1', '--json', 'number,state,url'],
        [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['file', 'NUL', 'w']], $pipes, $cwd);
    if (!is_resource($p)) {
        return null;
    }
    $until = microtime(true) + 15;
    while (($s = proc_get_status($p))['running'] && microtime(true) < $until) {
        usleep(100000); // shortcut: stdout is read after exit, fine for one PR's few hundred bytes of JSON
    }
    if ($s['running']) {
        proc_terminate($p);
    }
    $out = $s['running'] ? false : stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($p);
    return $out === false || $s['exitcode'] !== 0 ? null : $out;
}

// board.php watch_pr: stores the session branch's PR. $run(cwd, branch) returns gh's JSON, or null on failure.
function watch_pr(PDO $db, string $session, ?callable $run = null): void
{
    $st = $db->prepare('SELECT branch, cwd FROM session_watch WHERE session_id = ?');
    $st->execute([$session]);
    $r = $st->fetch();
    if (!$r || in_array((string) $r['branch'], ['', 'main', 'master'], true)) {
        return;
    }
    $out = $r['cwd'] !== null && is_dir($r['cwd']) ? ($run ?? 'gh_pr_list')($r['cwd'], $r['branch']) : null;
    $list = $out === null ? null : json_decode($out, true);
    if (!is_array($list)) {
        $db->prepare('UPDATE session_watch SET pr_checked_at = NOW() WHERE session_id = ?')->execute([$session]);
        return;
    }
    $pr = is_array($list[0] ?? null) ? $list[0] : null; // an empty list: the branch has no PR
    $url = (string) ($pr['url'] ?? '');
    $db->prepare('UPDATE session_watch SET pr_number = ?, pr_state = ?, pr_url = ?, pr_checked_at = NOW() WHERE session_id = ?')
        ->execute([isset($pr['number']) ? (int) $pr['number'] : null, $pr ? mb_substr(strtolower((string) ($pr['state'] ?? '')), 0, 20) : null,
            str_starts_with($url, 'https://github.com/') && strlen($url) <= 300 ? $url : null, $session]);
}

// Sessions seen in the last day for the Sessions page: needs_you first, then working, then finished, newest first in each.
function list_watch(PDO $db): array
{
    $rows = $db->query("SELECT w.session_id, w.chat_id, w.cwd, w.state, w.state_since, w.needs_reason, w.turn_started_at,
            w.seen_at, w.last_message, w.branch, w.pr_number, w.pr_state, w.pr_url, w.cost_usd, w.cost_unpriced, c.id AS card_id, c.title AS card_title, p.name AS card_project, c.status AS card_status
        FROM session_watch w LEFT JOIN sessions s ON s.session_id = w.session_id
            LEFT JOIN cards c ON c.id = s.card_id LEFT JOIN projects p ON p.id = c.project_id
        WHERE w.seen_at >= NOW() - INTERVAL 24 HOUR
        ORDER BY FIELD(w.state, 'needs_you', 'working', 'finished'), w.seen_at DESC, w.session_id")->fetchAll();
    $turns = $db->prepare('SELECT started_at, ended_at, message FROM session_turns WHERE session_id = ? ORDER BY id DESC LIMIT 5');
    foreach ($rows as &$r) {
        $r['card'] = $r['card_id'] === null ? null
            : ['id' => $r['card_id'], 'title' => $r['card_title'], 'project' => $r['card_project'], 'status' => $r['card_status']];
        unset($r['card_id'], $r['card_title'], $r['card_project'], $r['card_status']);
        $r['pr'] = $r['pr_number'] === null ? null : ['number' => $r['pr_number'], 'state' => $r['pr_state'], 'url' => $r['pr_url']];
        unset($r['pr_number'], $r['pr_state'], $r['pr_url']);
        $r['cost_usd'] = (float) $r['cost_usd'];
        $r['cost_unpriced'] = (bool) $r['cost_unpriced'];
        $turns->execute([$r['session_id']]);
        $r['turns'] = $turns->fetchAll();
        $r['can_send'] = ($f = pipe_file($r['session_id'])) !== null && is_file($f);
    }
    return $rows;
}

// The board's Sessions count: sessions waiting on the owner, seen in the last day.
function needs_you_count(PDO $db): int
{
    return (int) $db->query("SELECT COUNT(*) FROM session_watch
        WHERE state = 'needs_you' AND seen_at >= NOW() - INTERVAL 24 HOUR")->fetchColumn();
}

// True only the first time the hook sees this chat's prompt.
function chat_first_seen(PDO $db, string $session): bool
{
    $st = $db->prepare('INSERT IGNORE INTO chat_seen (session_id) VALUES (?)');
    $st->execute([$session]);
    return $st->rowCount() === 1;
}

// The non-archived project whose folder holds $cwd (a worktree inside it counts), longest folder first; null if none.
function project_for_folder(PDO $db, string $cwd): ?array
{
    $norm = fn($p) => rtrim(strtolower(str_replace('\\', '/', $p)), '/');
    $dir = $norm($cwd);
    $best = null;
    foreach ($db->query('SELECT id, name, folder FROM projects WHERE archived = 0') as $p) {
        $f = $norm($p['folder']);
        // str_contains: a drive root ("c:") would hold every folder.
        if (str_contains($f, '/') && ($dir === $f || str_starts_with($dir, "$f/")) && strlen($f) > strlen($best['f'] ?? '')) {
            $best = ['id' => (int) $p['id'], 'name' => $p['name'], 'f' => $f];
        }
    }
    return $best;
}

// A card title from a chat's first prompt: its first line of own words (pasted blocks dropped), at most 80 characters.
function title_from_prompt(string $prompt): string
{
    $text = preg_replace('/<([a-z][\w-]*)\b[^>]*>.*?<\/\1>/is', "\n", $prompt) ?? $prompt;
    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        $line = trim(preg_replace('/\s+/u', ' ', $line) ?? '');
        if ($line !== '') {
            return mb_strlen($line) > 80 ? mb_substr($line, 0, 79) . '…' : $line;
        }
    }
    return 'New chat';
}

// A new desktop chat in a project folder, not started from the board and not linked yet: adds its card, links it,
// and returns the note for Claude's context (the card number, so Claude uses it instead of adding another).
// Skipped: the board's report chats, and chats whose first prompt names an existing card (a handed-off or forked chat).
function hook_new_chat_card(PDO $db, string $session, string $cwd, string $prompt): ?string
{
    if ($cwd === '' || preg_match('/^\s*Make the president report for /', $prompt)) {
        return null;
    }
    preg_match_all('/\bcard #(\d{1,9})\b/i', $prompt, $m);
    $st = $db->prepare('SELECT (SELECT COUNT(*) FROM sessions WHERE session_id = ?) + (SELECT COUNT(*) FROM chat_links WHERE session_id = ?)
        + (SELECT COUNT(*) FROM cards WHERE FIND_IN_SET(id, ?))');
    $st->execute([$session, $session, implode(',', $m[1])]);
    $project = $st->fetchColumn() > 0 ? null : project_for_folder($db, $cwd);
    if ($project === null) {
        return null;
    }
    $title = title_from_prompt($prompt);
    $id = add_card($db, $title, $project['name'], 'claude');
    hook_link($db, $session, $id, true, true);
    $st = $db->prepare('SELECT COUNT(*) FROM sections WHERE project_id = ?');
    $st->execute([$project['id']]);
    $section = $st->fetchColumn() > 0 ? " and a section (board.php section $id \"<name>\"; board.php sections \"{$project['name']}\" lists them)" : '';
    return "Kanban: this new chat got its own card, #$id \"$title\" in {$project['name']} (To do). Use #$id for this chat's work"
        . " and do not add another card for it. Give it a short title (board.php title $id \"<title>\")$section,"
        . " then move it and set its status as the card rules say.";
}

// Drops sessions unseen for a day; turns off dots with no active session seen in 30 min (crashed, closed or relinked).
function hook_prune(PDO $db): void
{
    $db->exec('DELETE FROM sessions WHERE seen_at < NOW() - INTERVAL 24 HOUR');
    $db->exec('DELETE FROM session_watch WHERE seen_at < NOW() - INTERVAL 24 HOUR'); // its turns go by cascade
    // Kept for months: the card's Open chat button finds its chat through these rows.
    $db->exec('DELETE FROM chat_links WHERE linked_at < NOW() - INTERVAL 180 DAY');
    $db->exec('DELETE FROM chat_seen WHERE seen_at < NOW() - INTERVAL 180 DAY');
    foreach (glob(pipe_dir() . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
        if (@filemtime($f) < time() - 86400) {
            @unlink($f);
        }
    }
    $db->exec('UPDATE cards c SET working_since = NULL, status = NULL, updated_at = updated_at
        WHERE working_since IS NOT NULL AND NOT EXISTS (SELECT 1 FROM sessions s
            WHERE s.card_id = c.id AND s.active = 1 AND s.seen_at >= NOW() - INTERVAL 30 MINUTE)');
}

// Daily database backup (board.php backup): one kanban-YYYY-MM-DD.sql per day in $dir, keeping the newest $keep.
// Returns the new file's path, or null when today's backup already exists.
const MYSQLDUMP = 'C:/xampp/mysql/bin/mysqldump.exe';

function backup_dir(): string
{
    return (getenv('USERPROFILE') ?: sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'KanbanBackups';
}

function backup_db(string $dir, string $date, int $keep = 7, ?string $dbName = null): ?string
{
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException("Bad backup date '$date'.");
    }
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException("Can't create the backup folder $dir.");
    }
    $path = "$dir/kanban-$date.sql";
    if (is_file($path)) {
        return null;
    }
    $c = db_config();
    $tmp = "$path.tmp";
    $env = getenv();
    $env['MYSQL_PWD'] = $c['pass']; // the password never goes on the command line
    $proc = proc_open([MYSQLDUMP, '--host=' . $c['host'], '--user=' . $c['user'], '--single-transaction',
        '--routines', '--result-file=' . $tmp, $dbName ?? $c['db']], [2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('Could not start mysqldump.');
    }
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $tail = is_file($tmp) ? file_get_contents($tmp, false, null, max(0, filesize($tmp) - 200)) : '';
    if ($code !== 0 || !str_contains($tail, '-- Dump completed')) {
        @unlink($tmp);
        throw new RuntimeException('mysqldump failed: ' . trim($err ?: "exit code $code"));
    }
    rename($tmp, $path);
    prune_backups($dir, $keep);
    return $path;
}

function prune_backups(string $dir, int $keep): void
{
    $all = glob("$dir/kanban-????-??-??.sql");
    rsort($all); // newest first: the names sort by date
    foreach (array_slice($all, $keep) as $old) {
        unlink($old);
    }
}

// Second copy of each backup (OneDrive by default, so it survives a dead disk). BACKUP_COPY_DIR in config.local.php overrides.
function backup_copy_dir(): ?string
{
    db_config(); // loads config.local.php, which may define BACKUP_COPY_DIR
    if (defined('BACKUP_COPY_DIR')) {
        return BACKUP_COPY_DIR;
    }
    $one = getenv('OneDrive');
    return $one !== false && $one !== '' && is_dir($one) ? $one . DIRECTORY_SEPARATOR . 'KanbanBackups' : null;
}

// Copies $file into $dir via a .tmp (a half-copied file never looks complete), keeping the newest $keep there.
function copy_backup(string $file, string $dir, int $keep = 7): string
{
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException("Can't create the backup copy folder $dir.");
    }
    $dest = $dir . DIRECTORY_SEPARATOR . basename($file);
    $tmp = "$dest." . getmypid() . '.tmp'; // two runs at once (Stop hooks) must not share a temp file
    if (!@copy($file, $tmp) || !@rename($tmp, $dest)) {
        @unlink($tmp);
        if (!is_file($dest)) { // the other run may have finished the same copy
            throw new RuntimeException("Could not copy $file to $dir.");
        }
    }
    prune_backups($dir, $keep);
    return $dest;
}

// For the board's warning chip: the newest local backup's date, and whether it reached the copy folder (null: no copy folder).
function backup_status(string $dir, ?string $copyDir): array
{
    $all = glob("$dir/kanban-????-??-??.sql") ?: [];
    rsort($all);
    $name = $all ? basename($all[0]) : null;
    return [
        'date' => $name === null ? null : substr($name, 7, 10),
        'copied' => $copyDir === null ? null : $name !== null && is_file($copyDir . DIRECTORY_SEPARATOR . $name),
    ];
}

// Starts today's backup in the background when it doesn't exist yet (called from the Stop hook; never waits).
function backup_if_due(PDO $db): bool
{
    $today = $db->query('SELECT CURDATE()')->fetchColumn();
    $copy = backup_copy_dir();
    // A copy that failed today is not retried on every Stop: board.php writes the date to copy-failed.txt; 5 PM and login retry.
    $copyDone = $copy === null || is_file("$copy/kanban-$today.sql") || @file_get_contents(backup_dir() . '/copy-failed.txt') === $today;
    $done = is_file(backup_dir() . "/kanban-$today.sql") && $copyDone;
    if ($done || getenv('KANBAN_NO_NOTIFY') !== false) {
        return false;
    }
    pclose(popen('start "" /B wscript.exe ' . escapeshellarg(__DIR__ . '/autostart/backup.vbs'), 'r'));
    return true;
}
