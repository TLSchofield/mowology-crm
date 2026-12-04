<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Codex nightly 2026-11-18: a failed "is it used?" query must not read as "unused" and hard-delete. */
final class ServiceTypeDeleteGuardTest extends TestCase
{
    public function test_only_a_missing_table_is_ignored_when_checking_use(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../../app/Modules/Settings/Api/service-types.php');
        $this->assertStringContainsString("'42S02'", $src);
        $this->assertMatchesRegularExpression('/42S02.*?throw \$e;/s', $src);
    }
}
