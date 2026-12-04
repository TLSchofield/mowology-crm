-- 1475: users.role gains 'helper' (Tim, 2026-12-04: owners invite up to 2 helpers and choose with toggles what they may do).
-- Same pattern as 1355 (accountant): keep every existing value and the default, add one. MySQL 5.7 compatible (no JSON, no
-- generated columns, no ADD COLUMN IF NOT EXISTS); safe to run twice. Applies itself to every business (SchemaUpdater, 1445+).
SET @t = (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role');
SET @sql = IF(@t IS NULL OR @t NOT LIKE 'enum(%' OR @t LIKE '%''helper''%', 'SELECT 1',
  CONCAT('ALTER TABLE users MODIFY COLUMN role ', REPLACE(@t, ')', ',''helper'')'), ' DEFAULT ''user'''));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
