<?php
declare(strict_types=1);

/**
 * HelperGrants — the toggles an owner flips when inviting a helper (Tim, 2026-12-04: "this should be toggles, then invite by
 * Sam"). Six plain-word groups instead of 38 permission keys. Pure: no database. The owner chooses groups; this class turns
 * them into permission keys and refuses anything that must stay with the owner (user and role management, settings,
 * database, diagnostics, payroll/HR, posting ledger entries, emailing receipts out).
 *
 * Finer splits (quotes apart from invoices and payments) need new permission keys; today both use billing.* — said here so
 * nobody assumes the toggle is finer than the key behind it.
 * No namespace / no autoloader in production: require_once.
 */
final class HelperGrants
{
    /** group key => [label, plain-words hint, permission keys it grants, groups it needs] */
    public const GROUPS = [
        'schedule' => ['Schedule and visits', 'See and move the day, start and finish visits, take photos.',
            ['schedule.view', 'schedule.edit', 'jobs.view', 'jobs.edit', 'timer.start', 'timer.stop', 'photos.upload'], []],
        'clients' => ['Clients and properties', 'See and edit clients and their properties.',
            ['clients.view', 'clients.edit'], []],
        'quotes_invoices' => ['Quotes, invoices and payments', 'Build and send quotes and invoices, record payments.',
            ['billing.view', 'billing.edit', 'products.view'], ['clients']],
        'receipts' => ['Receipts: take photos and enter', 'Photograph and enter receipts. The owner approves them.',
            ['expenses.view', 'expenses.edit'], []],
        'receipts_approve' => ['Receipts: approve and file', 'Approve receipts so they are filed.',
            ['expenses.approve'], ['receipts']],
        'books' => ['Books and reports', 'Read the books, GST and reports. Cannot post entries.',
            ['ledger.view', 'ledger.propose'], []],
    ];

    /** What is on when the invite screen opens. */
    public const DEFAULT_ON = ['schedule', 'clients', 'receipts'];

    /** Never grantable to a helper, however the toggles are set. */
    public const NEVER = ['users.manage', 'roles.manage', 'settings.edit', 'settings.view', 'database.manage', 'diagnostics.view',
        'hr.edit', 'hr.view', 'team.edit', 'ledger.post', 'expenses.send', 'geofence.global_enabled'];

    /** @return array<int, array{key:string,label:string,hint:string,default:bool}> for the screens to draw */
    public static function describe(): array
    {
        $out = [];
        foreach (self::GROUPS as $key => $g) {
            $out[] = ['key' => $key, 'label' => $g[0], 'hint' => $g[1], 'default' => in_array($key, self::DEFAULT_ON, true)];
        }
        return $out;
    }

    /**
     * Check a chosen set. Unknown group = refused (never silently dropped, so a typo can't narrow or widen access unseen).
     * A group that needs another gets it added (approving receipts needs receipts; quotes need clients).
     * @param mixed $selected
     * @return array{groups:string[], error:?string}
     */
    public static function normalise($selected): array
    {
        if (!is_array($selected)) return ['groups' => [], 'error' => 'Choose what they can do.'];
        $set = [];
        foreach ($selected as $k) {
            if (!is_string($k) || !isset(self::GROUPS[$k])) return ['groups' => [], 'error' => 'That choice is not available.'];
            $set[$k] = true;
        }
        foreach (array_keys($set) as $k) foreach (self::GROUPS[$k][3] as $need) $set[$need] = true;
        $groups = array_values(array_filter(array_keys(self::GROUPS), fn($k) => isset($set[$k])));   // fixed order
        if (!$groups) return ['groups' => [], 'error' => 'Choose at least one thing they can do.'];
        return ['groups' => $groups, 'error' => null];
    }

    /** @param string[] $groups already normalised @return string[] permission keys, no duplicates, never a forbidden one */
    public static function permissionsFor(array $groups): array
    {
        $keys = [];
        foreach ($groups as $k) foreach (self::GROUPS[$k][2] ?? [] as $p) $keys[$p] = true;
        return array_values(array_diff(array_keys($keys), self::NEVER));
    }

    /** Which groups a set of permission keys fully covers (for showing a saved helper's toggles back). @param string[] $perms @return string[] */
    public static function groupsFromPermissions(array $perms): array
    {
        $have = array_flip($perms);
        $out = [];
        foreach (self::GROUPS as $k => $g) {
            $all = true; foreach ($g[2] as $p) if (!isset($have[$p])) { $all = false; break; }
            if ($all) $out[] = $k;
        }
        return $out;
    }
}
