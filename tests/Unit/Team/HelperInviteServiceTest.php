<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

final class HelperInviteServiceTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT, full_name TEXT, first_name TEXT, last_name TEXT, role TEXT, is_active INTEGER, is_driver INTEGER, receive_weather_sms INTEGER, password_hash TEXT, last_login TEXT)");
        $this->db->exec("CREATE TABLE roles (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT UNIQUE, description TEXT)");
        $this->db->exec("CREATE TABLE permissions (id INTEGER PRIMARY KEY AUTOINCREMENT, `key` TEXT UNIQUE)");
        $this->db->exec("CREATE TABLE role_permissions (role_id INTEGER, permission_id INTEGER)");
        $this->db->exec("CREATE TABLE user_roles (user_id INTEGER, role_id INTEGER)");
        $this->db->exec("CREATE TABLE password_reset_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, token TEXT, expires_at TEXT)");
        $keys = HelperGrants::NEVER;
        foreach (HelperGrants::GROUPS as $g) $keys = array_merge($keys, $g[2]);
        $keys = array_unique($keys);
        foreach ($keys as $k) $this->db->prepare("INSERT INTO permissions (`key`) VALUES (?)")->execute([$k]);
        $this->db->exec("INSERT INTO users (email, full_name, role, is_active) VALUES ('owner@x.test', 'Sam Owner', 'admin', 1)");
    }

    private function svc(bool $default = false): HelperInviteService { return new HelperInviteService($this->db, $default); }
    private function permsOf(int $userId): array
    {
        $st = $this->db->prepare("SELECT p.`key` FROM user_roles ur JOIN role_permissions rp ON rp.role_id = ur.role_id JOIN permissions p ON p.id = rp.permission_id WHERE ur.user_id = ? ORDER BY 1");
        $st->execute([$userId]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testInviteMakesALoginWithOnlyTheChosenPermissions(): void
    {
        $r = $this->svc()->invite('Sara Lee', 'Sara@X.test', 1, ['schedule', 'books'], 'https://a.ittai.ca');
        $this->assertTrue($r['created']);
        $perms = $this->permsOf($r['user_id']);
        $this->assertContains('schedule.view', $perms);
        $this->assertContains('ledger.view', $perms);
        $this->assertNotContains('clients.view', $perms);
        $this->assertNotContains('users.manage', $perms);
        $this->assertNotContains('ledger.post', $perms);
        $role = $this->db->query("SELECT role, is_active FROM users WHERE id = " . $r['user_id'])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('helper', $role['role']);
        $this->assertSame(1, (int)$role['is_active']);
    }
    public function testTheLinkIsStoredOnlyAsAHashAndExpires(): void
    {
        $r = $this->svc()->invite('Sara Lee', 'sara@x.test', 1, ['clients'], 'https://a.ittai.ca/');
        $this->assertMatchesRegularExpression('#^https://a\.ittai\.ca/loginAuth/reset_password\.php\?token=[0-9a-f]{64}$#', $r['link']);
        $token = substr($r['link'], strrpos($r['link'], '=') + 1);
        $row = $this->db->query("SELECT token, expires_at FROM password_reset_tokens WHERE user_id = " . $r['user_id'])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(hash('sha256', $token), $row['token']);
        $this->assertNotSame($token, $row['token']);
        $this->assertGreaterThan(time() + 71 * 3600, strtotime($row['expires_at']));
    }
    public function testANewBusinessHasThreeSeatsAndTheFourthIsRefused(): void
    {
        $s = $this->svc();
        $s->invite('A One', 'a@x.test', 1, ['schedule'], 'https://a.ittai.ca');
        $s->invite('B Two', 'b@x.test', 1, ['schedule'], 'https://a.ittai.ca');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('All 3 places are in use');
        $s->invite('C Three', 'c@x.test', 1, ['schedule'], 'https://a.ittai.ca');
    }
    public function testTheDefaultBusinessIsUnlimitedAndAnAccountantTakesNoSeat(): void
    {
        $this->db->exec("INSERT INTO users (email, full_name, role, is_active) VALUES ('acc@x.test', 'Acc', 'accountant', 1)");
        $s = $this->svc(true);
        foreach (['a', 'b', 'c', 'd'] as $n) $s->invite("$n Person", "$n@x.test", 1, ['schedule'], 'https://a.ittai.ca');
        $this->assertSame(5, $this->svc()->seatsUsed());      // owner + 4 helpers (accountant not counted)
        $t = $this->svc();
        $this->db->exec("UPDATE users SET is_active = 0 WHERE role = 'helper'");
        $t->invite('A One', 'a2@x.test', 1, ['schedule'], 'https://a.ittai.ca');   // seats: owner + 1: allowed
        $this->assertSame(2, $t->seatsUsed());
    }
    public function testRemovingAHelperFreesTheSeat(): void
    {
        $s = $this->svc();
        $a = $s->invite('A One', 'a@x.test', 1, ['schedule'], 'https://a.ittai.ca');
        $s->invite('B Two', 'b@x.test', 1, ['schedule'], 'https://a.ittai.ca');
        $this->assertTrue($s->revoke($a['user_id'], 1));
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM password_reset_tokens WHERE user_id = " . $a['user_id'])->fetchColumn());
        $s->invite('C Three', 'c@x.test', 1, ['schedule'], 'https://a.ittai.ca');
        $this->assertSame(3, $s->seatsUsed());
    }
    public function testOnlyTheOwnerCanInviteChangeOrRemove(): void
    {
        $this->db->exec("INSERT INTO users (email, full_name, role, is_active) VALUES ('m@x.test', 'Manager', 'manager', 1)");
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only the owner');
        $this->svc()->invite('A One', 'a@x.test', 2, ['schedule'], 'https://a.ittai.ca');
    }
    public function testAnEmailAlreadyUsedByAnotherKindOfUserIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('already belongs');
        $this->svc()->invite('Sam Again', 'owner@x.test', 1, ['schedule'], 'https://a.ittai.ca');
    }
    public function testInvitingTheSameHelperAgainReusesThemAndReplacesTheToggles(): void
    {
        $s = $this->svc();
        $a = $s->invite('Sara Lee', 'sara@x.test', 1, ['schedule'], 'https://a.ittai.ca');
        $b = $s->invite('Sara Lee', 'sara@x.test', 1, ['books'], 'https://a.ittai.ca');
        $this->assertSame($a['user_id'], $b['user_id']);
        $this->assertFalse($b['created']);
        $this->assertSame(['ledger.propose', 'ledger.view'], $this->permsOf($b['user_id']));
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM password_reset_tokens WHERE user_id = " . $a['user_id'])->fetchColumn());
    }
    public function testChangingTheTogglesAndListingThemBack(): void
    {
        $s = $this->svc();
        $a = $s->invite('Sara Lee', 'sara@x.test', 1, ['schedule'], 'https://a.ittai.ca');
        $s->updateGrants($a['user_id'], ['clients', 'books'], 1);
        $list = $s->helpers();
        $this->assertCount(1, $list);
        $this->assertSame(['clients', 'books'], $list[0]['groups']);
        $this->expectException(InvalidArgumentException::class);
        $s->updateGrants($a['user_id'], ['users_manage'], 1);
    }
    public function testBadInputIsRefusedBeforeAnythingIsWritten(): void
    {
        foreach ([['', 'a@x.test', ['schedule']], ['A', 'not-an-email', ['schedule']], ['A', 'a@x.test', []], ['A', 'a@x.test', ['nope']]] as [$n, $e, $g]) {
            try { $this->svc()->invite($n, $e, 1, $g, 'https://a.ittai.ca'); $this->fail("accepted $n/$e"); } catch (InvalidArgumentException $ex) { $this->assertNotSame('', $ex->getMessage()); }
        }
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM users")->fetchColumn());
    }

    public function testTheEndpointIsOwnerOnlyAndNeverLogsTheLink(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 3) . '/public/api/team/helpers.php');
        $this->assertStringContainsString('requireJwt()', $src);
        $this->assertStringContainsString("'Only the owner can do this.'", $src);
        $this->assertDoesNotMatchRegularExpression('/error_log\([^;]*\$r\[.link.\]/', $src);
        $this->assertDoesNotMatchRegularExpression('/error_log\([^;]*\$in\[.email.\]/', $src);
    }

    public function testWhenTheClaimRecordedAnOwnerOnlyThatPersonIsTheOwner(): void
    {
        $this->db->exec("CREATE TABLE ops_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)");
        $this->db->exec("INSERT INTO ops_settings (setting_key, setting_value) VALUES ('owner_user_id', '1')");
        $this->db->exec("INSERT INTO users (email, full_name, role, is_active) VALUES ('admin2@x.test', 'Second Admin', 'admin', 1)");
        $this->svc()->invite('A One', 'a@x.test', 1, ['schedule'], 'https://a.ittai.ca');          // the recorded owner: fine
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only the owner');
        $this->svc()->invite('B Two', 'b@x.test', 2, ['schedule'], 'https://a.ittai.ca');          // another admin: refused
    }
    public function testTheHelperListIsOwnerOnly(): void
    {
        $this->db->exec("INSERT INTO users (email, full_name, role, is_active) VALUES ('m@x.test', 'Manager', 'manager', 1)");
        $this->expectException(InvalidArgumentException::class);
        $this->svc()->requireOwner(2);
    }
    public function testARoleSharedWithSomeoneElseIsNeverRewritten(): void
    {
        $a = $this->svc()->invite('A One', 'a@x.test', 1, ['schedule'], 'https://a.ittai.ca');
        $this->db->exec("INSERT INTO users (email, full_name, role, is_active) VALUES ('z@x.test', 'Z', 'helper', 1)");
        $z = (int)$this->db->lastInsertId();
        $roleId = (int)$this->db->query("SELECT id FROM roles WHERE name = 'helper-" . $a['user_id'] . "'")->fetchColumn();
        $this->db->exec("INSERT INTO user_roles (user_id, role_id) VALUES ($z, $roleId)");
        $this->expectException(RuntimeException::class);
        $this->svc()->updateGrants($a['user_id'], ['books'], 1);
    }

    public function testThePagePostsThenRedirectsSoARefreshCannotInviteTwice(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 3) . '/public/crm/helpers_appstack.php');
        $this->assertStringContainsString("header('Location: /crm/helpers_appstack.php')", $src);
        $this->assertStringContainsString("\$_SESSION['helpers_flash']", $src);
        $this->assertStringContainsString('verifyCSRFToken', $src);
        $this->assertStringContainsString('requirePermission(\'users.manage\')', $src);
        $this->assertGreaterThan(strpos($src, "header('Location"), strpos($src, '$csrfToken = generateCSRFToken();'));
    }
}

