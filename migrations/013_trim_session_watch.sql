-- The Sessions page is gone; only the board's needs-you count reads session_watch now (card #134).
-- Apply once: mysql -uroot kanban < migrations/013_trim_session_watch.sql (back up first).
DROP TABLE session_turns;
ALTER TABLE session_watch
    DROP COLUMN chat_id,
    DROP COLUMN turn_started_at,
    DROP COLUMN last_message,
    DROP COLUMN branch,
    DROP COLUMN pr_number,
    DROP COLUMN pr_state,
    DROP COLUMN pr_url,
    DROP COLUMN pr_checked_at,
    DROP COLUMN cost_usd,
    DROP COLUMN cost_unpriced,
    DROP COLUMN cost_state;
