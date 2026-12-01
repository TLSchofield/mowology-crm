<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 2026-12-01: the per-business cron fan-out passes --tenant=<key> first. trip_runs_daily read it as a date and failed
 * daily for every business but the original; seo_recommendations recorded an ERROR for a business with no Search Console.
 */
final class TenantFanOutCronsTest extends TestCase
{
    private function src(string $rel): string
    {
        $f = dirname(__DIR__, 3) . '/' . $rel;
        $this->assertFileExists($f);
        return (string) file_get_contents($f);
    }

    public function testTripRunsIgnoresOptionArguments(): void
    {
        $src = $this->src('app/Modules/Operations/Cron/trip_runs_daily.php');
        $this->assertStringContainsString("strncmp((string)\$a, '--', 2) !== 0", $src);
        // The same filter, applied to what the fan-out passes:
        $argv = ['trip_runs_daily.php', '--tenant=samtest', '2026-11-30'];
        $args = array_values(array_filter(array_slice($argv, 1), static fn($a) => strncmp((string)$a, '--', 2) !== 0));
        $this->assertSame(['2026-11-30'], $args);
        $argv = ['trip_runs_daily.php', '--tenant=samtest'];
        $this->assertSame([], array_values(array_filter(array_slice($argv, 1), static fn($a) => strncmp((string)$a, '--', 2) !== 0)));
    }

    public function testSeoRecommendationsSkipsQuietlyWithoutSearchConsole(): void
    {
        $src = $this->src('app/Modules/Marketing/Cron/seo_recommendations.php');
        $this->assertStringContainsString('SELECT COUNT(*) FROM gsc_properties', $src);
        $this->assertStringContainsString('No Search Console connected for this business', $src);
        $this->assertMatchesRegularExpression("/recordCronRun\('seo_recommendations', 'success', \\\$skipMsg/", $src);
    }
}
