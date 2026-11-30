<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

class ReceiptSelfFilingTest extends TestCase
{
    private function facts(array $changes = []): array
    {
        return $changes + [
            'requested' => true,
            'saved_status' => 'pending_approval',
            'has_approve_permission' => true,
            'is_account_owner' => true,
            'approve_own_flag' => false,
            'payment_method' => 'company_card',
            'closed_period' => false,
        ];
    }

    /** @dataProvider refusalProvider */
    public function test_refusal_branches(array $changes, string $reason): void
    {
        $this->assertSame(['file' => false, 'reason' => $reason], ReceiptSelfFiling::decide($this->facts($changes)));
    }

    public static function refusalProvider(): array
    {
        return [
            'not requested' => [['requested' => false], 'not_requested'],
            'draft' => [['saved_status' => 'draft'], 'not_pending'],
            'no permission' => [['has_approve_permission' => false], 'no_permission'],
            'crew' => [['is_account_owner' => false], 'not_owner'],
            'blank payment' => [['payment_method' => '   '], 'needs_payment'],
            'closed period' => [['closed_period' => true], 'closed_period'],
            'first failure wins' => [['saved_status' => 'draft', 'has_approve_permission' => false], 'not_pending'],
        ];
    }

    public function test_owner_with_permission_and_payment_files(): void
    {
        $this->assertSame(['file' => true, 'reason' => 'ok'], ReceiptSelfFiling::decide($this->facts()));
    }

    public function test_crew_with_own_approval_flag_files(): void
    {
        $this->assertSame(['file' => true, 'reason' => 'ok'], ReceiptSelfFiling::decide($this->facts([
            'is_account_owner' => false,
            'approve_own_flag' => true,
        ])));
    }
}
