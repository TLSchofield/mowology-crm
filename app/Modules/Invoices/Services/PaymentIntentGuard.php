<?php
declare(strict_types=1);

/** Pure naming and status rules shared by every invoice PaymentIntent creator. */
class PaymentIntentGuard
{
    public static function lockName(int $invoiceId): string
    {
        return 'invoice_pi_' . $invoiceId;
    }

    public static function idempotencyKey(int $invoiceId, int $amountCents, int $earlierPayments): string
    {
        return 'inv-' . $invoiceId . '-' . $amountCents . '-' . $earlierPayments;
    }

    public static function blocksCreate(string $status): bool
    {
        return in_array($status, ['succeeded', 'processing'], true);
    }

    /** An earlier intent that can still be paid but is being replaced, so it must be cancelled first. */
    public static function mustCancelBeforeReplace(string $status): bool
    {
        return in_array($status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true);
    }
}
