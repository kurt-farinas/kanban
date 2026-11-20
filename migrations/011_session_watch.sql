-- Session state for the Sessions page (card #134).
-- Apply once: mysql -uroot kanban < migrations/011_session_watch.sql (back up first).
-- One row per Claude session for the Sessions page: its state, last message and desktop chat id (dropped after a day unseen).
CREATE TABLE session_watch (
    session_id VARCHAR(100) PRIMARY KEY,
    chat_id VARCHAR(80) NULL,            -- desktop chat id local_…, NULL for terminal sessions
    cwd VARCHAR(500) NULL,
    state ENUM('working','needs_you','finished') NOT NULL DEFAULT 'working',
    state_since TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    needs_reason VARCHAR(200) NULL,      -- permission prompt text or 'The turn ended on an error'
    turn_started_at TIMESTAMP NULL DEFAULT NULL,
    seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_message MEDIUMTEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The last 10 ended turns per watched session.
CREATE TABLE session_turns (
    id INT AUTO_INCREMENT PRIMARY KEY,
    session_id VARCHAR(100) NOT NULL,
    started_at TIMESTAMP NULL DEFAULT NULL,
    ended_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    message MEDIUMTEXT NULL,
    INDEX (session_id, id),
    FOREIGN KEY (session_id) REFERENCES session_watch(session_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
