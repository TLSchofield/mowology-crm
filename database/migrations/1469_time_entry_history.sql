-- Migration 1469: Keep an audit history of changes to employee time entries.

CREATE TABLE IF NOT EXISTS time_entry_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    entry_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    changed_by INT UNSIGNED NOT NULL DEFAULT 0,
    changed_at DATETIME NOT NULL,
    source VARCHAR(30) NOT NULL,
    old_clock_in DATETIME NULL,
    old_clock_out DATETIME NULL,
    old_total_minutes INT NULL,
    old_status VARCHAR(20) NULL,
    new_clock_in DATETIME NULL,
    new_clock_out DATETIME NULL,
    new_total_minutes INT NULL,
    new_status VARCHAR(20) NULL,
    reason VARCHAR(255) NOT NULL DEFAULT '',
    PRIMARY KEY (id),
    KEY (entry_id),
    KEY (user_id, changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
