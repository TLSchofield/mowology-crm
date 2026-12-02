<?php
declare(strict_types=1);

/**
 * TenantMailPolicy — explicit opt-ins for tenant SMS and owner automation email.
 *
 * The original business is always allowed and never depends on ops_settings. Tenant
 * businesses fail closed when the setting is absent or cannot be read.
 */
final class TenantMailPolicy
{
    private bool $defaultBusiness;
    /** @var Closure(string): mixed */
    private Closure $settingReader;

    public function __construct(bool $defaultBusiness, callable $settingReader)
    {
        $this->defaultBusiness = $defaultBusiness;
        $this->settingReader = Closure::fromCallable($settingReader);
    }

    public static function forCurrentBusiness(PDO $db): self
    {
        return new self(Tenant::isDefault(), static function (string $key) use ($db) {
            $stmt = $db->prepare('SELECT setting_value FROM ops_settings WHERE setting_key = ? LIMIT 1');
            $stmt->execute([$key]);
            return $stmt->fetchColumn();
        });
    }

    public function smsAllowed(): bool
    {
        return $this->allowed('tenant_sms_enabled');
    }

    /** Automatic email to a business owner: OFF for every business, the original one included, until ops_settings tenant_owner_mail_enabled = '1' (Tim, 2026-12-02: push is the way to reach an owner). */
    public function ownerAutomationMailAllowed(): bool
    {
        return $this->allowed('tenant_owner_mail_enabled', false);
    }

    /**
     * The daily brief email is OFF for every business, the original one included, until its owner switches it on
     * (ops_settings owner_daily_brief_email = '1'). Tim, 2026-12-02: a 17-line digest in the inbox is the opposite of a quiet
     * app; the brief stays on the dashboard. Urgent alerts and the other owner mail follow ownerAutomationMailAllowed().
     */
    public function dailyBriefEmailEnabled(): bool
    {
        try {
            return ($this->settingReader)('owner_daily_brief_email') === '1';
        } catch (Throwable $e) {
            return false;
        }
    }

    private function allowed(string $key, bool $defaultBusinessAlways = true): bool
    {
        if ($this->defaultBusiness && $defaultBusinessAlways) return true;
        try {
            return ($this->settingReader)($key) === '1';
        } catch (Throwable $e) {
            return false;
        }
    }
}
