<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class TrackingConsentWithdrawTest extends TestCase
{
    private const USER_ID = 9;
    private PDO $db;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite not available');
        }
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->sqliteCreateFunction('NOW', static fn (): string => '2026-11-30 12:00:00', 0);
        $this->db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, is_active INT, location_tracking_enabled INT)");
        $this->db->exec("CREATE TABLE tracking_consents (
            id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, disclosure_version TEXT,
            consented_at TEXT, withdrawn_at TEXT, platform TEXT, device_id TEXT,
            app_version TEXT, ip_address TEXT
        )");
        $this->db->exec("INSERT INTO users (id, is_active, location_tracking_enabled) VALUES (9, 1, 1)");
    }

    public function test_is_withdrawn_pure_cases_and_is_current_is_unchanged(): void
    {
        $current = ['disclosure_version' => TrackingConsentService::DISCLOSURE_VERSION, 'withdrawn_at' => null];
        $withdrawn = ['disclosure_version' => TrackingConsentService::DISCLOSURE_VERSION, 'withdrawn_at' => '2026-11-30 12:00:00'];
        $this->assertFalse(TrackingConsentService::isWithdrawn(null));
        $this->assertFalse(TrackingConsentService::isWithdrawn($current));
        $this->assertTrue(TrackingConsentService::isWithdrawn($withdrawn));
        $this->assertTrue(TrackingConsentService::isCurrent($current));
        $this->assertFalse(TrackingConsentService::isCurrent($withdrawn));
    }

    public function test_policy_distinguishes_withdrawal_from_required_consent(): void
    {
        $this->assertSame('consent_withdrawn', TrackingIngestService::policy(true, true, false, true, null, false, true)['reason']);
        $this->assertSame('consent_required', TrackingIngestService::policy(true, true, false, true, null)['reason']);
        $this->assertNull(TrackingIngestService::policy(true, true, true, true, null)['reason']);
    }

    public function test_consent_and_tracking_state_follow_latest_row(): void
    {
        $ingest = new TrackingIngestService($this->db);
        $consent = new TrackingConsentService($this->db);

        $this->assertTrue($ingest->consentOk(self::USER_ID), 'never consented remains allowed while enforcement is off');
        $consent->record(self::USER_ID, TrackingConsentService::DISCLOSURE_VERSION);
        $this->assertTrue($ingest->consentOk(self::USER_ID));
        $this->assertTrue($ingest->trackingOnFor(self::USER_ID));

        $this->assertTrue($consent->withdraw(self::USER_ID));
        $this->assertFalse($consent->withdraw(self::USER_ID), 'withdrawal is idempotent');
        $this->assertFalse($ingest->consentOk(self::USER_ID), 'withdrawal wins while enforcement is off');
        $this->assertFalse($ingest->trackingOnFor(self::USER_ID));
        $this->assertFalse($consent->hasCurrentConsent(self::USER_ID), 'the enforced-consent check also rejects a withdrawal');

        $consent->record(self::USER_ID, TrackingConsentService::DISCLOSURE_VERSION);
        $this->assertTrue($ingest->consentOk(self::USER_ID), 'a newer agreement supersedes withdrawal');
        $this->assertTrue($ingest->trackingOnFor(self::USER_ID));

        $this->db->exec("UPDATE users SET location_tracking_enabled = 0 WHERE id = 9");
        $this->assertFalse($ingest->trackingOnFor(self::USER_ID));
        $this->db->exec("UPDATE users SET location_tracking_enabled = 1, is_active = 0 WHERE id = 9");
        $this->assertFalse($ingest->trackingOnFor(self::USER_ID));
    }
}
