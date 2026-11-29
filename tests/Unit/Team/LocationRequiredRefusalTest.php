<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

/** A manual job start with no location is a 422 'location_required' refusal, not a 500 the phone retries forever. */
final class LocationRequiredRefusalTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/app/Core/ApiResponse.php';
    }

    private function exception(): Throwable
    {
        $src = file_get_contents(dirname(__DIR__, 3) . '/app/Modules/Team/Services/TimeclockFunctions.php');
        $this->assertStringContainsString('throw new LocationRequiredException();', $src);
        if (!class_exists('LocationRequiredException', false)) {
            // Declare just the class from the source (the rest of the file needs a live database).
            preg_match('/if \(!class_exists\(\'LocationRequiredException\'.*?\n}\n/s', $src, $m);
            $this->assertNotEmpty($m);
            eval($m[0]);
        }
        return new LocationRequiredException();
    }

    public function test_refusal_is_422_with_a_code_and_a_shown_message(): void
    {
        $e = $this->exception();
        $this->assertSame(422, ApiResponse::status($e));
        $this->assertSame('location_required', ApiResponse::errorCode($e));
        $this->assertTrue(ApiResponse::isSafe($e));
        $this->assertStringContainsString('Location is required', ApiResponse::message($e, 'timer'));
    }

    public function test_other_failures_stay_500(): void
    {
        $this->assertSame(500, ApiResponse::status(new Exception('Timer already running for this job')));
    }
}
