<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain;

use LiddieFOSSBilling\Vendor\Liddie\LiddieClient;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * A platform order, as the core needs to see it. Built by the adapter's OrderStore.
 */
final class Order
{
    /** Liddie's limit for merchantOrderId. */
    public const MAX_REFERENCE_LENGTH = 256;

    /** @var list<string> */
    public readonly array $paymentIds;

    /**
     * @param string $id Internal, stable platform id (the database key), never shown to the payer.
     * @param string $reference Order number the merchant sees; sent as merchantOrderId.
     * @param string $amount Order total in fiat, as a plain decimal string ("49.90").
     * @param string $currency ISO 4217 code of the order total.
     * @param list<string> $paymentIds Liddie payment ids attached to this order, oldest first.
     * @param string|null $paidByPaymentId The payment that moved the order to Paid, if any.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $reference,
        public readonly string $amount,
        public readonly string $currency,
        public readonly OrderState $state,
        array $paymentIds = [],
        public readonly ?string $paidByPaymentId = null,
    ) {
        if ($id === '' || \strlen($id) > 128 || preg_match('/^[\x21-\x7e]+$/D', $id) !== 1) {
            throw new \InvalidArgumentException('Order id must be 1-128 printable ASCII characters');
        }
        // Counted in UTF-8 characters without ext-mbstring, which not every platform guarantees.
        $characters = preg_match_all('/./su', $reference);
        if ($reference === '' || $characters === false || $characters > self::MAX_REFERENCE_LENGTH || preg_match('/[\x00-\x1f\x7f]/', $reference) === 1) {
            throw new \InvalidArgumentException('Order reference must be 1-256 characters of valid UTF-8 without control characters');
        }
        if (!Decimal::isPlainDecimal($amount)) {
            throw new \InvalidArgumentException('Order amount must be a plain decimal string');
        }
        if (preg_match('/^[A-Za-z]{3}$/D', $currency) !== 1) {
            throw new \InvalidArgumentException('Order currency must be a 3-letter ISO 4217 code');
        }
        $ids = [];
        foreach ($paymentIds as $paymentId) {
            $ids[] = LiddieClient::assertPaymentId($paymentId);
        }
        $this->paymentIds = array_values(array_unique($ids));
        if ($paidByPaymentId !== null) {
            LiddieClient::assertPaymentId($paidByPaymentId);
        }
    }

    public function currencyCode(): string
    {
        return strtoupper($this->currency);
    }

    public function hasPayment(string $paymentId): bool
    {
        return \in_array($paymentId, $this->paymentIds, true);
    }

    public function latestPaymentId(): ?string
    {
        $last = array_key_last($this->paymentIds);

        return $last === null ? null : $this->paymentIds[$last];
    }
}
