<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\LiddieClient;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFactory;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailureKind;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\LiddieApi;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CheckoutUrls;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Decision;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Order;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Outcome;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\OrderStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\SettingsStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * Order -> Liddie payment -> hosted checkout link.
 *
 * - The idempotency key is derived from the store, the order, the attempt number, the
 *   amount and the currency, so a retry (double click, timeout, crash) returns the same
 *   payment instead of creating a second one.
 * - An open payment already attached to the order is reused. A settled one is applied
 *   (the order becomes paid) instead of charging again. Only an expired or cancelled
 *   payment leads to a new attempt.
 * - The payment id is attached to the order before the payer is redirected, so the
 *   webhook, the return URL and the reconcile can always find it.
 */
final class PaymentCreator
{
    /** Fiat currencies a Liddie display currency can be. */
    public const SUPPORTED_FIAT = ['USD', 'EUR'];

    private const OPEN_STATUSES = ['AWAITING_CURRENCY', 'WAITING', 'CONFIRMING', 'CONFIRMED', 'PARTIALLY_PAID', 'SENDING', 'SWEEP_QUEUED', 'SWEEPING'];
    /** Open statuses in which nothing has been received yet, so the payment may be cancelled and replaced. */
    private const UNFUNDED_STATUSES = ['AWAITING_CURRENCY', 'WAITING'];

    /**
     * @param \Closure(Settings): LiddieApi $apiFor
     * @param string $platform Short platform name stored in the payment metadata (woocommerce, prestashop, ...).
     */
    public function __construct(
        private readonly SettingsStore $settings,
        private readonly OrderStore $orders,
        private readonly \Closure $apiFor,
        private readonly SettlementApplier $applier,
        private readonly Logger $logger,
        private readonly Clock $clock,
        private readonly string $platform,
        private readonly MinimumAmountChecker $minimums,
    ) {
        if (preg_match('/^[a-z0-9_-]{2,32}$/D', $platform) !== 1) {
            throw new \InvalidArgumentException('platform must be 2-32 characters of a-z, 0-9, _ and -');
        }
    }

    /** Whether the payment method can be offered for an order total. Adapters call it to hide the option. */
    public static function supports(string $currency, string $amount): bool
    {
        return \in_array(strtoupper($currency), self::SUPPORTED_FIAT, true)
            && preg_match('/^\d{1,12}(\.\d{1,8})?$/D', $amount) === 1
            && Decimal::isPositive($amount);
    }

    /**
     * @throws PaymentCreationFailed
     */
    public function start(string $orderId, CheckoutUrls $urls): CheckoutResult
    {
        $settings = $this->settings->load();
        if ($settings === null || !$settings->isReady()) {
            throw new PaymentCreationFailed(PaymentCreationFailed::NOT_CONFIGURED, 'The Liddie payment method is not configured');
        }
        $order = $this->orders->find($orderId);
        if ($order === null) {
            throw new PaymentCreationFailed(PaymentCreationFailed::ORDER_NOT_FOUND, 'Order not found');
        }
        if (!$order->state->canBecomePaid()) {
            throw new PaymentCreationFailed(PaymentCreationFailed::ORDER_NOT_PAYABLE, 'The order is not awaiting payment');
        }
        if (!\in_array($order->currencyCode(), self::SUPPORTED_FIAT, true)) {
            throw new PaymentCreationFailed(PaymentCreationFailed::UNSUPPORTED_CURRENCY, 'Liddie accepts orders priced in USD or EUR');
        }
        if (!self::supports($order->currency, $order->amount)) {
            throw new PaymentCreationFailed(PaymentCreationFailed::INVALID_AMOUNT, 'The order total cannot be charged');
        }

        $api = null;
        try {
            $api = ($this->apiFor)($settings);
            $latest = $order->latestPaymentId();
            if ($latest !== null) {
                $existing = $this->tryExisting($api, $order, $latest, $settings);
                if ($existing !== null) {
                    return $existing;
                }
                if ($this->applier->receivedForOrder($order)) {
                    // An earlier attempt received money: the merchant decides, the payer is never
                    // asked for the full total again.
                    throw new PaymentCreationFailed(PaymentCreationFailed::ORDER_NOT_PAYABLE, 'Money was already received for this order');
                }
            }

            return $this->createFresh($api, $order, $urls, $settings);
        } catch (ApiFailure $e) {
            throw $this->creationFailure($api, $order, $settings, $e);
        }
    }

    /**
     * Reuse, settle or retire the latest attached payment. Null means "create a new one".
     *
     * @throws ApiFailure
     * @throws PaymentCreationFailed
     */
    private function tryExisting(LiddieApi $api, Order $order, string $paymentId, Settings $settings): ?CheckoutResult
    {
        $payment = $api->getPayment($paymentId);
        $status = \is_string($payment['status'] ?? null) ? $payment['status'] : '';
        $mismatch = PaymentBinding::mismatch($order, $paymentId, $payment, $settings->storeId);

        if (\in_array($status, LiddieClient::SETTLED_STATUSES, true)) {
            $decision = $mismatch === null ? ReadBackDecision::decide($payment) : new Decision(Outcome::Review, $mismatch);
            $this->applier->apply($order, $paymentId, $decision, $payment);

            return CheckoutResult::alreadySettled($paymentId, $decision->outcome);
        }
        if (!\in_array($status, self::OPEN_STATUSES, true)) {
            // EXPIRED, CANCELLED or FAILED. One that received money (this read or any earlier
            // one) is held, never followed by a new attempt for the full total.
            if (ReadBackDecision::largestReceived($payment) !== null || $this->applier->receivedForOrder(new Order($order->id, $order->reference, $order->amount, $order->currency, $order->state, [$paymentId]))) {
                $decision = $mismatch === null ? ReadBackDecision::decide($payment) : new Decision(Outcome::Review, $mismatch);
                $result = $this->applier->apply($order, $paymentId, $decision, $payment);

                return CheckoutResult::alreadySettled($paymentId, $result->decision->outcome);
            }

            return null; // Ended with nothing received: a new attempt.
        }
        if ($mismatch === null) {
            $current = self::ticker($payment['currency'] ?? null);
            if ($settings->payCurrency !== null && $current !== $settings->payCurrency) {
                if (\in_array($status, self::UNFUNDED_STATUSES, true)) {
                    // The payer switched coins before paying: retire the old payment and
                    // start a new attempt in the coin asked for now.
                    $api->cancelPayment($paymentId);
                    $this->logger->log('info', 'Cancelled an unfunded payment in another coin than the one now chosen', [
                        'orderId' => $order->id,
                        'paymentId' => $paymentId,
                        'payCurrency' => $settings->payCurrency,
                    ]);

                    return null;
                }
                // Money is already arriving in the first coin: keep the payer on that payment.
                $this->logger->log('info', 'Kept the payment already receiving money instead of switching coins', [
                    'orderId' => $order->id,
                    'paymentId' => $paymentId,
                ]);
            }
            $url = $api->checkoutUrl($payment['invoiceUrl'] ?? null);
            if ($url === null) {
                throw new ApiFailure(ApiFailureKind::UnexpectedResponse, 'The open payment has no usable checkout link');
            }

            return CheckoutResult::redirect($url, $paymentId, true, $current);
        }

        // The order changed after the payment was created (total, currency, reference).
        if (!\in_array($status, self::UNFUNDED_STATUSES, true)) {
            $this->applier->apply($order, $paymentId, new Decision(Outcome::Review, $mismatch . ' (and money is already arriving)'), $payment);
            throw new PaymentCreationFailed(PaymentCreationFailed::ORDER_CHANGED, 'The order changed after its payment started receiving money');
        }
        $api->cancelPayment($paymentId);
        $this->logger->log('info', 'Cancelled an unfunded payment that no longer matches its order', ['orderId' => $order->id, 'paymentId' => $paymentId]);

        return null;
    }

    /**
     * @return array{0: CheckoutResult, 1: array<string, mixed>}
     * @throws ApiFailure
     */
    private function create(LiddieApi $api, Order $order, CheckoutUrls $urls, Settings $settings): array
    {
        $options = [
            'fiat_currency' => $order->currencyCode(),
            'merchant_order_id' => $order->reference,
            'metadata' => [
                PaymentBinding::META_STORE => $settings->storeId,
                PaymentBinding::META_ORDER => $order->id,
                PaymentBinding::META_PLATFORM => $this->platform,
            ],
            'idempotency_key' => self::idempotencyKey($settings->storeId, $order, \count($order->paymentIds)),
        ];
        if ($settings->payCurrency !== null) {
            $options['currency'] = $settings->payCurrency;
        }
        if ($settings->expiresInSeconds !== null) {
            $options['expires_in'] = $settings->expiresInSeconds;
        }
        if (ReturnUrlPolicy::isSendable($urls->returnUrl, $settings->environment) && ReturnUrlPolicy::isSendable($urls->cancelUrl, $settings->environment)) {
            $options['invoice_callback_url'] = $urls->returnUrl;
            $options['invoice_cancel_url'] = $urls->cancelUrl;
        } else {
            $this->logger->log('warning', 'Return URLs are not public HTTPS URLs; the hosted checkout will not redirect the payer back', ['orderId' => $order->id]);
        }

        $payment = $api->createPayment(Decimal::normalize($order->amount), $options);
        $paymentId = $payment['paymentId'] ?? null;
        if (!\is_string($paymentId) || preg_match('/^[0-9a-fA-F]{24}$/D', $paymentId) !== 1) {
            throw new ApiFailure(ApiFailureKind::UnexpectedResponse, 'Liddie created a payment but returned no valid payment id');
        }
        $checkoutUrl = $payment['checkoutUrl'] ?? null;
        if (!\is_string($checkoutUrl) || $checkoutUrl === '') {
            throw new ApiFailure(ApiFailureKind::UnexpectedResponse, 'Liddie created a payment but returned no usable checkout link');
        }

        // Durable before the redirect: everything else finds the payment through the order.
        $this->orders->attachPayment($order->id, $paymentId);
        $this->logger->log('info', 'Payment created', ['orderId' => $order->id, 'paymentId' => $paymentId]);

        return [CheckoutResult::redirect($checkoutUrl, $paymentId, false, self::ticker($payment['currency'] ?? null) ?? $settings->payCurrency), $payment];
    }

    /**
     * An idempotent replay can hand back a payment created by an earlier attempt that
     * crashed before attachPayment(). If that payment is closed or already past its
     * expiry, attach it (so the attempt counter moves on) and create the next one. The
     * check uses the creation answer only, so a normal checkout costs one request.
     *
     * @throws ApiFailure
     */
    private function createFresh(LiddieApi $api, Order $order, CheckoutUrls $urls, Settings $settings): CheckoutResult
    {
        [$result, $payment] = $this->create($api, $order, $urls, $settings);
        if (!$this->isClosed($payment)) {
            return $result;
        }
        $this->logger->log('warning', 'The idempotent creation returned a payment from an earlier attempt that is no longer open; reading it back', ['orderId' => $order->id, 'paymentId' => $result->paymentId]);
        $reloaded = $this->orders->find($order->id);
        if ($reloaded === null || !$reloaded->hasPayment($result->paymentId)) {
            throw new ApiFailure(ApiFailureKind::UnexpectedResponse, 'The replayed payment could not be attached to the order');
        }
        // Settled: apply it (never charge twice). Open after all: reuse it. Closed: next attempt.
        $existing = $this->tryExisting($api, $reloaded, $result->paymentId, $settings);
        if ($existing !== null) {
            return $existing;
        }
        if ($this->applier->receivedForOrder($reloaded)) {
            throw new PaymentCreationFailed(PaymentCreationFailed::ORDER_NOT_PAYABLE, 'Money was already received for this order');
        }
        [$next, $nextPayment] = $this->create($api, $reloaded, $urls, $settings);
        if ($this->isClosed($nextPayment)) {
            throw new ApiFailure(ApiFailureKind::UnexpectedResponse, 'Liddie returned a closed payment for a new checkout attempt');
        }

        return $next;
    }

    /** An upper-case Liddie ticker, or null for anything else (absent, null, attacker-shaped). */
    private static function ticker(mixed $value): ?string
    {
        return \is_string($value) && preg_match('/^[A-Z0-9_]{2,20}$/D', $value) === 1 ? $value : null;
    }

    /** @param array<string, mixed> $payment */
    private function isClosed(array $payment): bool
    {
        $status = \is_string($payment['status'] ?? null) ? $payment['status'] : '';
        if (\in_array($status, LiddieClient::FAILED_STATUSES, true) || \in_array($status, LiddieClient::SETTLED_STATUSES, true)) {
            return true;
        }
        $expiresAt = $payment['expiresAt'] ?? null;
        if (!\is_string($expiresAt)) {
            return false;
        }
        try {
            return new \DateTimeImmutable($expiresAt) <= $this->clock->now();
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Deterministic per (store, order, attempt, amount, currency); printable ASCII, no
     * spaces, well under the 255-character limit. The order id is hashed, never sent raw.
     */
    public static function idempotencyKey(string $storeId, Order $order, int $attempt): string
    {
        return 'lpc-' . substr(hash('sha256', implode("\x1f", [
            $storeId,
            $order->id,
            (string) $attempt,
            Decimal::normalize($order->amount),
            $order->currencyCode(),
        ])), 0, 48);
    }

    /** Error codes that state the amount is under the minimum (the coded answer the API is adopting). */
    private const MINIMUM_CODE = '/(?:^|_)(?:BELOW_MIN(?:IMUM)?|MIN(?:IMUM)?_(?:AMOUNT|ORDER)|AMOUNT_TOO_(?:SMALL|LOW))(?:_|$)/D';

    private function creationFailure(?LiddieApi $api, Order $order, Settings $settings, ApiFailure $e): PaymentCreationFailed
    {
        // A coded minimum refusal is an expected answer to a small basket, not a fault.
        $level = match (true) {
            self::isCodedMinimum($e) => 'info',
            $e->kind->isRetryable() => 'warning',
            default => 'error',
        };
        $this->logger->log($level, 'Could not start the Liddie payment: ' . $e->getMessage(), [
            'orderId' => $order->id,
            'kind' => $e->kind->value,
            'httpStatus' => $e->httpStatus,
            'errorCode' => $e->errorCode,
        ]);
        if ($e->kind === ApiFailureKind::InvalidRequest) {
            $belowMinimum = $this->belowMinimum($api, $order, $settings, $e);
            if ($belowMinimum !== null) {
                return $belowMinimum;
            }
        }
        $reason = match (true) {
            $e->kind->isRetryable() => PaymentCreationFailed::TEMPORARY,
            $e->kind->isConfiguration(), $e->errorCode === 'DISPLAY_CURRENCY_CHANGED' => PaymentCreationFailed::CONFIGURATION,
            default => PaymentCreationFailed::REJECTED,
        };

        return new PaymentCreationFailed($reason, 'The Liddie payment could not be started', $e);
    }

    private static function isCodedMinimum(ApiFailure $e): bool
    {
        return $e->kind === ApiFailureKind::InvalidRequest && $e->errorCode !== null && preg_match(self::MINIMUM_CODE, strtoupper($e->errorCode)) === 1;
    }

    /** Largest minimum figure accepted from an error body; anything above is a lie. */
    private const MAX_MINIMUM = '1000000';

    /**
     * A positive amount from an untrusted error field (JSON number or plain decimal string,
     * below MAX_MINIMUM), or null for anything else (negative, NaN, exponent, array, ...).
     */
    private static function minimumField(mixed $value): ?string
    {
        $decimal = \is_string($value) ? (Decimal::isPlainDecimal($value) ? Decimal::normalize($value) : null) : Decimal::fromJsonNumber($value);
        if ($decimal === null || !Decimal::isPositive($decimal) || Decimal::compare($decimal, self::MAX_MINIMUM) >= 0) {
            return null;
        }

        return $decimal;
    }

    /**
     * Was the refusal caused by a total under the minimum? Yes when the API says so with an
     * error code; for a code-less 400 only when the published minimum corroborates it. The
     * error text is never read. Any doubt returns null (a generic refusal).
     *
     * A coded refusal carries the figures (minimumAmount in minimumCurrency, and minimumUsd).
     * They are used only after validation: the amount must be a sane positive decimal and its
     * currency must be the order currency (a figure in another currency is dropped). With
     * usable figures no extra request is made; without them the published list is read.
     */
    private function belowMinimum(?LiddieApi $api, Order $order, Settings $settings, ApiFailure $e): ?PaymentCreationFailed
    {
        $coded = self::isCodedMinimum($e);
        if (!$coded && ($e->errorCode !== null || $e->httpStatus !== 400)) {
            return null;
        }
        $minimum = null;
        $minimumAmount = null;
        $minimumCurrency = null;
        if ($coded) {
            $minimum = self::minimumField($e->errorDetails['minimumUsd'] ?? null);
            $statedCurrency = $e->errorDetails['minimumCurrency'] ?? null;
            $stated = self::minimumField($e->errorDetails['minimumAmount'] ?? null);
            if ($stated !== null && \is_string($statedCurrency) && strtoupper($statedCurrency) === $order->currencyCode() && \in_array($order->currencyCode(), self::SUPPORTED_FIAT, true)) {
                $minimumAmount = $stated;
                $minimumCurrency = $order->currencyCode();
            }
        }
        $certain = $coded;
        if ($api !== null && $minimumAmount === null && $minimum === null) {
            try {
                $check = $this->minimums->checkWith($api, $settings->payCurrency, $order->currencyCode(), $order->amount);
                $minimum = $check->minimumUsd;
                if (!$coded && $check->status !== MinimumCheck::BELOW && $check->status !== MinimumCheck::UNCERTAIN) {
                    return null;
                }
                // A code-less refusal inside the EUR rate band is only probably the minimum.
                $certain = $coded || $check->status === MinimumCheck::BELOW;
            } catch (ApiFailure $minimumFailure) {
                $this->logger->log('warning', 'Could not read the Liddie minimum order to explain a refused payment: ' . $minimumFailure->getMessage(), [
                    'orderId' => $order->id,
                    'kind' => $minimumFailure->kind->value,
                ]);
                if (!$coded) {
                    return null;
                }
            }
        } elseif (!$coded) {
            return null;
        }
        $this->logger->log('info', 'The order total is below the Liddie minimum for the payment method', [
            'orderId' => $order->id,
            'payCurrency' => $settings->payCurrency,
            'minimumUsd' => $minimum,
            'minimumAmount' => $minimumAmount,
            'minimumCurrency' => $minimumCurrency,
            'certain' => $certain,
        ]);

        // A figure the refused total already meets contradicts the refusal: never quoted or learned.
        return (new PaymentCreationFailed(PaymentCreationFailed::BELOW_MINIMUM, 'The order total is below the minimum for the payment method', $e, $minimum, $certain, $minimumAmount, $minimumCurrency))
            ->consistentWith($order->currencyCode(), $order->amount);
    }
}
