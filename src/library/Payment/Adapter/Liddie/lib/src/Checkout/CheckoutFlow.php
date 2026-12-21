<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Checkout;

use LiddieFOSSBilling\Admin\Dashboard;
use LiddieFOSSBilling\Admin\StoreAlerts;
use LiddieFOSSBilling\Billing\InvoiceSnapshot;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\I18n\Text;
use LiddieFOSSBilling\Ipn\IpnProcessor;
use LiddieFOSSBilling\LiddieGateway;
use LiddieFOSSBilling\Store\InvoiceOrderStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CheckoutUrls;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Order;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\OrderState;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Outcome;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\PaymentSnapshot;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\MinimumHint;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentBinding;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreator;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\ReadBackDecision;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\ReturnView;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * The invoice payment step (FOSSBilling calls the adapter's getHtml()).
 *
 * Decided locally first, without a Liddie request:
 * - A paid invoice shows that it is paid; a cancelled or refunded one says it cannot be
 *   paid. Neither ever shows the coin picker or starts a payment.
 * - An invoice currency Liddie cannot take (not USD or EUR, or not the account's display
 *   currency as Liddie stated it in a recent refusal) is refused with a clear text, no picker.
 * - Each coin is compared with its minimum by the core prefetch (PublishedMinimums: one public
 *   read of the published list in the invoice currency, min-orders?fiat=, whose stated floor is
 *   exact, cached, and the figures Liddie stated in its own refusals),
 *   always in the invoice currency. A coin certainly below its minimum is disabled before the
 *   click and shows "Minimum <amount> <currency>"; when every coin is below, the payer is told so.
 *   The figure is the one in the invoice currency when known, else Liddie's own USD minimum
 *   for that coin (core MinimumHint::quote(): "Minimum 25.00 USD"), never a converted one.
 *
 * Then:
 * - The merchant offers several coins: the payer picks one first (a GET form back to the
 *   same FOSSBilling payment page), then the payment is created for that coin.
 * - One coin, or none (the payer chooses on the Liddie checkout): the payment is created at once.
 * - A payment already started for the invoice is reused (idempotency key derived from the
 *   invoice). If the payer picks another coin while an unfunded payment is open, the page
 *   first asks to confirm (a deposit may already be on its way): only the confirm link,
 *   which carries a token bound to the invoice, the open payment and the new coin, cancels
 *   the open payment. A plain GET (a prefetcher, a forwarded link) never cancels anything.
 * - The payer coming back from the Liddie checkout lands on this page (returnUrl(), marker
 *   liddie_return=1), not on the bare invoice: the payment is read back once per cooldown,
 *   then the page states the payment state with the core sentence, from that one read (the
 *   PaymentReadRecorder keeps what the core read, so the page never reads it again). A partial payment
 *   continues with what was received and what remains; an expired or cancelled one says
 *   so above the picker (or above a link to pay again), and never starts a payment by itself.
 *   Pending, underpaid or in-review payments show their sentence and no payment step.
 * - When that read fails (core ReturnView::$readFailed), the page shows the last STORED state
 *   (lastConfirmedView()): Partially paid, Underpaid, Under review, Expired or Cancelled as
 *   stored (never the generic "being confirmed" for an invoice whose payment ended), with the
 *   core notice that it is the last confirmed status and, for Partially paid and Underpaid, the
 *   last confirmed Received / Remaining. It never offers a payment step
 *   (ReturnView::mayOfferPayment() is false) and its sentence promises none (_CHECK_AGAIN), and
 *   a stored Underpaid is never replaced by the generic Under review of the hold. A return
 *   within the cooldown after a failed read reads nothing and shows the same view
 *   (ReturnReadOutcome keeps the failed read until a read succeeds).
 * - The plain link whose latest payment cannot be read (unknown to Liddie, network) shows that
 *   view too, not the picker: the core reads the latest payment before starting one, so a pick
 *   would only be refused.
 * - An invoice held for review, or with a payment that ended (expired, cancelled, failed) after
 *   money was received, never offers a payment step on any path (return or plain link): it shows
 *   the Underpaid (or Under review) status with the core sentence and the Received / Remaining
 *   figures, from the stored records alone when Liddie cannot be read (moneyReceivedView()).
 * - The plain link after an expired or cancelled payment read live shows that sentence above the picker.
 * - A refusal is shown as a clear, safe message; a below-minimum refusal quotes the minimum
 *   Liddie stated in the invoice currency, else Liddie's own USD figure (MinimumHint::quote(),
 *   never a figure converted at a guessed rate), teaches the
 *   prefetch (rememberRefusal(): the figure, or a short mark on that total when no usable
 *   figure came back; a fresh lower list overrides both), and leaves the other coins to pick. A refusal caused by the store's setup
 *   (display currency, key) is also recorded for the admin page.
 */
final class CheckoutFlow
{
    /** Open statuses in which nothing was received: the payment may be replaced. */
    private const UNFUNDED = ['AWAITING_CURRENCY', 'WAITING'];

    /** Open statuses in which money already arrived: the payer continues that payment. */
    private const FUNDED_OPEN = ['CONFIRMING', 'CONFIRMED', 'PARTIALLY_PAID', 'SENDING', 'SWEEP_QUEUED', 'SWEEPING'];

    /** Refusals that every other coin would get too: the picker is not offered again. */
    private const STORE_LEVEL = [
        PaymentCreationFailed::NOT_CONFIGURED,
        PaymentCreationFailed::CONFIGURATION,
        PaymentCreationFailed::UNSUPPORTED_CURRENCY,
        PaymentCreationFailed::INVALID_AMOUNT,
        PaymentCreationFailed::ORDER_NOT_FOUND,
        PaymentCreationFailed::ORDER_NOT_PAYABLE,
        PaymentCreationFailed::ORDER_CHANGED,
    ];

    /**
     * The tone of a refusal the payer resolves by choosing another payment method (below the
     * minimum, a currency Liddie does not take): the same warning alert for both, so the
     * payer reads one style for one kind of refusal. Store-level failures stay 'danger'.
     */
    private const PAYER_ACTION_TONE = 'warning';

    /** How long a display-currency refusal is trusted to refuse that invoice currency locally. */
    public const CURRENCY_REFUSAL_SECONDS = 900;

    /** Query marker of the return from the Liddie checkout (returnUrl()). */
    public const RETURN_MARKER = 'liddie_return';

    /** A partial-payment figure (display only): at most 12 integer digits and 18 decimals, as OpenCart's PaymentFigures. */
    private const FIGURE = '/^\d{1,12}(\.\d{1,18})?$/D';

    /** @var array<array-key, array<array-key, mixed>> Payments read back during this request (display reuse only). */
    private array $read = [];

    public function __construct(private readonly LiddieGateway $gateway)
    {
    }

    /**
     * @param bool $acceptNewPayments False when the Liddie module (the scheduled payment check) is
     *     not active: no payment is started, because a lost webhook would never be applied.
     * @param bool $returned True when the payer came back from the Liddie checkout (RETURN_MARKER).
     */
    public function view(int $invoiceId, ?string $requestedCoin, CheckoutUrls $urls, ?string $switchToken = null, bool $acceptNewPayments = true, bool $returned = false): CheckoutView
    {
        // Only reads of this request are reused (a gateway may outlive one page in a long process).
        $this->gateway->readBacks()->reset();
        $invoice = $this->gateway->billing()->invoice($invoiceId);
        if ($invoice === null) {
            return self::refused(PaymentCreationFailed::ORDER_NOT_FOUND, Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::ORDER_NOT_FOUND, 'not found')));
        }
        $returnView = null;
        if ($returned && $invoice->isUnpaid()) {
            $returnView = $this->readBackOnReturn($invoiceId);
            // The read-back may just have paid the invoice.
            $invoice = $this->gateway->billing()->invoice($invoiceId) ?? $invoice;
        }
        $returnedStatus = $returnView?->status;
        $closed = $this->closedInvoice($invoice);
        if ($closed !== null) {
            return $closed;
        }
        if ($returnView !== null && $returnView->readFailed) {
            // Liddie could not be read: the stored state, never a guess and never a payment step.
            return $this->lastConfirmedView($invoiceId, $this->gateway->orders()->find((string) $invoiceId), $returnView);
        }
        // Money already arrived on a payment that ended, or the invoice is held: never a new
        // payment for the full total (the payer could pay twice). Decided before anything else.
        if ($returnedStatus !== CustomerStatus::Processing) {
            $held = $this->moneyReceivedView($invoiceId, $this->gateway->orders()->find((string) $invoiceId));
            if ($held !== null) {
                return $held;
            }
        }
        if (!$acceptNewPayments) {
            $this->gateway->logger()->log('warning', 'Checkout: the Liddie module is not active, so no payment is started (activate it under Extensions)', ['invoiceId' => $invoiceId]);

            return self::refused(PaymentCreationFailed::NOT_CONFIGURED, Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::NOT_CONFIGURED, 'module inactive')));
        }
        $currencyRefusal = $this->currencyRefusal($invoice);
        if ($currencyRefusal !== null) {
            return $currencyRefusal;
        }

        $coins = $this->gateway->config()->payCurrencies;
        $order = $this->gateway->orders()->find((string) $invoiceId);
        $paymentIdsBefore = $order->paymentIds ?? [];

        // Back from the Liddie checkout: the payment state decides what the page offers.
        $stateNotice = null;
        $closedPayment = null;
        switch ($returnedStatus) {
            case CustomerStatus::Processing:
            case CustomerStatus::Underpaid:
            case CustomerStatus::UnderReview:
                return new CheckoutView(CheckoutView::STATUS, [], null, Text::forStatus($returnedStatus, false), $returnedStatus === CustomerStatus::Processing ? 'info' : 'warning', label: Text::statusLabel($returnedStatus));
            case CustomerStatus::Expired:
            case CustomerStatus::Cancelled:
                $closedPayment = $returnedStatus;
                break;
            case CustomerStatus::AwaitingPayment:
                // Shown above the coin picker or Continue to payment: the Liddie checkout is on this page.
                $stateNotice = Text::forStatus($returnedStatus, true);
                break;
            case CustomerStatus::PartiallyPaid:
                // Continue the payment from the core's own read: no second Liddie read.
                $continued = $this->continueReturnedPartialPayment($invoiceId, $order, $coins);
                if ($continued !== null) {
                    return $continued;
                }
                break;
            default:
                break;
        }
        if ($closedPayment !== null && \count($coins) <= 1) {
            // Never start a new payment from the return itself: the payer chooses to pay again.
            return new CheckoutView(CheckoutView::PAY_AGAIN, [], null, Text::forStatus($closedPayment, true), 'warning', label: Text::statusLabel($closedPayment));
        }
        // With a payment already attached, the payer may be resuming it: the minimums are only
        // shown, never enforced locally (Liddie decides; a funded payment is never blocked).
        $enforce = $paymentIdsBefore === [];
        $minimums = $this->minimumHints($coins, $invoice);
        $blocked = $enforce ? array_values(array_filter($coins, static fn (string $c): bool => $minimums[$c]->isDisabled())) : [];

        if (\count($coins) > 1 && \count($blocked) === \count($coins)) {
            if ($requestedCoin !== null && isset($minimums[$requestedCoin])) {
                // A coin was asked for (?currency=): its own sentence and the figure Liddie stated for it.
                $quote = $minimums[$requestedCoin]->quote();

                return self::refused(PaymentCreationFailed::BELOW_MINIMUM, Text::belowMinimum($quote['amount'] ?? null, $quote['currency'] ?? null, true, $requestedCoin), self::PAYER_ACTION_TONE);
            }
            [$amount, $currency] = self::lowest($minimums, $this->gateway->minimums()->assess(null, $invoice->currency, $invoice->total));

            // No coin is chosen: every offered coin is below, so the sentence says "to pay with crypto".
            return self::refused(PaymentCreationFailed::BELOW_MINIMUM, Text::belowMinimum($amount, $currency, true, null), self::PAYER_ACTION_TONE);
        }

        $selected = null;
        if (\count($coins) === 1) {
            $selected = $coins[0];
        } elseif ($requestedCoin !== null && \in_array($requestedCoin, $coins, true)) {
            $selected = $requestedCoin;
        }
        if (\count($coins) > 1 && $selected === null) {
            // The plain invoice link carries no coin. When the invoice already has an open
            // payment, it decides: money already arriving continues that payment (with the
            // partial-payment notice), an unfunded one preselects its coin in the picker.
            // A payment that expired or was cancelled is named above the picker.
            $open = null;
            if ($closedPayment === null && $order !== null && $order->state->canBecomePaid()) {
                try {
                    $open = $this->openPayment($order->latestPaymentId());
                } catch (ApiFailure $e) {
                    // The latest payment cannot be read (unknown to Liddie, network, edge): the core
                    // reads it before starting a payment, so a pick would only be refused. The last
                    // confirmed view instead of a picker that leads nowhere.
                    $this->gateway->logger()->log('info', 'Checkout: could not read the latest payment back; showing the last confirmed status, no payment step', ['invoiceId' => $invoiceId, 'kind' => $e->kind->value]);

                    return $this->lastConfirmedView($invoiceId, $order, $this->storedReadFailedView($invoiceId, $order));
                }
            }
            if ($open !== null && $open['funded'] && \in_array($open['currency'], $coins, true)) {
                $selected = $open['currency'];
            } else {
                $preselect = $open !== null && \in_array($open['currency'], $coins, true) ? $open['currency'] : null;
                $closedPayment ??= $open === null && $order !== null ? $this->closedPaymentStatus($invoiceId, $order) : null;
                $message = $closedPayment !== null ? Text::forStatus($closedPayment, true) : $stateNotice;

                return new CheckoutView(CheckoutView::CHOOSE, $coins, $preselect, $message, $closedPayment !== null ? 'warning' : ($message !== null ? 'info' : null), null, false, null, null, null, $minimums, null, $blocked, label: $closedPayment !== null ? Text::statusLabel($closedPayment) : null);
            }
        }

        // Certainly below the minimum: refused here, without a Liddie request.
        $local = $selected !== null ? ($minimums[$selected] ?? null) : ($enforce ? $this->gateway->minimums()->assess(null, $invoice->currency, $invoice->total) : null);
        if ($enforce && $local !== null && $local->isDisabled()) {
            $this->gateway->logger()->log('info', 'Checkout: the invoice total is below the minimum payment; no payment was requested', ['invoiceId' => $invoiceId, 'payCurrency' => $selected ?? 'any']);
            $alternatives = \count($coins) > 1;
            $quote = $local->quote();

            return new CheckoutView(CheckoutView::REFUSED, $alternatives ? $coins : [], $selected, Text::belowMinimum($quote['amount'] ?? null, $quote['currency'] ?? null, true, $selected), self::PAYER_ACTION_TONE, null, false, PaymentCreationFailed::BELOW_MINIMUM, null, null, $minimums, null, $blocked);
        }


        try {
            if ($selected !== null && \count($coins) > 1) {
                $open = $this->unfundedPaymentInOtherCoin($invoiceId, $selected);
                if ($open !== null) {
                    $expected = self::switchToken($invoice->hash, $invoiceId, $open['paymentId'], $selected);
                    if ($switchToken === null || !hash_equals($expected, $switchToken)) {
                        return new CheckoutView(CheckoutView::CONFIRM_SWITCH, $coins, $selected, Text::switchWarning($open['currency']), 'warning', null, false, null, $open['currency'], $expected);
                    }
                    $this->gateway->api()->cancelPayment($open['paymentId']);
                    $this->gateway->logger()->log('info', 'Checkout: the payer confirmed another currency; cancelled the unfunded payment', ['invoiceId' => $invoiceId, 'paymentId' => $open['paymentId']]);
                }
            }
            $result = $this->gateway->core($selected)->paymentCreator()->start((string) $invoiceId, $urls);
        } catch (PaymentCreationFailed $e) {
            if ($e->reason === PaymentCreationFailed::ORDER_NOT_PAYABLE) {
                // The core refuses a new attempt once any attempt received money: show that state.
                $held = $this->moneyReceivedView($invoiceId, $this->gateway->orders()->find((string) $invoiceId));
                if ($held !== null) {
                    return $held;
                }
            }

            return $this->creationRefused($e, $invoice, $coins, $selected, $minimums, $blocked, $enforce);
        } catch (ApiFailure $e) {
            $this->gateway->logger()->log('warning', 'Checkout: could not check the existing payment: ' . $e->getMessage(), ['invoiceId' => $invoiceId, 'kind' => $e->kind->value]);

            return new CheckoutView(CheckoutView::REFUSED, $coins, $selected, Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::TEMPORARY, 'temporary')), 'danger', null, false, PaymentCreationFailed::TEMPORARY, null, null, $minimums, null, $blocked);
        }

        if ($result->checkoutUrl !== null) {
            if (!$result->reused) {
                $this->alerts()->recordCreated($invoice->currency);
            }

            // The core may keep the payer on a funded payment in another coin: show the coin really used.
            $used = $result->payCurrency !== null && \in_array($result->payCurrency, $coins, true) ? $result->payCurrency : $selected;
            $notice = null;
            $figures = [];
            if ($result->reused) {
                [$notice, $figures] = $this->partialNotice($invoiceId, $result->paymentId, $used) ?? [null, []];
            } elseif ($paymentIdsBefore !== [] && $switchToken === null) {
                // A new payment replaced one that expired or was cancelled: the payer must not
                // pay the old address, so say so and do not redirect automatically.
                $notice = Text::previousPaymentClosed();
            }
            $notice ??= $stateNotice;

            return new CheckoutView(CheckoutView::REDIRECT, $coins, $used, null, null, $result->checkoutUrl, $result->reused, null, null, null, [], $notice, [], $figures);
        }
        $outcome = $result->settledOutcome ?? Outcome::Pending;
        if ($outcome === Outcome::Underpaid || $outcome === Outcome::Review) {
            // The core applied an ended attempt that received money instead of starting a new
            // one (CheckoutResult::alreadySettled): the Underpaid / Under review view, no pay link.
            $held = $this->moneyReceivedView($invoiceId, $this->gateway->orders()->find((string) $invoiceId));
            $status = CustomerStatus::fromOutcome($outcome);

            return $held ?? new CheckoutView(CheckoutView::STATUS, [], null, Text::forStatus($status, false), 'warning', label: Text::statusLabel($status));
        }
        $status = CustomerStatus::fromOutcome($outcome);

        return new CheckoutView(CheckoutView::STATUS, [], $selected, Text::forStatus($status, false), $outcome === Outcome::Fulfil ? 'success' : 'info', label: Text::statusLabel($status));
    }

    /**
     * The URL Liddie sends the payer back to (both after paying and after leaving the
     * checkout): this payment page with the return marker, so the payer reads the state of
     * the payment instead of a bare "Unpaid" invoice. Not FOSSBilling's ipn.php, which
     * records a transaction for every request it receives.
     */
    public static function returnUrl(string $paymentPageUrl): string
    {
        return $paymentPageUrl . (str_contains($paymentPageUrl, '?') ? '&' : '?') . self::RETURN_MARKER . '=1';
    }

    /**
     * The payer is back from the Liddie checkout: read the payment back (at most once per
     * cooldown, the same budget as the IPN return), else the state recorded locally. Null
     * when the invoice has no Liddie payment.
     */
    private function readBackOnReturn(int $invoiceId): ?ReturnView
    {
        $orders = $this->gateway->orders();
        $order = $orders->find((string) $invoiceId);
        if ($order === null || $order->paymentIds === []) {
            return null;
        }
        $outcome = $this->readOutcome();
        if (!$orders->claimReturnCheck($invoiceId, IpnProcessor::RETURN_COOLDOWN_SECONDS)) {
            // Throttled: within the cooldown the last read's outcome stands. After a failed read
            // (a reload, "check again") the page keeps the last-confirmed view and offers nothing.
            if ($outcome->lastFailed($invoiceId)) {
                return $this->storedReadFailedView($invoiceId, $order);
            }

            // After a successful read: the state the adapter recorded (the regular path continues).
            return new ReturnView($this->localStatus($invoiceId, $order), false, null);
        }
        // The recorder keeps what the core reads here, so the page states this very payment
        // without reading it again (one return, one Liddie read).
        $view = $this->gateway->core()->returnHandler()->view((string) $invoiceId);
        // Liddie not knowing the latest payment is a failed read in the core itself (d46136f).
        $outcome->remember($invoiceId, $view->readFailed);
        $this->gateway->logger()->log('info', 'Return page: the payer came back from the Liddie checkout; payment read back', ['invoiceId' => $invoiceId, 'status' => $view->status->value, 'readFailed' => $view->readFailed]);

        return $view;
    }

    private function readOutcome(): ReturnReadOutcome
    {
        return new ReturnReadOutcome($this->gateway->events(), $this->gateway->logger());
    }

    /**
     * A failed read without a new request (within the cooldown after one, or when the plain link
     * cannot read the latest payment): the core's last confirmed snapshot of the latest payment;
     * lastConfirmedView() completes the status from it and the adapter's records (storedStatus()).
     */
    private function storedReadFailedView(int $invoiceId, Order $order): ReturnView
    {
        $latest = $order->latestPaymentId();

        return new ReturnView(CustomerStatus::Processing, true, $latest === null ? null : $this->snapshotOf($invoiceId, $latest));
    }

    /**
     * Liddie could not be read on the return (core ReturnView::$readFailed): the stored state
     * with the core notice that it is the last confirmed one, no payment step at all and a
     * sentence that promises none. For Underpaid and Partially paid, the last confirmed Received / Remaining (the core snapshot, the partial-payment
     * notes and the marker of this invoice; the larger received figure wins).
     */
    private function lastConfirmedView(int $invoiceId, ?Order $order, ReturnView $view): CheckoutView
    {
        $status = $order === null ? $view->status : $this->storedStatus($invoiceId, $order, $view->status, $view->lastConfirmed);
        $figures = [];
        $latest = $order?->latestPaymentId();
        if (\in_array($status, [CustomerStatus::Underpaid, CustomerStatus::PartiallyPaid], true) && $latest !== null) {
            try {
                $keys = $this->gateway->events()->keysForInvoice($invoiceId);
            } catch (\Throwable $e) {
                $this->gateway->logger()->log('warning', 'Return page: could not read the recorded notes of the invoice', ['invoiceId' => $invoiceId, 'exception' => $e::class]);
                $keys = [];
            }
            $figures = $this->receivedFigures($invoiceId, $latest, $keys, null, $view->lastConfirmed);
        }
        $this->gateway->logger()->log('info', 'Return page: Liddie could not be read; showing the last confirmed status, no payment step', ['invoiceId' => $invoiceId, 'status' => $status->value]);

        return new CheckoutView(
            CheckoutView::STATUS,
            [],
            null,
            // No payment step on this view: the sentence promises none ("Please check again").
            Text::forStatus($status, false, false),
            $status === CustomerStatus::Processing ? 'info' : 'warning',
            figures: $figures,
            label: Text::statusLabel($status),
            note: Text::lastConfirmed(),
        );
    }

    /**
     * The stored status after a failed read: the core's (ReturnHandler, from the order state and
     * the snapshot), completed with what the adapter itself recorded (Dashboard::paymentStatus()
     * over the core notes of the invoice). A stored Underpaid always wins over the generic Under
     * review of a hold or an open Processing. A view built without the core (within the return
     * cooldown after a failed read, or the plain link that could not read the latest payment)
     * arrives as Processing and takes the snapshot's word as the core would (Underpaid, Under
     * review, Partially paid; Paid reads Under review). An invoice without such a word reads its
     * recorded end (Under review, Expired, Cancelled, from the notes, else from the snapshot;
     * Underpaid when any payment of the invoice received money). When those records cannot be
     * read, the given status stands.
     */
    private function storedStatus(int $invoiceId, Order $order, CustomerStatus $status, ?PaymentSnapshot $snapshot = null): CustomerStatus
    {
        if ($status === CustomerStatus::Paid || $status === CustomerStatus::Underpaid) {
            return $status;
        }
        try {
            $local = $this->localStatus($invoiceId, $order);
            $keys = $this->gateway->events()->keysForInvoice($invoiceId);
        } catch (\Throwable $e) {
            $this->gateway->logger()->log('warning', 'Return page: could not read the recorded state of the invoice', ['invoiceId' => $invoiceId, 'exception' => $e::class]);

            return $status;
        }
        if ($local === CustomerStatus::Underpaid) {
            return CustomerStatus::Underpaid;
        }
        if ($status !== CustomerStatus::Processing) {
            return $status;
        }
        $stored = $snapshot?->status;
        if (\in_array($stored, [CustomerStatus::Underpaid, CustomerStatus::UnderReview, CustomerStatus::PartiallyPaid], true)) {
            return $stored;
        }
        if ($stored === CustomerStatus::Paid) {
            // A snapshot never claims Paid: only the invoice's own paid state does.
            return CustomerStatus::UnderReview;
        }
        $moneyRecorded = array_filter($order->paymentIds, static fn (string $id): bool => self::recorded($invoiceId, $id, $keys, self::MONEY_KEYS)) !== [];
        $ended = match (true) {
            $local === CustomerStatus::Expired, $local === CustomerStatus::Cancelled => $local,
            $stored === CustomerStatus::Expired, $stored === CustomerStatus::Cancelled => $stored,
            default => null,
        };

        return match (true) {
            $local === CustomerStatus::UnderReview => CustomerStatus::UnderReview,
            $ended !== null => $moneyRecorded ? CustomerStatus::Underpaid : $ended,
            default => CustomerStatus::Processing,
        };
    }

    /**
     * Back from the Liddie checkout with part of the amount received: continue that payment
     * from the read the core just made (the recorder), with what was received and what
     * remains, without reading it again and without starting or cancelling anything. Null
     * when that read is missing or odd (another id, another status, a coin not offered, no
     * usable checkout link): the page then takes the regular path.
     *
     * The core reports a PARTIALLY_PAID payment that does not match the invoice as under
     * review; the binding is still checked again here with the core's PaymentBinding.
     *
     * @param list<string> $coins
     */
    private function continueReturnedPartialPayment(int $invoiceId, ?Order $order, array $coins): ?CheckoutView
    {
        $latest = $order?->latestPaymentId();
        $payment = $latest === null ? null : $this->gateway->readBacks()->payment($latest);
        if ($order === null || $latest === null || $payment === null || ($payment['status'] ?? null) !== 'PARTIALLY_PAID') {
            return null;
        }
        // Checked again here with the core's own rule rather than inferred from the status.
        if (PaymentBinding::mismatch($order, $latest, self::stringKeyed($payment), $this->gateway->storeId()) !== null) {
            return null;
        }
        $coin = \is_string($payment['currency'] ?? null) && CoinCatalogue::isKnown($payment['currency']) ? $payment['currency'] : null;
        if ($coin === null || ($coins !== [] && !\in_array($coin, $coins, true))) {
            return null;
        }
        try {
            $url = $this->gateway->api()->checkoutUrl($payment['invoiceUrl'] ?? null);
        } catch (ApiFailure) {
            return null;
        }
        if ($url === null) {
            return null;
        }
        $this->read[$latest] = $payment;
        $used = \in_array($coin, $coins, true) ? $coin : null;

        [$notice, $figures] = $this->partialNotice($invoiceId, $latest, $used) ?? [null, []];

        return new CheckoutView(CheckoutView::REDIRECT, $coins, $used, null, null, $url, true, null, null, null, [], $notice, [], $figures);
    }

    /** Core note and marker keys that prove a payment received money (liddie:<invoice>:<kind>:<payment>...). */
    private const MONEY_KEYS = ['received', 'partial', 'underpaid'];

    /**
     * The status view of an invoice whose money must not be asked for again: a payment of the
     * invoice ended (EXPIRED, CANCELLED or FAILED) after money was received, or the invoice is
     * held for review. Null when the payment step may be shown.
     *
     * Zero-trust: money counts as received when the core recorded it for that payment (the
     * durable marker "received", a partial-payment note, an underpaid hold) OR the read of this
     * request shows a positive amount. A later read that says "0" or omits the amount never
     * clears it. The latest payment still open (any open status) is continued by the regular
     * path (the core reuses it, it never starts a new one); an earlier payment with money is
     * never open any more (the core only starts a new payment once the latest one closed). When
     * the state of the latest payment with money cannot be told, nothing is offered.
     */
    private function moneyReceivedView(int $invoiceId, ?Order $order): ?CheckoutView
    {
        if ($order === null || $order->paymentIds === []) {
            return null;
        }
        $keys = $this->gateway->events()->keysForInvoice($invoiceId);
        $held = $order->state === OrderState::OnHold;
        $latest = $order->latestPaymentId();
        foreach (array_reverse($order->paymentIds) as $paymentId) {
            $read = $this->knownRead($paymentId);
            if (!self::recorded($invoiceId, $paymentId, $keys, self::MONEY_KEYS) && !self::showsMoney($read)) {
                continue;
            }
            if ($paymentId === $latest && !$held) {
                $status = $this->statusOf($invoiceId, $paymentId, $keys, $read);
                if ($status === null) {
                    $this->gateway->logger()->log('warning', 'Checkout: a payment of this invoice received money and its state could not be read; no payment step is offered', ['invoiceId' => $invoiceId, 'paymentId' => $paymentId]);

                    return self::refused(PaymentCreationFailed::TEMPORARY, Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::TEMPORARY, 'temporary')));
                }
                if (\in_array($status, [...self::UNFUNDED, ...self::FUNDED_OPEN], true)) {
                    // Still open: continued by the regular path, never replaced.
                    continue;
                }
            }

            return $this->moneyStatusView($invoiceId, $paymentId, $keys);
        }
        if (!$held) {
            return null;
        }
        $this->gateway->logger()->log('info', 'Checkout: the invoice is held for review; no payment step is offered', ['invoiceId' => $invoiceId]);

        return new CheckoutView(CheckoutView::STATUS, [], null, Text::forStatus(CustomerStatus::UnderReview, false), 'warning', label: Text::statusLabel(CustomerStatus::UnderReview));
    }

    /**
     * The Underpaid (or Under review) view of a payment that received money: the core status
     * word, the core sentence (invoice context) and, for Underpaid, the Received and Remaining
     * figures when they can be shown truthfully.
     *
     * @param list<string> $keys
     */
    private function moneyStatusView(int $invoiceId, string $paymentId, array $keys): CheckoutView
    {
        $payment = $this->knownRead($paymentId);
        if ($payment === null) {
            try {
                $payment = self::sameId($this->payment($paymentId), $paymentId);
            } catch (ApiFailure $e) {
                $this->gateway->logger()->log('info', 'Checkout: could not read the payment that received money; showing the amount recorded', ['invoiceId' => $invoiceId, 'kind' => $e->kind->value]);
            }
        }
        // The read is checked with the core rule; a held underpaid payment stays Underpaid even
        // when the read lost the amount (stale "0", missing field).
        $decision = $payment === null ? null : ReadBackDecision::endedWithMoney(self::stringKeyed($payment), true);
        // Without a read, the last confirmed state (core snapshot of this payment) completes the
        // figures; it says Under review only when nothing recorded the payment as Underpaid.
        $snapshot = $payment === null ? $this->snapshotOf($invoiceId, $paymentId) : null;
        $status = match (true) {
            $decision !== null => $decision->outcome === Outcome::Review ? CustomerStatus::UnderReview : CustomerStatus::Underpaid,
            $snapshot?->status === CustomerStatus::UnderReview && !self::recorded($invoiceId, $paymentId, $keys, ['underpaid']) => CustomerStatus::UnderReview,
            default => CustomerStatus::Underpaid,
        };
        $figures = $status === CustomerStatus::Underpaid ? $this->receivedFigures($invoiceId, $paymentId, $keys, $payment, $snapshot) : [];
        $this->gateway->logger()->log('info', 'Checkout: a payment of this invoice received money and ended; no new payment is offered', ['invoiceId' => $invoiceId, 'paymentId' => $paymentId, 'status' => $status->value]);

        return new CheckoutView(CheckoutView::STATUS, [], null, Text::forStatus($status, false), 'warning', figures: $figures, label: Text::statusLabel($status), note: $payment === null ? Text::lastConfirmed() : null);
    }

    /** The core's last confirmed state of $paymentId (the invoice's latest payment), or null. Never throws. */
    private function snapshotOf(int $invoiceId, string $paymentId): ?PaymentSnapshot
    {
        try {
            $snapshot = $this->gateway->core()->lastConfirmedPayment((string) $invoiceId);
        } catch (\Throwable $e) {
            $this->gateway->logger()->log('warning', 'Checkout: could not read the last confirmed payment state', ['invoiceId' => $invoiceId, 'exception' => $e::class]);

            return null;
        }

        return $snapshot !== null && $snapshot->paymentId === $paymentId ? $snapshot : null;
    }

    /**
     * Received and Remaining of a payment that received money: the largest positive received
     * amount among the read, the partial-payment notes and the last confirmed snapshot of that
     * payment (a later read that lost the amount never lowers it); Remaining only when the
     * requested amount is known and larger. The coin and the requested amount come from the
     * read, else from the snapshot (when Liddie cannot be read), else the coin is $knownCoin (the
     * coin the page continues; a snapshot in another coin is then ignored). No rows without a known coin or
     * a usable received figure, and none when the received figure reaches the requested one (a
     * contradiction is never printed as a balance).
     *
     * @param list<string> $keys
     * @param array<array-key, mixed>|null $payment
     * @return list<array{0: string, 1: string}>
     */
    private function receivedFigures(int $invoiceId, string $paymentId, array $keys, ?array $payment, ?PaymentSnapshot $snapshot = null, ?string $knownCoin = null): array
    {
        $snapshot = $snapshot !== null && $snapshot->paymentId === $paymentId ? $snapshot : null;
        if ($knownCoin !== null && $snapshot?->coin !== null && $snapshot->coin !== $knownCoin) {
            $snapshot = null;
        }
        $coin = $payment !== null ? ($payment['currency'] ?? null) : ($snapshot->coin ?? $knownCoin);
        $coin = \is_string($coin) && CoinCatalogue::isKnown($coin) ? $coin : null;
        if ($coin === null || ($payment !== null && $snapshot !== null && $snapshot->coin !== null && $snapshot->coin !== $coin)) {
            // A snapshot in another coin than the read is never mixed into its figures.
            $snapshot = null;
        }
        if ($coin === null) {
            return [];
        }
        $requested = self::figure($payment !== null ? Decimal::field($payment, 'amount') : null) ?? self::figure($snapshot?->requested);
        $received = self::figure($payment !== null ? Decimal::field($payment, 'amountPaid') : null);
        if ($received !== null && !Decimal::isPositive($received)) {
            $received = null;
        }
        $stored = self::figure($snapshot?->received);
        if ($stored !== null && Decimal::isPositive($stored) && ($received === null || Decimal::compare($stored, $received) > 0)) {
            $received = $stored;
        }
        $prefix = 'liddie:' . $invoiceId . ':partial:' . $paymentId . ':';
        foreach ($keys as $key) {
            $amount = self::figure(str_starts_with($key, $prefix) ? substr($key, \strlen($prefix)) : '');
            if ($amount !== null && Decimal::isPositive($amount) && ($received === null || Decimal::compare($amount, $received) > 0)) {
                $received = $amount;
            }
        }
        if ($received === null || ($requested !== null && Decimal::compare($received, $requested) >= 0)) {
            return [];
        }
        $due = $requested !== null ? Decimal::subtract($requested, $received) : null;

        return Text::partialFigures($received, $due, $coin);
    }

    /**
     * The status of a payment: from the read of this request, else from the core's recorded
     * end (expired / cancelled note), else read back from Liddie. Null when it cannot be told.
     *
     * @param list<string> $keys
     * @param array<array-key, mixed>|null $read
     */
    private function statusOf(int $invoiceId, string $paymentId, array $keys, ?array $read): ?string
    {
        if (\is_string($read['status'] ?? null)) {
            return $read['status'];
        }
        if (self::recorded($invoiceId, $paymentId, $keys, ['expired'])) {
            return 'EXPIRED';
        }
        if (self::recorded($invoiceId, $paymentId, $keys, ['cancelled'])) {
            return 'CANCELLED';
        }
        try {
            $payment = self::sameId($this->payment($paymentId), $paymentId);
        } catch (ApiFailure $e) {
            $this->gateway->logger()->log('info', 'Checkout: could not read the payment back', ['invoiceId' => $invoiceId, 'kind' => $e->kind->value]);

            return null;
        }

        return \is_string($payment['status'] ?? null) ? $payment['status'] : null;
    }

    /**
     * The read of this request for a payment (the core's, via the recorder, or the page's own),
     * without reading Liddie. Null when there is none or it names another payment.
     *
     * @return array<array-key, mixed>|null
     */
    private function knownRead(string $paymentId): ?array
    {
        $read = $this->read[$paymentId] ?? $this->gateway->readBacks()->payment($paymentId);

        return $read === null ? null : self::sameId($read, $paymentId);
    }

    /**
     * The read when it is this payment (an "_id" naming another one is never used).
     *
     * @param array<array-key, mixed> $payment
     * @return array<array-key, mixed>|null
     */
    private static function sameId(array $payment, string $paymentId): ?array
    {
        return ($payment['_id'] ?? $paymentId) === $paymentId ? $payment : null;
    }

    /** @param array<array-key, mixed>|null $payment */
    private static function showsMoney(?array $payment): bool
    {
        $received = $payment === null ? null : Decimal::field($payment, 'amountPaid');

        return $received !== null && Decimal::isPositive($received);
    }

    /**
     * Whether the core recorded one of $kinds for this payment (keys
     * liddie:<invoice>:<kind>:<payment>[:...]).
     *
     * @param list<string> $keys
     * @param list<string> $kinds
     */
    private static function recorded(int $invoiceId, string $paymentId, array $keys, array $kinds): bool
    {
        $prefix = 'liddie:' . $invoiceId . ':';
        foreach ($keys as $key) {
            $parts = str_starts_with($key, $prefix) ? explode(':', substr($key, \strlen($prefix))) : [];
            if (($parts[1] ?? null) === $paymentId && \in_array($parts[0], $kinds, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A payment of this invoice: read once per request, from the core's read when it made
     * one (the recorder), else from Liddie.
     *
     * @return array<array-key, mixed>
     * @throws ApiFailure
     */
    private function payment(string $paymentId): array
    {
        return $this->read[$paymentId] ??= $this->gateway->readBacks()->payment($paymentId) ?? $this->gateway->api()->getPayment($paymentId);
    }

    /** The state of the latest payment from what the adapter recorded (no Liddie request). */
    private function localStatus(int $invoiceId, Order $order): CustomerStatus
    {
        $row = $this->gateway->orders()->row($invoiceId) ?? [];

        return Dashboard::paymentStatus(
            $invoiceId,
            \is_string($row['state'] ?? null) ? $row['state'] : InvoiceOrderStore::STATE_PENDING,
            $order->latestPaymentId(),
            $this->gateway->events()->keysForInvoice($invoiceId),
            Row::int($row['needs_review'] ?? null) === 1,
        );
    }

    /**
     * Expired or Cancelled when the latest payment of the invoice is closed that way: from
     * the read-back of this request when there is one, else from the recorded outcome.
     */
    private function closedPaymentStatus(int $invoiceId, Order $order): ?CustomerStatus
    {
        $latest = $order->latestPaymentId();
        if ($latest === null) {
            return null;
        }
        $payment = $this->read[$latest] ?? null;
        if ($payment !== null && ($payment['_id'] ?? $latest) === $latest) {
            return match ($payment['status'] ?? null) {
                'EXPIRED' => CustomerStatus::Expired,
                'CANCELLED', 'FAILED' => CustomerStatus::Cancelled,
                default => null,
            };
        }
        $status = $this->localStatus($invoiceId, $order);

        return \in_array($status, [CustomerStatus::Expired, CustomerStatus::Cancelled], true) ? $status : null;
    }

    /**
     * The confirm-switch token. Keyed with the invoice hash (the secret in the payer's link),
     * bound to the open payment and the new coin, so it cannot be guessed, reused for another
     * payment, or replayed after the switch.
     */
    public static function switchToken(string $invoiceHash, int $invoiceId, string $paymentId, string $coin): string
    {
        return substr(hash_hmac('sha256', implode("\x1f", ['liddie-switch', (string) $invoiceId, $paymentId, $coin]), $invoiceHash), 0, 32);
    }

    /**
     * A paid, cancelled or refunded invoice: what to show instead of a payment step. Null when
     * the invoice is still awaiting payment.
     */
    private function closedInvoice(InvoiceSnapshot $invoice): ?CheckoutView
    {
        if ($invoice->status === InvoiceSnapshot::PAID) {
            return new CheckoutView(CheckoutView::STATUS, [], null, Text::forStatus(CustomerStatus::Paid, false), 'success', label: Text::statusLabel(CustomerStatus::Paid));
        }
        if (!$invoice->isUnpaid()) {
            return self::refused(PaymentCreationFailed::ORDER_NOT_PAYABLE, Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::ORDER_NOT_PAYABLE, 'closed')));
        }
        // Liddie verified a payment and the adapter moved the invoice to paid; FOSSBilling is
        // still applying it (the scheduled check finishes it). Never start another payment.
        $row = $this->gateway->orders()->row($invoice->id);
        if (($row['state'] ?? null) === InvoiceOrderStore::STATE_PAID) {
            return new CheckoutView(CheckoutView::STATUS, [], null, Text::forStatus(CustomerStatus::Processing, false), 'info', label: Text::statusLabel(CustomerStatus::Processing));
        }

        return null;
    }

    /** The invoice currency cannot be paid with Liddie: refuse without a request and without the picker. */
    private function currencyRefusal(InvoiceSnapshot $invoice): ?CheckoutView
    {
        $currency = strtoupper($invoice->currency);
        $unsupported = !\in_array($currency, PaymentCreator::SUPPORTED_FIAT, true)
            || $this->alerts()->displayCurrencyRefusing($currency, self::CURRENCY_REFUSAL_SECONDS) !== null;

        return $unsupported
            ? self::refused(PaymentCreationFailed::UNSUPPORTED_CURRENCY, Text::unsupportedCurrency($currency), self::PAYER_ACTION_TONE)
            : null;
    }

    /**
     * @param list<string> $coins
     * @param array<string, MinimumHint> $minimums
     * @param list<string> $blocked
     */
    private function creationRefused(PaymentCreationFailed $e, InvoiceSnapshot $invoice, array $coins, ?string $selected, array $minimums, array $blocked, bool $enforce): CheckoutView
    {
        $this->alerts()->recordCreationFailure($e, $invoice->id, $invoice->currency);
        $reason = self::isDisplayCurrencyRefusal($e) ? PaymentCreationFailed::UNSUPPORTED_CURRENCY : $e->reason;
        if ($reason === PaymentCreationFailed::UNSUPPORTED_CURRENCY) {
            return self::refused($reason, Text::unsupportedCurrency($invoice->currency), self::PAYER_ACTION_TONE);
        }
        if (\in_array($reason, self::STORE_LEVEL, true)) {
            return self::refused($reason, Text::forCreationFailure(new PaymentCreationFailed($reason, 'refused'), $selected));
        }

        $amount = null;
        $currency = null;
        if ($reason === PaymentCreationFailed::BELOW_MINIMUM) {
            // Liddie's own figure in the invoice currency teaches the prefetch: the exact
            // minimum of this coin, and the rate that converts every other published minimum.
            // rememberRefusal() also marks the total as refused when no usable figure could be
            // kept; a fresh list that shows a lower minimum overrides both.
            $this->gateway->minimums()->rememberRefusal($e, $selected, $invoice->currency, $invoice->total);
            $minimums = $this->minimumHints($coins, $invoice);
            if ($enforce) {
                $blocked = array_values(array_unique([...$blocked, ...array_filter($coins, static fn (string $c): bool => $minimums[$c]->isDisabled())]));
            }
            // The figure comes from the prefetch only (one source): the minimum Liddie just stated
            // once the core accepted it, else its estimate in the invoice currency, else Liddie's
            // own USD minimum (MinimumHint::quote()), else none. Never a converted or unchecked number.
            $hint = $selected !== null ? ($minimums[$selected] ?? null) : $this->gateway->minimums()->assess(null, $invoice->currency, $invoice->total);
            $quote = $hint?->quote();
            [$amount, $currency] = [$quote['amount'] ?? null, $quote['currency'] ?? null];
        }
        if ($selected !== null && \in_array($reason, [PaymentCreationFailed::BELOW_MINIMUM, PaymentCreationFailed::REJECTED], true) && !\in_array($selected, $blocked, true)) {
            $blocked[] = $selected;
        }
        $alternatives = \count($coins) > 1 && \count($blocked) < \count($coins);
        $message = Text::forCreationFailure(new PaymentCreationFailed($reason, 'refused', null, null, $e->minimumCertain), $selected, $amount, $currency);

        return new CheckoutView(CheckoutView::REFUSED, $alternatives ? $coins : [], $selected, $message, $reason === PaymentCreationFailed::BELOW_MINIMUM ? self::PAYER_ACTION_TONE : 'danger', null, false, $reason, null, null, $minimums, null, $blocked);
    }

    /**
     * The minimum of every offered coin against the invoice total, in the invoice currency,
     * with one read of the published list (never throws; unknown minimums disable nothing).
     *
     * @param list<string> $coins
     * @return array<string, MinimumHint>
     */
    private function minimumHints(array $coins, InvoiceSnapshot $invoice): array
    {
        return $coins === [] ? [] : $this->gateway->minimums()->assessAll($coins, $invoice->currency, $invoice->total);
    }

    /** Liddie refused the invoice currency because it is not the account's display currency. */
    private static function isDisplayCurrencyRefusal(PaymentCreationFailed $e): bool
    {
        $api = $e->getPrevious();

        return $e->reason === PaymentCreationFailed::CONFIGURATION && $api instanceof ApiFailure && $api->errorCode === 'DISPLAY_CURRENCY_CHANGED';
    }

    /**
     * When the reused payment already received part of the amount: the partial-payment notice
     * with what was received and what is still due. The figures are monotonic
     * (receivedFigures()): the largest received amount among the read of this request, the
     * core's last confirmed snapshot of that payment (which the return read has just been merged
     * into, core ReturnView::figures()) and the partial-payment notes, so a stale read that
     * understates Received never overstates Remaining (the payer could send too much). When
     * Liddie cannot be read, the recorded figures alone. Null for a payment that received
     * nothing, or whose figures contradict each other.
     *
     * @return array{0: string, 1: list<array{0: string, 1: string}>}|null The notice and its figure rows.
     */
    private function partialNotice(int $invoiceId, string $paymentId, ?string $coin): ?array
    {
        if ($coin === null) {
            return null;
        }
        $payment = null;
        try {
            $payment = self::sameId($this->payment($paymentId), $paymentId);
        } catch (ApiFailure $e) {
            $this->gateway->logger()->log('info', 'Checkout: could not read the partial payment back; showing the amount recorded', ['invoiceId' => $invoiceId, 'kind' => $e->kind->value]);
        }
        if ($payment !== null && !self::consistentPartial($payment, $coin)) {
            // A read in another coin, with an unusable figure or with Received at or above the
            // requested amount is never shown: the recorded figures stand alone.
            $payment = null;
        }
        try {
            $keys = $this->gateway->events()->keysForInvoice($invoiceId);
        } catch (\Throwable $e) {
            $this->gateway->logger()->log('warning', 'Checkout: could not read the recorded notes of the invoice', ['invoiceId' => $invoiceId, 'exception' => $e::class]);
            $keys = [];
        }
        $figures = $this->receivedFigures($invoiceId, $paymentId, $keys, $payment, $this->snapshotOf($invoiceId, $paymentId), $coin);

        return $figures === [] ? null : [Text::partiallyPaid(), $figures];
    }

    /**
     * A read of a partial payment the page may print: in $coin, with a usable requested amount
     * and a positive received amount below it.
     *
     * @param array<array-key, mixed> $payment
     */
    private static function consistentPartial(array $payment, string $coin): bool
    {
        $amount = self::figure(Decimal::field($payment, 'amount'));
        $paid = self::figure(Decimal::field($payment, 'amountPaid'));

        return ($payment['currency'] ?? null) === $coin && $amount !== null && $paid !== null && Decimal::isPositive($paid) && Decimal::compare($amount, $paid) > 0;
    }

    /**
     * The latest payment of the invoice, read back, when it is still open: its coin and
     * whether money already arrived. Null when it is closed or odd (the page then shows the
     * picker; nothing is ever started or cancelled here).
     *
     * @return array{currency: string, funded: bool}|null
     * @throws ApiFailure when it cannot be read (the caller shows the last confirmed view)
     */
    private function openPayment(?string $paymentId): ?array
    {
        if ($paymentId === null) {
            return null;
        }
        $payment = $this->payment($paymentId);
        $status = \is_string($payment['status'] ?? null) ? $payment['status'] : '';
        $currency = \is_string($payment['currency'] ?? null) && CoinCatalogue::isKnown($payment['currency']) ? $payment['currency'] : null;
        if ($currency === null || ($payment['_id'] ?? $paymentId) !== $paymentId) {
            return null;
        }
        if (\in_array($status, self::UNFUNDED, true)) {
            return ['currency' => $currency, 'funded' => false];
        }

        return \in_array($status, self::FUNDED_OPEN, true) ? ['currency' => $currency, 'funded' => true] : null;
    }

    /**
     * @param array<array-key, mixed> $payment
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $payment): array
    {
        $out = [];
        foreach ($payment as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * A partial-payment figure within the display cap, normalized; null for anything else (an
     * absurdly long or malformed amount shows no figure rather than a wrong one).
     */
    private static function figure(?string $value): ?string
    {
        return $value !== null && preg_match(self::FIGURE, $value) === 1 ? Decimal::normalize($value) : null;
    }

    /**
     * The minimum to quote when every offered coin is below its minimum ("to pay with crypto"),
     * in the invoice currency. With a figure for every coin: the lowest of them. When a coin has
     * none (Liddie refused this total for it without stating a figure, so its minimum is also
     * above the total), the any-coin figure the core keeps for this total ($anyCoin: the lowest
     * published minimum, or the one Liddie stated with an any-coin refusal) caps the lowest known
     * figure, so the quote is never higher than a minimum the core knows (it is used only when it
     * is above the total too). Without it, the lowest figure Liddie stated for an offered coin is
     * quoted. The comparisons use the figures in the invoice currency only (MinimumHint::$amount):
     * quotes of different coins can be in different currencies. With no figure in the invoice
     * currency at all, the lowest of Liddie's own USD minimums (MinimumHint::quote(), all in USD
     * then) is quoted, the offered coins' first, else the any-coin one. No figure at all: the
     * honest sentence without one.
     *
     * @param array<string, MinimumHint> $minimums
     * @return array{0: ?string, 1: ?string}
     */
    private static function lowest(array $minimums, ?MinimumHint $anyCoin = null): array
    {
        $lowest = null;
        $complete = true;
        foreach ($minimums as $hint) {
            if ($hint->amount === null) {
                $complete = false;
                continue;
            }
            if ($lowest === null || Decimal::compare($hint->amount, $lowest->amount ?? '0') < 0) {
                $lowest = $hint;
            }
        }
        if (!$complete && $anyCoin !== null && $anyCoin->isDisabled() && $anyCoin->amount !== null && ($lowest === null || ($anyCoin->currency === $lowest->currency && Decimal::compare($anyCoin->amount, $lowest->amount ?? '0') < 0))) {
            $lowest = $anyCoin;
        }
        if ($lowest !== null) {
            return [$lowest->amount, $lowest->currency];
        }

        // No figure in the invoice currency: Liddie's own USD minimums, compared only among themselves.
        $usd = self::lowestUsdQuote($minimums);
        if ($usd === null && $anyCoin !== null && $anyCoin->isDisabled()) {
            $usd = self::lowestUsdQuote([$anyCoin]);
        }

        return $usd === null ? [null, null] : [$usd, 'USD'];
    }

    /**
     * The lowest USD figure among the quotes (MinimumHint::quote()) that are in USD; null without one.
     *
     * @param array<array-key, MinimumHint> $hints
     */
    private static function lowestUsdQuote(array $hints): ?string
    {
        $lowest = null;
        foreach ($hints as $hint) {
            $quote = $hint->quote();
            if ($quote === null || $quote['currency'] !== 'USD') {
                continue;
            }
            if ($lowest === null || Decimal::compare($quote['amount'], $lowest) < 0) {
                $lowest = $quote['amount'];
            }
        }

        return $lowest;
    }

    /** @param 'danger'|'warning' $tone */
    private static function refused(string $reason, string $message, string $tone = 'danger'): CheckoutView
    {
        return new CheckoutView(CheckoutView::REFUSED, [], null, $message, $tone, null, false, $reason);
    }

    /**
     * The latest payment of the invoice when it is open, unfunded and in another coin.
     *
     * @return array{paymentId: string, currency: string}|null
     * @throws ApiFailure
     */
    private function unfundedPaymentInOtherCoin(int $invoiceId, string $coin): ?array
    {
        $order = $this->gateway->orders()->find((string) $invoiceId);
        $latest = $order?->latestPaymentId();
        if ($order === null || $latest === null || !$order->state->canBecomePaid()) {
            return null;
        }
        $payment = $this->payment($latest);
        $status = \is_string($payment['status'] ?? null) ? $payment['status'] : '';
        $currency = \is_string($payment['currency'] ?? null) && preg_match('/^[A-Z0-9_]{2,20}$/D', $payment['currency']) === 1 ? $payment['currency'] : null;
        if ($currency === null || $currency === $coin || !\in_array($status, self::UNFUNDED, true)) {
            return null;
        }

        return ['paymentId' => $latest, 'currency' => $currency];
    }

    private function alerts(): StoreAlerts
    {
        return new StoreAlerts($this->gateway->database(), $this->gateway->clock());
    }
}
