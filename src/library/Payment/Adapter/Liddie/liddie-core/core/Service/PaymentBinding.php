<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Order;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * Checks that a payment read back from Liddie really belongs to an order, both ways:
 * the order lists the payment id, and the payment names this store, this order, its
 * reference, its fiat amount and its fiat currency. Any mismatch is a reason to hold
 * the order for review, never to fulfil it.
 */
final class PaymentBinding
{
    public const META_STORE = 'liddie_store';
    public const META_ORDER = 'liddie_order';
    public const META_PLATFORM = 'liddie_platform';

    /**
     * @param array<string, mixed> $payment Fresh read-back of $paymentId.
     * @return string|null null when bound; otherwise a merchant-facing reason.
     */
    public static function mismatch(Order $order, string $paymentId, array $payment, string $storeId): ?string
    {
        if (($payment['_id'] ?? null) !== $paymentId) {
            return 'Liddie returned a different payment than the one requested';
        }
        if (($payment['parentPaymentId'] ?? null) !== null || ($payment['repeatDeposit'] ?? null) === true) {
            return 'a repeat deposit to the address of an earlier payment of this order';
        }
        if (!$order->hasPayment($paymentId)) {
            return 'the payment is not one this order created';
        }
        $metadata = $payment['metadata'] ?? null;
        if (!\is_array($metadata) || ($metadata[self::META_STORE] ?? null) !== $storeId || ($metadata[self::META_ORDER] ?? null) !== $order->id) {
            return 'the payment does not carry this store and order in its metadata';
        }
        if (($payment['merchantOrderId'] ?? null) !== $order->reference) {
            return 'the payment order reference does not match the order';
        }
        $fiatCurrency = $payment['fiatCurrency'] ?? null;
        if (!\is_string($fiatCurrency) || strtoupper($fiatCurrency) !== $order->currencyCode()) {
            // The figures let the merchant act without opening the dashboard. The read-back
            // currency is shown only when it is a plain ISO code (notes reach admin screens).
            $stated = \is_string($fiatCurrency) && preg_match('/^[A-Za-z]{3}$/D', $fiatCurrency) === 1 ? strtoupper($fiatCurrency) : 'unreadable';

            return sprintf('the payment fiat currency (%s) does not match the order currency (%s)', $stated, $order->currencyCode());
        }
        $fiatAmount = Decimal::fromJsonNumber($payment['fiatAmount'] ?? null);
        if ($fiatAmount === null || !Decimal::equals($fiatAmount, $order->amount)) {
            return sprintf(
                'the payment fiat amount (%s) does not match the order total (%s %s)',
                $fiatAmount === null ? 'unreadable' : $fiatAmount . ' ' . $order->currencyCode(),
                $order->amount,
                $order->currencyCode(),
            );
        }

        return null;
    }
}
