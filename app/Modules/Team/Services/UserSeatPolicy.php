<?php
declare(strict_types=1);

/**
 * UserSeatPolicy — how many people may work in one business (Tim, 2026-12-04: "once claimed they should be able to have 1-3
 * users"). Pure. A new Ittai business gets TENANT_MAX seats (the owner plus helpers). The default business (Mowology, which
 * has a crew) has no limit. An outside accountant is not a seat. Whether a fourth seat costs extra is a later decision
 * (billing via Mowology); change the constant, or move the limit to a setting, then.
 */
final class UserSeatPolicy
{
    public const TENANT_MAX = 3;
    /** Roles that do not use a seat. */
    public const NO_SEAT_ROLES = ['accountant'];

    public static function max(bool $isDefaultBusiness): ?int { return $isDefaultBusiness ? null : self::TENANT_MAX; }

    public static function canAdd(int $seatsUsed, ?int $max): bool { return $max === null || $seatsUsed < $max; }

    public static function fullMessage(?int $max): string
    {
        return 'All ' . (int)$max . ' places are in use. Remove someone to add another.';
    }
}
