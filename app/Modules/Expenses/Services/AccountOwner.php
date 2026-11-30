<?php
declare(strict_types=1);

class AccountOwner
{
    public static function pick(int $settingUserId, bool $settingUserIsActive, array $activeAdminIds): int
    {
        if ($settingUserId > 0 && $settingUserIsActive) {
            return $settingUserId;
        }
        if (count($activeAdminIds) === 1) {
            return (int)$activeAdminIds[0];
        }
        return 0;
    }

    public static function userId(PDO $db): int
    {
        $settingUserId = 0;
        try {
            $setting = $db->prepare("SELECT setting_value FROM ops_settings WHERE setting_key = ? LIMIT 1");
            $setting->execute(['owner_user_id']);
            $settingUserId = (int)$setting->fetchColumn();
        } catch (PDOException $e) {
            $settingUserId = 0;
        }

        $settingUserIsActive = false;
        if ($settingUserId > 0) {
            $active = $db->prepare("SELECT id FROM users WHERE id = ? AND is_active = 1");
            $active->execute([$settingUserId]);
            $settingUserIsActive = $active->fetchColumn() !== false;
        }

        $admins = $db->prepare("SELECT id FROM users WHERE role = 'admin' AND is_active = 1");
        $admins->execute();
        $activeAdminIds = $admins->fetchAll(PDO::FETCH_COLUMN);

        return self::pick($settingUserId, $settingUserIsActive, $activeAdminIds);
    }

    public static function firstName(PDO $db, int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }
        $stmt = $db->prepare("SELECT full_name FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $fullName = trim((string)$stmt->fetchColumn());
        if ($fullName === '') {
            return null;
        }
        $parts = preg_split('/\s+/', $fullName);
        return $parts && $parts[0] !== '' ? $parts[0] : null;
    }
}
