# Kanban

A local kanban board for working with Claude Code. One board for all your projects; Claude moves the cards as it works, and you can drag them too. Dragging a card into a work column opens a new Claude desktop session in that project's folder with the right message typed in.

![Kanban board with cards across To do, Planning, Building, Review, You test and Live](docs/screenshot.png)

```
To do → Planning → Building → Review → You test → Live
```

Plain PHP + MySQL + vanilla JS. No framework, no dependencies. Built for XAMPP on Windows.

## Setup

1. Copy this folder to `C:\xampp\htdocs\kanban` and start Apache and MySQL in XAMPP.
2. Create the database:
   ```
   C:\xampp\mysql\bin\mysql.exe -uroot -e "CREATE DATABASE kanban CHARACTER SET utf8mb4"
   C:\xampp\mysql\bin\mysql.exe -uroot kanban < schema.sql
   ```
3. Add your projects: copy `seed.example.sql` to `seed.local.sql`, put in your project names and folders, then:
   ```
   C:\xampp\mysql\bin\mysql.exe -uroot kanban < seed.local.sql
   ```
4. Open http://localhost/kanban.

Database settings other than XAMPP's default (`root`, no password) go in `config.local.php` (git-ignored); see `config.php`.

## Command line (used by Claude)

```
php board.php add "<title>" <project> [section]  # prints #id
php board.php title <id> "<text>"         # rename a card
php board.php move <id> <column> [pos]    # todo, planning, building, review, test, live
php board.php delete <id>                 # the card and its notes, for good
php board.php block <id> "<question>"
php board.php unblock <id>
php board.php find "<text>"
php board.php list                        # JSON of every card not in Live, newest first: id, project, title, col, reason, updated
php board.php finished "<YYYY-MM-DD HH:MM:SS>"  # JSON of the cards that went Live since then, newest first
php board.php status <id> "<text>"        # what Claude is doing now; "" clears
php board.php note <id> "<text>"
php board.php notes <id>                  # oldest first
php board.php plan <id> <path>            # a .md file inside the project folder
php board.php section <id> "<name>"       # one of the card's project sections; none clears
php board.php sections <project>          # the project's sections, in report order
php board.php projects                    # every project: name | folder | sections
php board.php report <project> <from> <to>  # JSON of Done and underway cards per section, dates YYYY-MM-DD
php board.php sync                        # cards named in new verified DEPLOYMENTS.md entries go Live; prints the count
php board.php backup                      # today's backup, if there is none yet (see Backups)
```

Upgrading an older board: back up, then run each file in `migrations/` that you have not run yet, once, in number order (002 to 013 today): `C:\xampp\mysql\bin\mysql.exe -uroot kanban < migrations/002_v2.sql`, and so on. The first lines of a file say when it needs something more. A new board needs none of them: `schema.sql` has everything.

To have Claude keep the board current, add a rule to your `~/.claude/CLAUDE.md` telling it to run these commands as work moves on.

## Working dot (hooks, optional)

A card shows a pulsing dot while a Claude Code session works on it. Claude Code hooks run `hooks/claude_hook.php`, which links a session to card N when the prompt starts with one of the board's messages (`Build card #N`, …) or when Claude runs `board.php status N`, and turns the dot and status off when the session stops (or after 30 min unseen). The dot and the Needs you count are optional. For the daily backup alone, add only the `Stop` entry. Add one entry per event to `~/.claude/settings.json`, next to any hooks you already have:

```json
"hooks": {
  "UserPromptSubmit": [{ "hooks": [{ "type": "command", "command": "C:/xampp/php/php.exe C:/xampp/htdocs/kanban/hooks/claude_hook.php", "timeout": 5 }] }],
  "PreToolUse":  [{ "matcher": "*", "hooks": [{ "type": "command", "command": "C:/xampp/php/php.exe C:/xampp/htdocs/kanban/hooks/claude_hook.php", "timeout": 5 }] }],
  "PostToolUse": [{ "matcher": "*", "hooks": [{ "type": "command", "command": "C:/xampp/php/php.exe C:/xampp/htdocs/kanban/hooks/claude_hook.php", "timeout": 5 }] }],
  "Stop":        [{ "hooks": [{ "type": "command", "command": "C:/xampp/php/php.exe C:/xampp/htdocs/kanban/hooks/claude_hook.php", "timeout": 5 }] }],
  "StopFailure": [{ "hooks": [{ "type": "command", "command": "C:/xampp/php/php.exe C:/xampp/htdocs/kanban/hooks/claude_hook.php", "timeout": 5 }] }],
  "Notification": [{ "matcher": "permission_prompt", "hooks": [{ "type": "command", "command": "C:/xampp/php/php.exe C:/xampp/htdocs/kanban/hooks/claude_hook.php", "timeout": 5 }] }]
}
```

The same events also keep the **Needs you** count on the top bar: how many Claude sessions seen in the last day wait on you (a question at the end of a reply, a failed turn, or a permission prompt, which the Notification entry reports). Click it to show only the cards those sessions work on. Needs `migrations/011_session_watch.sql`, `012` and `013`.

The hook always exits 0 and prints nothing, so a stopped MySQL never gets in Claude's way.

Blocking a card (from the page or `board.php block`) also shows a Windows notification, "Card #N needs you", through `notify/toast.ps1`. Set the environment variable `KANBAN_NO_NOTIFY` to turn it off.

## How the Claude link works

Dropping a card into Planning, Building, Review or Live opens
`claude://code/new?prompt=<message>&folder=<project folder>`. The message is typed in, not sent: you press Enter. Claude desktop asks you to confirm the folder each time. Note: `prompt=` works; `q=` did not fill the message in testing.

## Backups

`php board.php backup` saves the database to `%USERPROFILE%\KanbanBackups\kanban-YYYY-MM-DD.sql`, once a day, keeping the newest 7. It runs by itself at login (`autostart/open-kanban.vbs`), every day at 5 PM through a Windows scheduled task, and when a Claude turn ends with no backup for today yet (the Stop hook). The 5 PM task is skipped if the PC is off or asleep then; the other two catch up. Create the task with:

```
schtasks /Create /SC DAILY /ST 17:00 /TN "Kanban backup" /TR "wscript.exe \"C:\xampp\htdocs\kanban\autostart\backup.vbs\""
``` When MySQL is off it skips quietly; when a dump fails you get a toast.

Each day's backup is also copied to `%OneDrive%\KanbanBackups` (newest 7 kept there too), so a dead disk doesn't take the backups with it. To use another folder, add `define('BACKUP_COPY_DIR', 'D:\\Backups\\Kanban');` to `config.local.php` before its `return`. With no OneDrive and no `BACKUP_COPY_DIR`, nothing is copied. A failed copy shows a toast. The board's top bar shows a warning when there is no backup, the newest is 2 or more days old, or today's backup was not copied.

Restore a backup (this replaces the board's current data):

```
C:\xampp\mysql\bin\mysql.exe -uroot kanban < "%USERPROFILE%\KanbanBackups\kanban-YYYY-MM-DD.sql"
```

## Claude inbox

For two Claude accounts: you type in one chat (`/inbox`) and every planner, builder and small job runs on the other account in the background, in either of two Claude setups there (config folders named `~/.claude-<setup>`). The scripts live in the `bin` folder of the first setup and the skill in `~/.claude/skills/inbox`, not in this repo.

The **Inbox** link on the top bar shows each session of both setups, with its side and card:

| State | Meaning |
|---|---|
| working | Busy. |
| needs you | Waiting for an answer, or a planner or small job that ended its turn. |
| in its own window | Opened by hand: the inbox cannot answer it. Type `/bg` in that window to hand it over. |
| finished | Nothing to do. |

A small-job brief starts with `Fix card #N (<project>): <title>.`, which links that session to the card like the board's own prompts do.

After a restart, a notification says how many sessions stopped. Create its task once, from an administrator PowerShell or command prompt (Windows skips it on battery power unless you untick that in Task Scheduler):

```
schtasks /Create /SC ONLOGON /TN "Claude inbox boot" /TR "wscript.exe C:\xampp\htdocs\kanban\autostart\inbox-boot.vbs"
```

A second task opens the inbox window at 7:55 every day and at 14:55 on Fridays when it is closed, so the 8 AM message and the Friday jobs have somewhere to run. Create it once, from PowerShell:

```
$a = New-ScheduledTaskAction -Execute wscript.exe -Argument '"C:\xampp\htdocs\kanban\autostart\inbox-boot.vbs" inbox-open.ps1'
$t = (New-ScheduledTaskTrigger -Daily -At 7:55), (New-ScheduledTaskTrigger -Weekly -DaysOfWeek Friday -At 14:55)
$s = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
Register-ScheduledTask -TaskName 'Claude inbox open' -Action $a -Trigger $t -Settings $s
```

## Keyboard

Shortcuts do nothing while you type in a box or a popup is open.

- `/` search (searches titles, projects, sections, status and notes)
- `n` new card
- `j` / `k` next / previous card
- `1`–`6` move the focused card to Todo … Live
- `Enter` open the focused card
- `?` show this list

## Safety

The board only answers local requests (`Require local`, `localhost` host check, same-origin writes). The CLI, config, schema, tests and `.git` are not served over HTTP.

## Tests

```
php tests/lib_test.php
```

Creates and drops a `kanban_test` database.

Not affiliated with Anthropic.
