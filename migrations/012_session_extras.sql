-- Branch, PR and cost for the Sessions page (card #134, Phase 4).
-- Apply once: mysql -uroot kanban < migrations/012_session_extras.sql (back up first).
ALTER TABLE session_watch
    ADD COLUMN branch VARCHAR(200) NULL,
    ADD COLUMN pr_number INT NULL,
    ADD COLUMN pr_state VARCHAR(20) NULL,
    ADD COLUMN pr_url VARCHAR(300) NULL,
    ADD COLUMN pr_checked_at TIMESTAMP NULL DEFAULT NULL,
    ADD COLUMN cost_usd DECIMAL(10,4) NOT NULL DEFAULT 0,
    ADD COLUMN cost_unpriced TINYINT NOT NULL DEFAULT 0,
    ADD COLUMN cost_state MEDIUMTEXT NULL; -- JSON {file: {offset, tail_req, tail_usd}}; MEDIUMTEXT: one key per subagent file
