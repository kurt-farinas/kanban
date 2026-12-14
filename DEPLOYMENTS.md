# Deployments

## 2026-12-14 09:57 — e6f1a0d — Leftover programs are swept; test runs wait for memory
- By: Claude (fix-417), requested by the owner
- Card: #417
- Code: bb61b41 → e6f1a0d (the inbox scripts' own repository, no remote)
- Migrations: none
- Backup: ~/.claude-pmpc/backups/417-2026-12-14 (both settings.json and both CLAUDE.md files)
- Data changes: CLAUDE_CODE_DISABLE_BG_SHELL_PRESSURE_REAP=1 in the settings of both work accounts, and new test-run rules in both CLAUDE.md files; undo by restoring the backup and reverting the merge
- Verified: both settings files read back; a test command ran through the live heavy.ps1; a dry run of the sweep on the live process list picks only left-behind programs. Not tried: a real low-memory moment
