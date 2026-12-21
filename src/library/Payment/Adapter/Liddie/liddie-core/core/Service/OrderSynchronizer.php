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

    /** The applier every read-back goes through (its receipt markers and snapshots). */
    public function applier(): SettlementApplier
    {
        return $this->applier;
    }

    /**
     * @return list<ApplyResult> One result per payment read, newest first.
     * @throws ApiFailure Any failure except NotFound (a payment Liddie does not know is skipped).
     */
    public function sync(LiddieApi $api, Order $order, Settings $settings): array
    {
        $reads = [];
        $paymentIds = array_slice(array_reverse($order->paymentIds), 0, self::MAX_PAYMENTS_PER_ORDER);
        foreach ($paymentIds as $paymentId) {
            try {
                $reads[$paymentId] = $api->getPayment($paymentId);
            } catch (ApiFailure $e) {
                if ($e->kind === ApiFailureKind::NotFound) {
                    continue;
                }
                // A failed read of an older attempt must not delay what is already known (a
                // settled newer payment still pays now). Only a clean end is held back: without
                // the unread attempt, closing the order would be a guess.
                foreach (array_reverse($reads, true) as $readId => $payment) {
                    $readId = (string) $readId;
                    if (\in_array($payment['status'] ?? null, ReadBackDecision::ENDED_STATUSES, true) && ReadBackDecision::largestReceived($payment) === null) {
                        continue;
                    }
                    $this->applyOne($order, $readId, $payment, $settings);
                }
                throw $e;
            }
        }
        // Applied oldest first: money seen on an older attempt is recorded (and holds the order)
        // before a newer attempt that ended with nothing could close it.
        $results = [];
        foreach (array_reverse($reads, true) as $paymentId => $payment) {
            array_unshift($results, $this->applyOne($order, (string) $paymentId, $payment, $settings));
        }

        return $results;
    }

    /** @param array<string, mixed> $payment */
    private function applyOne(Order $order, string $paymentId, array $payment, Settings $settings): ApplyResult
    {
        $mismatch = PaymentBinding::mismatch($order, $paymentId, $payment, $settings->storeId);
        $decision = $mismatch === null ? ReadBackDecision::decide($payment) : self::unbound($mismatch, $payment);

        return $this->applier->apply($order, $paymentId, $decision, $payment);
    }

    /** @param array<string, mixed> $payment */
    private static function unbound(string $mismatch, array $payment): Decision
    {
        $readBack = ReadBackDecision::decide($payment);

        $showsMoney = ReadBackDecision::largestReceived($payment) !== null;

        return match ($readBack->outcome) {
            // An ended payment that received money is not bound to the order: a person decides.
            Outcome::Expired, Outcome::Cancelled => $showsMoney ? new Decision(Outcome::Review, $mismatch) : $readBack,
            Outcome::Pending => ($payment['status'] ?? null) === 'PARTIALLY_PAID' ? new Decision(Outcome::Review, $mismatch) : $readBack,
            default => new Decision(Outcome::Review, $mismatch),
        };
    }
}
