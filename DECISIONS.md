# Decisions

## 2026-12-13 — Only work the owner asked for starts by itself

- **Locked.** Decided by the owner.
- Going live, payroll, member data, messages in the owner's name and signing in are never automatic.
- Reason: automation may save the owner the asking, not take a decision for them.

## 2026-12-13 — Free memory decides how many Claude sessions run

- **Locked.** Decided by the owner.
- With 4 GB or more free, the next planner, builder or small job starts. With less, it waits while another one works. There is no fixed number of sessions.
- Features that change the same files still wait for each other.
- Reason: a limit of two held up work while the PC still had room.

## 2026-12-13 — The inbox runs on Sonnet 5.5 at effort high

- **Locked.** Decided by the owner.
- Reason: in a side-by-side test it nearly tied with Opus 5.5, for about half the usage.

## 2026-12-13 — The board is storage only

- **Locked.** Decided by the owner.
- The board stores cards, notes, plans and reports. Progress is read from the Claude sessions, not from the board. No card is made automatically.
- Reason: the owner asks the inbox for status and does not open the board's page.
