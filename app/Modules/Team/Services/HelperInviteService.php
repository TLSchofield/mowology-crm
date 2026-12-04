<?php
declare(strict_types=1);

require_once __DIR__ . '/HelperGrants.php';
require_once __DIR__ . '/UserSeatPolicy.php';

/**
 * HelperInviteService — an owner invites a helper (partner, assistant) and chooses with toggles what they can do
 * (Tim, 2026-12-04). Same shape as AccountantInviteService: a login with users.role = 'helper', its OWN small RBAC role
 * built from the toggles (name "helper-<user id>", so every existing permission check keeps working unchanged), and a
 * set-password link through the existing reset flow (password_reset_tokens). The owner never types the helper's password.
 * Seats: UserSeatPolicy (3 in a new Ittai business; the default business is unlimited). Removing a helper frees the seat.
 * Every invite, change and removal is written to activity_log.
 *
 * SQL is kept portable (SELECT then INSERT, dates computed here) so the unit tests can run it on SQLite.
 * No namespace / no autoloader in production: require_once and `new`.
 */
class HelperInviteService
{
    public const LINK_HOURS = 72;
    public const ROLE = 'helper';

    private PDO $db;
    private bool $defaultBusiness;

    public function __construct(PDO $db, bool $isDefaultBusiness)
    {
        $this->db = $db;
        $this->defaultBusiness = $isDefaultBusiness;
    }

    /** Pure: is this a usable invite (name + email)? The problem, or null. */
    public static function invalid(string $name, string $email): ?string
    {
        if (trim($name) === '') return 'Enter their name.';
        if (mb_strlen(trim($name)) > 120) return 'That name is too long.';
        if (!filter_var(trim($email), FILTER_VALIDATE_EMAIL)) return 'Enter a valid email address.';
        return null;
    }

    /** Seats in use: active people except outside accountants. */
    public function seatsUsed(?int $exceptUserId = null): int
    {
        $marks = implode(',', array_fill(0, count(UserSeatPolicy::NO_SEAT_ROLES), '?'));
        $sql = "SELECT COUNT(*) FROM users WHERE is_active = 1 AND LOWER(role) NOT IN ($marks)" . ($exceptUserId ? ' AND id <> ?' : '');
        $st = $this->db->prepare($sql);
        $st->execute(array_merge(UserSeatPolicy::NO_SEAT_ROLES, $exceptUserId ? [$exceptUserId] : []));
        return (int)$st->fetchColumn();
    }

    /**
     * @param string[] $groups chosen toggles (HelperGrants keys)
     * @return array{user_id:int, link:string, expires_at:string, created:bool, groups:string[]}
     * @throws InvalidArgumentException with a sentence the screen can show as it is
     */
    public function invite(string $name, string $email, int $invitedBy, array $groups, string $siteUrl): array
    {
        $name = trim($name); $email = strtolower(trim($email));
        if ($why = self::invalid($name, $email)) throw new InvalidArgumentException($why);
        $g = HelperGrants::normalise($groups);
        if ($g['error'] !== null) throw new InvalidArgumentException($g['error']);
        $this->requireOwner($invitedBy);
        $this->requireHelperRole();

        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            // Two invites at the same moment must not both see a free seat: serialise them on the owner's row (MySQL; SQLite has one writer).
            if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $this->db->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE")->execute([$invitedBy]);
            $st = $this->db->prepare("SELECT id, role, is_active FROM users WHERE LOWER(email) = ? LIMIT 1");
            $st->execute([$email]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if ($u && strtolower((string)$u['role']) !== self::ROLE) {
                throw new InvalidArgumentException('That email already belongs to someone in this business. Use a different address.');
            }
            $existingId = $u ? (int)$u['id'] : null;
            $max = UserSeatPolicy::max($this->defaultBusiness);
            if (!UserSeatPolicy::canAdd($this->seatsUsed($existingId), $max)) throw new InvalidArgumentException(UserSeatPolicy::fullMessage($max));

            $created = false;
            if ($u) {
                $userId = (int)$u['id'];
                $this->db->prepare("UPDATE users SET is_active = 1, full_name = ? WHERE id = ?")->execute([$name, $userId]);
            } else {
                $parts = preg_split('/\s+/', $name, 2) ?: [$name];
                $this->db->prepare("INSERT INTO users (email, full_name, first_name, last_name, role, is_active, is_driver, receive_weather_sms, password_hash)
                                    VALUES (?, ?, ?, ?, ?, 1, 0, 0, ?)")
                    ->execute([$email, $name, $parts[0], $parts[1] ?? '', self::ROLE, password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
                $userId = (int)$this->db->lastInsertId();
                $created = true;
            }
            $this->applyGrants($userId, $g['groups']);

            $token = bin2hex(random_bytes(32));
            $expiresAt = date('Y-m-d H:i:s', time() + self::LINK_HOURS * 3600);
            $this->db->prepare("DELETE FROM password_reset_tokens WHERE user_id = ?")->execute([$userId]);
            $this->db->prepare("INSERT INTO password_reset_tokens (user_id, token, expires_at) VALUES (?, ?, ?)")
                ->execute([$userId, hash('sha256', $token), $expiresAt]);
            $this->log($invitedBy, ($created ? 'Invited helper #' : 'New set-password link for helper #') . $userId,
                'Helper login ' . $email . ' may: ' . implode(', ', $g['groups']) . '; link valid ' . self::LINK_HOURS . ' h');
            if ($own) $this->db->commit();
        } catch (Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        return ['user_id' => $userId, 'link' => rtrim($siteUrl, '/') . '/loginAuth/reset_password.php?token=' . $token,
                'expires_at' => $expiresAt, 'created' => $created, 'groups' => $g['groups']];
    }

    /** Change what an existing helper may do. @param string[] $groups */
    public function updateGrants(int $userId, array $groups, int $by): array
    {
        $this->requireOwner($by);
        $g = HelperGrants::normalise($groups);
        if ($g['error'] !== null) throw new InvalidArgumentException($g['error']);
        $st = $this->db->prepare("SELECT id FROM users WHERE id = ? AND role = ?");
        $st->execute([$userId, self::ROLE]);
        if (!$st->fetchColumn()) throw new InvalidArgumentException('That person is not a helper here.');
        $this->applyGrants($userId, $g['groups']);
        $this->log($by, 'Changed what helper #' . $userId . ' may do', implode(', ', $g['groups']));
        return $g['groups'];
    }

    /** Helpers with what each may do now. */
    public function helpers(): array
    {
        $rows = $this->db->prepare("SELECT id, full_name, email, is_active, last_login FROM users WHERE role = ? ORDER BY is_active DESC, full_name");
        $rows->execute([self::ROLE]);
        $out = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $p = $this->db->prepare("SELECT p.`key` FROM user_roles ur JOIN role_permissions rp ON rp.role_id = ur.role_id JOIN permissions p ON p.id = rp.permission_id WHERE ur.user_id = ?");
            $p->execute([(int)$r['id']]);
            $r['groups'] = HelperGrants::groupsFromPermissions($p->fetchAll(PDO::FETCH_COLUMN));
            $r['is_active'] = (int)$r['is_active'];
            $out[] = $r;
        }
        return $out;
    }

    /** Owner removes a helper: login off, unused link gone, seat freed. */
    public function revoke(int $userId, int $by): bool
    {
        $this->requireOwner($by);
        $st = $this->db->prepare("UPDATE users SET is_active = 0 WHERE id = ? AND role = ?");
        $st->execute([$userId, self::ROLE]);
        if ($st->rowCount() === 0) return false;
        $this->db->prepare("DELETE FROM password_reset_tokens WHERE user_id = ?")->execute([$userId]);
        $this->log($by, 'Removed helper #' . $userId, 'Helper login deactivated');
        return true;
    }

    /** On MySQL the login's role is an ENUM: until migration 1475 has run for this business a helper cannot be saved. Say so instead of failing. */
    private function requireHelperRole(): void
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return;
        $t = (string)$this->db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'")->fetchColumn();
        if (stripos($t, 'enum(') === 0 && stripos($t, "'helper'") === false) {
            throw new InvalidArgumentException('Helpers are not switched on for this business yet. Try again in a few minutes.');
        }
    }

    /** Only the owner: the account the claim recorded as owner (ops_settings.owner_user_id) when there is one, otherwise an active admin. */
    public function requireOwner(int $userId): void
    {
        $st = $this->db->prepare("SELECT role FROM users WHERE id = ? AND is_active = 1");
        $st->execute([$userId]);
        if (strtolower((string)$st->fetchColumn()) !== 'admin') throw new InvalidArgumentException('Only the owner can do this.');
        $recorded = 0;
        try {
            $q = $this->db->prepare("SELECT setting_value FROM ops_settings WHERE setting_key = ? LIMIT 1");   // written by the claim (SignUpService)
            $q->execute(['owner_user_id']);
            $recorded = (int)$q->fetchColumn();
        } catch (Throwable $e) { $recorded = 0; }
        if ($recorded > 0 && $recorded !== $userId) throw new InvalidArgumentException('Only the owner can do this.');
    }

    /** One small RBAC role per helper, rebuilt from the toggles; the helper carries that role only. */
    private function applyGrants(int $userId, array $groups): void
    {
        $name = 'helper-' . $userId;
        $st = $this->db->prepare("SELECT id FROM roles WHERE name = ?");
        $st->execute([$name]);
        $roleId = (int)$st->fetchColumn();
        if ($roleId > 0) {
            $other = $this->db->prepare("SELECT COUNT(*) FROM user_roles WHERE role_id = ? AND user_id <> ?");
            $other->execute([$roleId, $userId]);
            if ((int)$other->fetchColumn() > 0) throw new RuntimeException('Role ' . $name . ' is shared with another person: refusing to change it.');
        }
        if ($roleId === 0) {
            $this->db->prepare("INSERT INTO roles (name, description) VALUES (?, ?)")->execute([$name, 'Helper: chosen by the owner']);
            $roleId = (int)$this->db->lastInsertId();
        }
        $this->db->prepare("DELETE FROM role_permissions WHERE role_id = ?")->execute([$roleId]);
        foreach (HelperGrants::permissionsFor($groups) as $key) {
            $p = $this->db->prepare("SELECT id FROM permissions WHERE `key` = ?");
            $p->execute([$key]);
            $pid = (int)$p->fetchColumn();
            if ($pid > 0) $this->db->prepare("INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)")->execute([$roleId, $pid]);
        }
        $this->db->prepare("DELETE FROM user_roles WHERE user_id = ?")->execute([$userId]);
        $this->db->prepare("INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)")->execute([$userId, $roleId]);
    }

    private function log(int $by, string $action, string $details): void
    {
        if (function_exists('logActivity')) logActivity($by, null, $action, $details);
    }
}
