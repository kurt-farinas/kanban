# Deployments

## 2026-12-14 13:11 — db92dee + 0f79c08 — 8 AM follow-ups and weekly idle-card clean-up
- By: Claude (fix-422), requested by the owner (Q90)
- Card: #422
- Code: kanban 833bd08 → db92dee (PR #6, `board.php delete`); inbox scripts 50666aa → 0f79c08 (their own repository, no remote)
- Migrations: none
- Backup: ~/.claude-pmpc/backups/422-2026-12-14 (inbox skill, daily.json)
- Data changes: 17 idle cards marked "keep" until mid-January (`kept` in the inbox's daily.json; remove the key to undo). The inbox skill has the keep/drop steps. No card changed or deleted
- Verified: today's and 12-16's 8 AM message previewed on real data without saving (follow-ups for Jerico, staff and others, no idle cards after the keeps); `status` prints as before; `delete 999999` answers "not found"

## 2026-12-14 09:57 — e6f1a0d — Leftover programs are swept; test runs wait for memory
- By: Claude (fix-417), requested by the owner
- Card: #417
- Code: bb61b41 → e6f1a0d (the inbox scripts' own repository, no remote)
- Migrations: none
- Backup: ~/.claude-pmpc/backups/417-2026-12-14 (both settings.json and both CLAUDE.md files)
- Data changes: CLAUDE_CODE_DISABLE_BG_SHELL_PRESSURE_REAP=1 in the settings of both work accounts, and new test-run rules in both CLAUDE.md files; undo by restoring the backup and reverting the merge
- Verified: both settings files read back; a test command ran through the live heavy.ps1; a dry run of the sweep on the live process list picks only left-behind programs. Not tried: a real low-memory moment
