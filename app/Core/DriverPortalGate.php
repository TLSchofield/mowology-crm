<?php
/**
 * Whether the Driver Portal exists for this business (original business only; Tim, 2026-11-28).
 * Safe to require anywhere: with no Tenant loaded, or if tenant resolution throws, it answers true, which is
 * the behaviour before the gate existed, so a sign-in or menu never breaks on it. $resolver is for tests.
 */
if (!function_exists('driverPortalAvailable')) {
    function driverPortalAvailable(?callable $resolver = null): bool
    {
        try {
            if ($resolver !== null) return (bool)$resolver();
            if (!class_exists('Tenant', false)) return true;
            return Tenant::hasDriverPortal();
        } catch (Throwable $e) {
            return true;
        }
    }
}
