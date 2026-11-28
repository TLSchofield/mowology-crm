<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/app/Core/Tenant.php';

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
            $this->assertStringContainsString('Tenant::hasDriverPortal()', (string)file_get_contents("$root/$f"), $f);
        }
        $portal = (string)file_get_contents("$root/public/crm/driver-portal.php");
        $this->assertStringContainsString('/crm/app-launch.php', $portal);
    }
}
