<?php
declare(strict_types=1);

class ReceiptSelfFiling
{
    public static function decide(array $facts): array
    {
        if (empty($facts['requested'])) {
            return ['file' => false, 'reason' => 'not_requested'];
        }
        if (($facts['saved_status'] ?? '') !== 'pending_approval') {
            return ['file' => false, 'reason' => 'not_pending'];
        }
        if (empty($facts['has_approve_permission'])) {
            return ['file' => false, 'reason' => 'no_permission'];
        }
        if (empty($facts['is_account_owner']) && empty($facts['approve_own_flag'])) {
            return ['file' => false, 'reason' => 'not_owner'];
        }
        if (trim((string)($facts['payment_method'] ?? '')) === '') {
            return ['file' => false, 'reason' => 'needs_payment'];
        }
        if (!empty($facts['closed_period'])) {
            return ['file' => false, 'reason' => 'closed_period'];
        }
        return ['file' => true, 'reason' => 'ok'];
    }
}
