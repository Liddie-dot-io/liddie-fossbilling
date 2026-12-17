<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailureKind;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\LiddieApi;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Decision;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Order;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Outcome;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Settings;

/**
 * The read-back path shared by the return URL and the scheduled reconcile: read each
 * payment attached to the order (newest first) from Liddie, bind it, decide from the
 * detail alone and apply. A lost webhook therefore never strands a paid order.
 */
final class OrderSynchronizer
{
    /** At most this many payments per order are read per pass (rate limit budget). */
    public const MAX_PAYMENTS_PER_ORDER = 3;

    public function __construct(private readonly SettlementApplier $applier)
    {
    }

    /**
     * @return list<ApplyResult> One result per payment read, newest first.
     * @throws ApiFailure Any failure except NotFound (a payment Liddie does not know is skipped).
     */
    public function sync(LiddieApi $api, Order $order, Settings $settings): array
    {
        $results = [];
        $paymentIds = array_slice(array_reverse($order->paymentIds), 0, self::MAX_PAYMENTS_PER_ORDER);
        foreach ($paymentIds as $paymentId) {
            try {
                $payment = $api->getPayment($paymentId);
            } catch (ApiFailure $e) {
                if ($e->kind === ApiFailureKind::NotFound) {
                    continue;
                }
                throw $e;
            }
            $mismatch = PaymentBinding::mismatch($order, $paymentId, $payment, $settings->storeId);
            $decision = $mismatch === null ? ReadBackDecision::decide($payment) : self::unbound($mismatch, $payment);
            $results[] = $this->applier->apply($order, $paymentId, $decision, $payment);
        }

        return $results;
    }

    /** @param array<string, mixed> $payment */
    private static function unbound(string $mismatch, array $payment): Decision
    {
        $readBack = ReadBackDecision::decide($payment);

        return match ($readBack->outcome) {
            Outcome::Expired, Outcome::Cancelled => $readBack,
            Outcome::Pending => ($payment['status'] ?? null) === 'PARTIALLY_PAID' ? new Decision(Outcome::Review, $mismatch) : $readBack,
            default => new Decision(Outcome::Review, $mismatch),
        };
    }
}
