# Decisions

## 2026-12-22 — New or redesigned pages: the owner picks from 2 or 3 options with real references

- **Locked.** Decided by the owner (card #499).
- Before the plan goes to him for approval, a clickable page shows 2 or 3 options side by side, each with real reference screens and links. He picks one.
- Reason: "there are times that i need a visual when coming up with ideas like ui design, i need to see it. i need references."

## 2026-12-22 — Every change people can see in PIS, Store, Verve and DTR is clicked through first

- **Locked.** Decided by the owner (card #499, Q918 B; DTR added the same day: "nah add dtr too why not").
- Before the merge question, Claude clicks through the change like a real user, on a practice copy with made-up data. The owner sees the pictures before saying yes.
- It starts for each app when its click-through guide (`verify-<app>`) is on the app's default branch. Until then, only bigger features are clicked through there, as before.
- **Delegated:** a fresh helper does the clicking, never the session that wrote the change.
- Reason: tests can pass while the screen is wrong. How it works: `C:\Users\Kurtong\.claude\qa-pass.md`.

## 2026-12-22 — Opus 5.6 replaces Fable everywhere

- **Locked.** Decided by the owner (card #499, Q915).
- No session uses Fable, for any job. Opus 5.6 does what Fable did.
- **Delegated:** Opus 5.6 and Opus 5.5 together try to break a change. Opus 5.5 gives the second opinion when the one asking runs on Opus 5.6.
- Reason: Opus 5.6 costs half as much as Fable. This replaces the Fable audit of 2026-12-04.

## 2026-12-22 — The tidy check runs only when the owner asks

- **Locked.** Decided by the owner (card #499, Q920 A).
- It shows at most 5 ideas for simpler code, changes nothing until the owner picks, and starts with PIS.
- Reason: the owner decides when time goes to tidying instead of new work.

## 2026-12-18 — New Claude sessions start at 2 GB free memory, not 4 GB

- **Locked.** Decided by the owner (card #464). Replaces the 4 GB number of 2026-12-13; the rest of that decision stays.
- With 2 GB or more free, the next planner, builder or small job starts, also beside a busy one. With less, it waits while another one works.
- Reason: fast workers matter more than a smooth PC. On 2026-12-17, 8 builders waited about 218 minutes in total while more than 2 GB was free.

## 2026-12-17 — The planner picks Gemini or Claude for each card; Gemini never sees real member or payroll data

- **Locked.** Decided by the owner (card #448, Q2 and Q281).
- The planner decides for each card whether Gemini builds it, and says why in one line in the plan's Handoff. "Gemini builds #N" from the owner settles it.
- Gemini may change code in any project, payroll code included, but never sees real member or payroll data: no passwords or settings files, databases, exports, private folders, Google Sheets or screenshots with real names. It works only in a worktree or its job folder. Claude runs every test and reviews every Gemini change.
- Reason: Gemini has its own usage limit and builds pages and small features well, while member and payroll data stays out of it. Rules page: `C:\Users\Kurtong\.claude\gemini-rules.md`.

## 2026-12-14 — Low memory delays test runs, it does not stop them

- **Locked.** Decided by the owner.
- Claude Code no longer stops background runs when memory is low. A test run waits for 2 GB free before it starts, and a stopped run is started again without asking.
- A project's local database is stopped after a card goes live, when nothing else is using it.
- Reason: stopped runs came back to the owner as questions.

## 2026-12-13 — Only work the owner asked for starts by itself

- **Locked.** Decided by the owner.
- Going live, payroll, member data, messages in the owner's name and signing in are never automatic.
- Reason: automation may save the owner the asking, not take a decision for them.

## 2026-12-13 — Free memory decides how many Claude sessions run

- **Locked.** Decided by the owner.
- (The number is 2 GB since 2026-12-18, card #464.) With 4 GB or more free, the next planner, builder or small job starts. With less, it waits while another one works. There is no fixed number of sessions.
- Features that change the same files still wait for each other.
- Reason: a limit of two held up work while the PC still had room.

## 2026-12-13 — The inbox runs on Sonnet 5.5 at effort high

- **Locked.** Decided by the owner.
- Reason: in a side-by-side test it nearly tied with Opus 5.5, for about half the usage.

## 2026-12-13 — The board is storage only

- **Locked.** Decided by the owner.
- The board stores cards, notes, plans and reports. Progress is read from the Claude sessions, not from the board. No card is made automatically.
- Reason: the owner asks the inbox for status and does not open the board's page.
