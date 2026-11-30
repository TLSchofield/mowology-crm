<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/app/Core/Auth/TokenRevocation.php';

final class TokenRevocationTest extends TestCase
{
    private PDO $db;
    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE jwt_revoked_tokens (token_hash TEXT PRIMARY KEY, user_id INT, expires_at INT, revoked_at TEXT)');
    }

    public function testRevokedTokenIsRefusedAndOthersAreNot(): void
    {
        $this->assertFalse(TokenRevocation::isRevoked($this->db, 'tokA'));
        $this->assertTrue(TokenRevocation::revoke($this->db, 'tokA', 7, 5000, 1000));
        $this->assertTrue(TokenRevocation::isRevoked($this->db, 'tokA'));
        $this->assertFalse(TokenRevocation::isRevoked($this->db, 'tokB'), 'the same person\'s other sign-in stays valid');
    }

    public function testRevokingTwiceIsFine(): void
    {
        $this->assertTrue(TokenRevocation::revoke($this->db, 'tokA', 7, 5000, 1000));
        $this->assertTrue(TokenRevocation::revoke($this->db, 'tokA', 7, 5000, 1001));
    }

    public function testStoresOnlyAHash(): void
    {
        TokenRevocation::revoke($this->db, 'secret.token.value', 7, 5000, 1000);
        $rows = $this->db->query('SELECT token_hash FROM jwt_revoked_tokens')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([hash('sha256', 'secret.token.value')], $rows);
    }

    public function testExpiredRowsArePurgedOnNextRevoke(): void
    {
        TokenRevocation::revoke($this->db, 'old', 7, 900, 100);
        TokenRevocation::revoke($this->db, 'new', 7, 5000, 1000);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM jwt_revoked_tokens')->fetchColumn());
    }

    public function testMissingTableFailsOpenOnReadAndReportsFailureOnWrite(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->assertFalse(TokenRevocation::isRevoked($db, 'tok'));
        $this->assertFalse(TokenRevocation::revoke($db, 'tok', 1, 5000, 1000));
    }

    public function testMissingTableFailsOpenOnPurpose(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->assertFalse(TokenRevocation::isRevoked($db, 'anything'), 'rollout: no table = nothing revoked, by design');
    }

    public function testOtherDatabaseFaultsAreThrownNotHidden(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('CREATE TABLE jwt_revoked_tokens (other TEXT)');   // table exists but is wrong: a real fault
        $this->expectException(PDOException::class);
        TokenRevocation::isRevoked($db, 'tok');
    }

    public function testNoPhp8OnlyFunctionsInTheAuthFiles(): void
    {
        foreach (['app/Core/Auth/JwtAuth.php', 'app/Core/Auth/TokenRevocation.php', 'public/api/auth/logout.php'] as $f) {
            $src = (string)file_get_contents(dirname(__DIR__, 3) . '/' . $f);
            $this->assertDoesNotMatchRegularExpression('/\bstr_(starts_with|ends_with|contains)\s*\(/', preg_replace('#//[^\n]*#', '', $src), $f);
        }
    }

    public function testJwtRevokedCheckThrowsWithoutADatabaseFunction(): void
    {
        if (function_exists('getDB')) $this->markTestSkipped('getDB exists in this process');
        require_once dirname(__DIR__, 3) . '/app/Core/Auth/JwtAuth.php';
        $this->expectException(RuntimeException::class);
        jwtTokenRevoked('tok');
    }
}
