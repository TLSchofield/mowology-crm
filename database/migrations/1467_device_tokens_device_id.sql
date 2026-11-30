-- Migration 1467: several devices per person for push (Android Ittai app, 2026-11-29).
-- device_id : a random id the app makes once per install. One active token per user per device
--             (a rotated token replaces only that device's old one). NULL = an app that sends none
--             (iOS, the Mowology crew app): the old rule, one active token per user per platform.
-- app_id    : the app's package, so a push can be shaped for it (ca.ittai.crew gets data-only pushes
--             that the app draws itself, private on the lock screen). NULL = the older apps, unchanged.
-- Additive and nullable; the code works before and after this runs (it falls back when the columns are missing).
-- Rollback: ALTER TABLE device_tokens DROP INDEX idx_user_platform_device, DROP COLUMN app_id, DROP COLUMN device_id;

ALTER TABLE device_tokens
    ADD COLUMN device_id VARCHAR(64) NULL AFTER platform,
    ADD COLUMN app_id    VARCHAR(64) NULL AFTER device_id,
    ADD INDEX idx_user_platform_device (user_id, platform, device_id);
