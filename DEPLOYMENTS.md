# Deployments

## 2026-12-22 11:30 — rule files (no commit) — Test like a user: the new rules (part 1)
- By: Claude (builder-499, checked by planner-499), requested by the owner (Q921 A)
- Card: #499
- Code: 20 files outside this repository. 14 changed: both CLAUDE.md files, `gemini-rules.md`, `qa-pass.md`, the feature-planner, quickfix and e2e-test-suite skills (both setups), the inbox skill, 3 brief templates. 6 new: `attack-opus-5-6` and `attack-opus-5-5` agents and the `tidy-check` skill (both setups). `DECISIONS.md` here
- Migrations: none
- Backup: ~/.claude-pmpc/backup-499 (the 14 files as they were; `new/` holds what went live)
- Data changes: none. Undo: the commands in `RESTORE.md` in the backup folder (tried on a copy)
- Added at 15:45 the same day (planner-499): the design options step, in both CLAUDE.md files and both feature-planner skills. Checked by reading only
- Verified: fresh Max and Verve sessions gave the right steps for a PIS, a DTR and a Verve change; in a test attack the transcripts show claude-opus-5-6 and claude-opus-5-5, and both named the fake test, the missing step and the extra; both CLAUDE.md files are smaller than before; no line tells anyone to use Fable

## 2026-12-18 15:49 — c11593c (inbox scripts) + rule files — Faster workers: start at 2 GB, copy PHP packages, Verve browser runs on the finished build
- By: Claude (planner-464), requested by the owner
- Card: #464
- Code: inbox scripts d8e726e → c11593c (their own repository, no remote); both CLAUDE.md files and the planner and small-job brief templates; `DECISIONS.md` here
- Migrations: none
- Backup: ~/.claude-pmpc/backups/464-2026-12-18 (the 6 changed files as they were)
- Data changes: none. Undo: run `undo.ps1` in the backup folder
- Verified: inbox tests PASS 306/306 on the copy before the switch; the live scripts and rules read back with the new number; status runs with no errors before and after; the package copier filled a real project folder in 29 seconds (installing took 6 to 26 minutes). Not seen yet: a real builder starting between 2 and 4 GB

## 2026-12-17 14:13 — 88c9509 + inbox scripts (files) — Gemini jobs by one command, in status, with rules (part 1)
- By: Claude (planner-448), requested by the owner (Q321)
- Card: #448
- Code: kanban b1a408d → 88c9509 (PR #8, `DECISIONS.md` only); 13 files copied from staging `staged-448` (6 new: `bin\gemini.ps1`, `bin\tests\gemini.tests.ps1`, 3 `briefs\gemini-*-template.md`, `~\.claude\gemini-rules.md`; 7 changed: `bin\inbox-status.ps1`, `bin\tests\inbox-watch.tests.ps1`, `briefs\planner-brief-template.md`, both CLAUDE.md files, the inbox and feature-planner skills). Not committed in the inbox scripts' own repository: it already held another session's uncommitted change to `inbox-status.ps1`
- Migrations: none
- Backup: ~/.claude-pmpc/bin/backup-2026-12-17-448/golive-1413 (the 7 changed files, as they were just before the copy)
- Data changes: none. Undo: copy the 7 backup files back to their places and delete the 6 new files
- Verified: live `gemini.tests.ps1` PASS 44/44; staged inbox-watch tests PASS 292/292 (same count as live); status runs with no errors before and after, shows "#448: Gemini writing code" while a job runs and "Gemini: 24% of its week left"; the inbox watcher still runs; smoke job `448-smoke` (gemini-4-neon-high) wrote ok.txt "OK", a reply in the same conversation added "DONE"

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
