<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/app/Core/Tenant.php';
require_once dirname(__DIR__, 3) . '/app/Core/DriverPortalGate.php';

/** The Driver Portal exists for the original business only (Tim, 2026-11-28). */
class DriverPortalGateTest extends TestCase
{
    protected function tearDown(): void
    {
        Tenant::forTests(null);
    }

    public function test_available_for_original_business_only(): void
    {
        Tenant::forTests(['key' => Tenant::DEFAULT]);
        $this->assertTrue(Tenant::hasDriverPortal());
        Tenant::forTests(['key' => 'greenleaf']);
        $this->assertFalse(Tenant::hasDriverPortal());
        $this->assertTrue(Tenant::hasDriverPortal(true));
        $this->assertFalse(Tenant::hasDriverPortal(false));
    }

    public function test_every_driver_portal_entry_point_uses_the_gate(): void
    {
        $root = dirname(__DIR__, 3);
        foreach ([
            'app/Core/Auth/auth.php', 'public/crm/terms-accept.php', 'public/loginAuth/login.php',
            'public/crm/driver-portal.php', 'public/crm/includes/nav-items.php',
            'public/crm/includes/mobile-nav.php', 'public/crm/trip-reports_appstack.php',
        ] as $f) {
            $this->assertStringContainsString("function_exists('driverPortalAvailable')", (string)file_get_contents("$root/$f"), $f);
        }
        $portal = (string)file_get_contents("$root/public/crm/driver-portal.php");
        $this->assertStringContainsString('/crm/app-launch.php', $portal);
    }

    public function test_wrapper_follows_tenant_and_never_throws(): void
    {
        Tenant::forTests(['key' => Tenant::DEFAULT]);
        $this->assertTrue(driverPortalAvailable());
        Tenant::forTests(['key' => 'greenleaf']);
        $this->assertFalse(driverPortalAvailable());
        $this->assertFalse(driverPortalAvailable(function () { return false; }));
        $this->assertTrue(driverPortalAvailable(function () { throw new RuntimeException('tenant boot'); }));
    }

    public function test_wrapper_is_true_when_tenant_is_not_loaded(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 3) . '/app/Core/DriverPortalGate.php');
        $this->assertStringContainsString("if (!class_exists('Tenant', false)) return true;", $src);
        $this->assertStringContainsString('catch (Throwable', $src);
    }
}
