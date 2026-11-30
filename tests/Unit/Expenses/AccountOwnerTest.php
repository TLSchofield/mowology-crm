<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class AccountOwnerTest extends TestCase
{
    /** @dataProvider pickProvider */
    public function test_pick(int $settingId, bool $settingActive, array $admins, int $expected): void
    {
        $this->assertSame($expected, AccountOwner::pick($settingId, $settingActive, $admins));
    }

    public static function pickProvider(): array
    {
        return [
            'active setting wins' => [9, true, [2], 9],
            'inactive setting falls back' => [9, false, [2], 2],
            'one admin without setting' => [0, false, [3], 3],
            'two admins are ambiguous' => [0, false, [3, 4], 0],
            'no owner known' => [0, false, [], 0],
        ];
    }
}
