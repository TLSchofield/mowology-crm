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

    public function ownerAutomationMailAllowed(): bool
    {
        return $this->allowed('tenant_owner_mail_enabled');
    }

    private function allowed(string $key): bool
    {
        if ($this->defaultBusiness) return true;
        try {
            return ($this->settingReader)($key) === '1';
        } catch (Throwable $e) {
            return false;
        }
    }
}
