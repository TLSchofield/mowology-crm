<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Modules/Invoices/Services/PaymentIntentGuard.php';

/** Codex nightly 2026-12-01 fixes (money-10, money-13, money-14). */
class CodexNightly20261201Test extends TestCase
{
    private function src(string $rel): string
    {
        return (string)file_get_contents(__DIR__ . '/../../' . $rel);
    }

    public function test_an_unpaid_intent_being_replaced_is_cancelled_a_paid_one_is_not(): void
    {
        foreach (['requires_payment_method', 'requires_confirmation', 'requires_action'] as $st) {
            self::assertTrue(PaymentIntentGuard::mustCancelBeforeReplace($st), $st);
        }
        foreach (['succeeded', 'processing', 'canceled'] as $st) {
            self::assertFalse(PaymentIntentGuard::mustCancelBeforeReplace($st), $st);
        }
        self::assertStringContainsString('mustCancelBeforeReplace', $this->src('app/Modules/Invoices/Services/InvoiceService.php'));
    }

    public function test_trip_attribution_skips_cancelled_receipts(): void
    {
        self::assertStringContainsString("status NOT IN ('rejected', 'cancelled')", $this->src('app/Modules/Expenses/Services/TripAttributionService.php'));
    }

    public function test_reread_stops_when_the_gate_refused_the_write(): void
    {
        $s = $this->src('app/Modules/Expenses/Services/ReceiptInboxRereadService.php');
        self::assertStringContainsString('changed_meanwhile', $s);
        self::assertLessThan(strpos($s, 'storeCaptureBaseline('), strpos($s, 'changed_meanwhile'));
    }

    public function test_ocr_lock_file_is_removed_before_the_lock_is_released(): void
    {
        $s = $this->src('app/Modules/Expenses/Cron/process_ocr_queue.php');
        self::assertLessThan(strpos($s, 'flock($lockHandle, LOCK_UN)'), strpos($s, '@unlink($lockPath)'));
    }
}
