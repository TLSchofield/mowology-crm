-- Migration 1471: snap_cases — numbers about each receipt-camera snap (2026-12-02)
-- Purpose: the snap recorder (docs/plans/snap-recorder-plan.md). The app runs the auto-shoot gate silently next to the
-- shutter and sends what the gate WOULD have done, what the person did, and how the reader's result was accepted.
-- NUMBERS AND SMALL ENUMS ONLY: no picture, no text, no vendor, amount, name or address. Every column is a number, a
-- yes/no flag, a short fixed word (enum) or a version label (letters, digits . _ + -). That is why the rows may be
-- compared across businesses. One table per business database; rows are deleted after 180 days (cron snap_cases_retention).
-- MySQL 5.7, utf8mb4_general_ci. Safe to run twice. Applied by SchemaUpdater (number >= 1445).
CREATE TABLE IF NOT EXISTS snap_cases (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  record_id VARCHAR(40) NOT NULL COMMENT 'uuid made by the app; makes a resend harmless',
  business VARCHAR(64) NOT NULL DEFAULT '',
  user_id INT NOT NULL DEFAULT 0,
  app_build VARCHAR(24) NOT NULL DEFAULT '',
  platform VARCHAR(12) NOT NULL COMMENT 'android | ios',
  device_class VARCHAR(12) NOT NULL DEFAULT 'unknown' COMMENT 'phone | tablet | unknown',
  camera_w SMALLINT UNSIGNED NULL,
  camera_h SMALLINT UNSIGNED NULL,
  analysis_fps DECIMAL(4,1) NULL,
  find_ms_median INT UNSIGNED NULL,
  analysis_ms_median INT UNSIGNED NULL,
  first_outline_to_shot_ms INT UNSIGNED NULL,
  longest_no_outline_ms INT UNSIGNED NULL,
  blk_outline SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  blk_big_edge SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  blk_big_bar SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  blk_small SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  blk_move SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  blk_wait SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  blk_rearm SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  blk_full SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  shot_kind VARCHAR(16) NOT NULL COMMENT 'auto | shutter | take_anyway | shadow_would',
  gate_would_shoot_ms INT UNSIGNED NULL COMMENT 'when the silent gate would have shot, NULL = never',
  shutter_ms INT UNSIGNED NULL COMMENT 'press to saved, NULL = no press',
  would_have_been_earlier_ms INT NULL COMMENT 'shutter minus gate; negative = the person was first',
  false_fire TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'gate fired and no shutter within 3 s',
  outline_area DECIMAL(4,3) NULL COMMENT 'share of the picture the outline covered at the press, 0 to 1',
  outline_whole TINYINT(1) NULL,
  outline_touch TINYINT(1) NULL COMMENT 'outline touched an edge or the shutter bar',
  hint_shown VARCHAR(16) NOT NULL DEFAULT 'none' COMMENT 'none | move_closer | fit_whole | dark_surface | snapped',
  snapped_within_5s TINYINT(1) NULL,
  outcome VARCHAR(12) NOT NULL DEFAULT 'unknown' COMMENT 'kept | deleted | retaken_10s | filed | unknown',
  rd_total VARCHAR(14) NULL COMMENT 'read_accepted | edited | empty | added',
  rd_date VARCHAR(14) NULL,
  rd_vendor VARCHAR(14) NULL,
  rd_tax VARCHAR(14) NULL,
  rd_line_count VARCHAR(14) NULL,
  reader_engine VARCHAR(40) NOT NULL DEFAULT '',
  reader_version VARCHAR(40) NOT NULL DEFAULT '',
  read_ms INT UNSIGNED NULL,
  light_class VARCHAR(12) NOT NULL DEFAULT 'unknown' COMMENT 'dim | normal | bright | unknown',
  surface_class VARCHAR(12) NOT NULL DEFAULT 'unknown' COMMENT 'dark | light | mid | busy | unknown',
  torch VARCHAR(3) NULL COMMENT 'on | off',
  torch_by VARCHAR(8) NULL COMMENT 'default | person',
  device_model VARCHAR(24) NOT NULL DEFAULT '' COMMENT 'model label such as SM-X110: letters, digits . _ - only, a fixed label',
  press_found TINYINT(1) NULL COMMENT 'an outline was found at the shutter press',
  press_big TINYINT(1) NULL,
  since_prev_ms INT UNSIGNED NULL COMMENT 'time since the previous snap on this phone',
  recorder_overhead_ms INT UNSIGNED NULL COMMENT 'time the recorder itself cost, separate from shutter_ms',
  occurred_at DATETIME NOT NULL COMMENT 'phone clock, UTC',
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_snap_case_record (record_id),
  KEY idx_snap_cases_user_received (user_id, received_at),
  KEY idx_snap_cases_received (received_at),
  KEY idx_snap_cases_surface (surface_class, light_class)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Counts update items per user per hour (a number per user and hour, nothing else); rows older than 2 days are deleted by the retention cron.
CREATE TABLE IF NOT EXISTS snap_case_update_log (
  user_id INT NOT NULL,
  hour_start DATETIME NOT NULL,
  n INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, hour_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
