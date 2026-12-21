<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * The ONE term table of the Liddie store plugins: every word a plugin shows for a Liddie
 * concept is defined here, once, in English. The four adapters keep their own translation
 * mechanism (gettext, PrestaShop/OpenCart language files, FOSSBilling __trans) but take
 * the English source string from this class, and their tests assert that the literal
 * msgid in their source equals the value returned here, so no plugin can drift to its own
 * wording ("Crypto payment", "Tether USD on Polygon", "Below the minimum").
 *
 * Coin and network names follow the Liddie currency registry (the public currency list of
 * the API, `GET /api/v1/currencies` and `GET /api/v1/min-orders`), in one format for every
 * currency: "SYMBOL (Network)", for example "BTC (Bitcoin)", "ETH (Base)", "USDT (Tron)".
 *
 * Shopper messages stay in CustomerMessages (their msgids are already shipped); this table
 * points at them instead of repeating them, so each sentence still exists exactly once. A
 * key ending in "Invoice" is the invoice-context variant (PayerContext::Invoice) of the key
 * without it; "AnyCoin" is the variant for a payer who picks the coin on Liddie.
 */
final class Terms
{
    /**
     * Default payment method title at checkout. The Liddie marketing site calls the payer's
     * action "Pay with crypto" (its English pages use no other wording) and the API docs name
     * no checkout title, so all four plugins default to this.
     */
    public const PAYMENT_METHOD_TITLE = 'Pay with crypto';

    /** Default payment method description shown under the title at checkout. */
    public const PAYMENT_METHOD_DESCRIPTION = 'Pay with Bitcoin, Ethereum, USDT, USDC and other crypto from your own wallet. You choose the coin and network before you pay.';

    /**
     * The plugin's own name: module, extension and gateway lists, the settings screen heading
     * and merchant notes ("Liddie payment ..."). It is not the payment method shown on orders:
     * each plugin records PAYMENT_METHOD_TITLE (the merchant's checkout title, "Pay with
     * crypto" by default) as the order's payment method (FOSSBilling: as the gateway title),
     * so the payer's order history and the back-office order lists show that title, never this
     * name. PrestaShop included: it stores the checkout title on the order, so its back-office
     * order list and order page read "Pay with crypto", not "Liddie".
     */
    public const PAYMENT_METHOD_NAME = 'Liddie';

    /**
     * What the payer pays in a store (WooCommerce, PrestaShop, OpenCart). Payer sentences use
     * exactly this noun in the order context (PayerContext::Order).
     */
    public const ORDER = 'order';

    /**
     * What the payer pays in a billing system (FOSSBilling). Payer sentences use exactly this
     * noun in the invoice context (PayerContext::Invoice), never "order".
     */
    public const INVOICE = 'invoice';

    /**
     * The crypto asset the payer sends ("BTC (Bitcoin)", "USDT (Tron)"): the label of its
     * field or row (admin order panel, payer figures, settings). Always "Coin", never
     * "Currency" (which is the fiat currency of the order or invoice) or "Cryptocurrency".
     */
    public const COIN = 'Coin';

    /** Label of the coin selector at checkout. */
    public const CHOOSE_COIN = 'Choose a coin';

    /** Admin setting label: the coins the payer may choose from. */
    public const ACCEPTED_COINS = 'Accepted coins';

    /** Admin setting label: the Liddie environment, and its two choices. */
    public const ENVIRONMENT = 'Environment';
    public const ENVIRONMENT_SANDBOX = 'Sandbox (test payments)';
    public const ENVIRONMENT_PRODUCTION = 'Production (real payments)';

    /** The notice shown to the payer while the plugin runs in the sandbox (same sentence as CustomerMessages::TEST_MODE). */
    public const TEST_MODE_NOTICE = CustomerMessages::TEST_MODE;

    /**
     * Minimum order line under a coin: %1$s is the amount (see minimumLine() for the
     * decimals), %2$s the ISO 4217 code. Example: "Minimum 23.00 EUR".
     */
    public const MINIMUM_LINE = 'Minimum %1$s %2$s';

    /**
     * The two figures of a partially paid payment, shown as a small label/value list on the
     * payer's return page and in the admin order panel: what Liddie received so far, and what
     * is still due. One word each, payer and admin alike: never "Still to pay", "Outstanding",
     * "Balance due" or "Amount due".
     */
    public const RECEIVED = 'Received';
    public const REMAINING = 'Remaining';
    /**
     * The amount the payment asked for, the first row above Received and Remaining in the
     * admin order panel (crypto amount and coin). Never "Invoiced", "Amount" or "x of y".
     */
    public const REQUESTED = 'Requested';

    /**
     * The label or badge of an order a person must look at (OrderStore::holdForReview(): the
     * durable review flag), in the admin order panel and order lists. It IS the status word
     * STATUS_UNDER_REVIEW: never "Needs review".
     */
    public const REVIEW_LABEL = self::STATUS_UNDER_REVIEW;

    /**
     * The admin notice (banner) shown while any Liddie order carries the review flag. Built
     * from the same status word; never "Liddie payments need review".
     */
    public const REVIEW_NOTICE = self::PAYMENT_METHOD_NAME . ' payments under review.';

    /**
     * Shown when Liddie cannot be read right now and the status and figures come from the last
     * read the plugin stored (Domain\PaymentSnapshot, Service\ReturnView::$readFailed): the
     * label next to the stored status or above the stored figures ("Last confirmed: Underpaid"),
     * and the admin sentence. Payers read CustomerMessages::STATUS_LAST_CONFIRMED instead.
     */
    public const LAST_CONFIRMED = 'Last confirmed';
    /**
     * Written in place of a figure no read confirmed (a merchant note's Received or Remaining
     * when the read-back gives no usable amount): never "?" and never a guess. Lower case: it
     * stands where a figure would ("Received: not confirmed.").
     */
    public const FIGURE_NOT_CONFIRMED = 'not confirmed';
    public const LAST_CONFIRMED_NOTICE = 'Liddie could not be reached just now. The status and figures shown are the last confirmed ones.';

    /** A coin that cannot be chosen right now (not enabled, no wallet, or no minimum known and refused). */
    public const COIN_UNAVAILABLE = 'Unavailable';

    /** Short order status words (admin order lists, order notes, the return page heading). */
    public const STATUS_PAID = 'Paid';
    public const STATUS_PARTIALLY_PAID = 'Partially paid';
    public const STATUS_UNDERPAID = 'Underpaid';
    public const STATUS_AWAITING_PAYMENT = 'Awaiting payment';
    public const STATUS_CONFIRMING = 'Confirming';
    public const STATUS_UNDER_REVIEW = 'Under review';
    public const STATUS_EXPIRED = 'Expired';
    public const STATUS_CANCELLED = 'Cancelled';
    /**
     * The status word when Liddie has no payment for the order (CustomerStatus::Unknown): the
     * return page heading and the admin label. Payers never read "Unknown".
     */
    public const STATUS_PAYMENT_NOT_FOUND = 'Payment not found';
    /**
     * The heading of an order whose payment Liddie refused because the total is below the
     * minimum (no payment exists, so it has no CustomerStatus): the return page shows it above
     * the below-minimum sentence (CustomerMessages::belowMinimum()), never "Awaiting payment".
     */
    public const STATUS_BELOW_MINIMUM = 'Amount below the minimum';

    /**
     * @deprecated Use STATUS_PAYMENT_NOT_FOUND: statusLabel() no longer returns this word.
     *     Kept only so an adapter not yet adapted still compiles; it will be removed.
     */
    public const STATUS_UNKNOWN = 'Unknown';

    /**
     * Names of the order statuses a platform creates for Liddie orders (PrestaShop creates
     * its own; the others map onto the platform's statuses). Built from the status words, so
     * the back office and the payer read the same word: "Liddie: " names whose status it is
     * among the platform's other ones. One status covers expired and cancelled payments.
     * A partial payment the payer can still complete is "Partially paid"; "Underpaid" is only
     * the final short settlement (the payment ended with less than the total).
     */
    public const ORDER_STATE_AWAITING_PAYMENT = self::PAYMENT_METHOD_NAME . ': ' . self::STATUS_AWAITING_PAYMENT;
    public const ORDER_STATE_PARTIALLY_PAID = self::PAYMENT_METHOD_NAME . ': ' . self::STATUS_PARTIALLY_PAID;
    public const ORDER_STATE_UNDERPAID = self::PAYMENT_METHOD_NAME . ': ' . self::STATUS_UNDERPAID;
    public const ORDER_STATE_UNDER_REVIEW = self::PAYMENT_METHOD_NAME . ': ' . self::STATUS_UNDER_REVIEW;
    public const ORDER_STATE_EXPIRED_OR_CANCELLED = self::PAYMENT_METHOD_NAME . ': ' . self::STATUS_EXPIRED . ' or cancelled';

    /**
     * The payment lifetime setting, in minutes in every plugin (Settings\PaymentLifetime holds
     * the bounds and converts to the API's seconds): label, empty-field placeholder, help
     * text and the error under the field.
     */
    public const PAYMENT_LIFETIME_LABEL = 'Payment lifetime (minutes)';
    public const PAYMENT_LIFETIME_DEFAULT = 'Liddie default';
    public const PAYMENT_LIFETIME_HELP = 'How long the payer has to send the payment, from 1 to 2880 minutes. Leave empty for the Liddie default.';
    public const PAYMENT_LIFETIME_ERROR = 'The payment lifetime must be between 1 and 2880 minutes, or empty for the Liddie default.';

    /** Merchant order notes, written by the core when it applies a settlement. %1$s is always the Liddie payment id. */
    public const NOTE_PAID = 'Liddie payment %1$s settled in full (%2$s %3$s received). The order is marked as paid.';
    public const NOTE_PAID_AGAIN = 'Liddie payment %1$s also settled in full (%2$s %3$s) for this order, which another payment already paid. Review it and refund the payer if it is a duplicate.';
    public const NOTE_PAID_CLOSED_ORDER = 'Liddie payment %1$s settled in full (%2$s %3$s), but the order is no longer awaiting payment, so it was not marked as paid. Review it: ship the order or refund the payer.';
    public const NOTE_REVIEW = 'Liddie payment %1$s needs review: %2$s. The order was not fulfilled automatically.';
    /**
     * A payment that ended with NO received amount reported (a payment that ended after money
     * was received is never a clean end: NOTE_UNDERPAID_ENDED). Two variants each, matching what
     * the payer can do: the order stays open and the payer can start a new payment for it, or
     * the store closed it (Port\ClosesUnpaidOrders, for example OpenCart) and the payer must
     * place a new order. Neither promises a pay-again the plugin does not offer.
     */
    public const NOTE_EXPIRED = 'Liddie payment %1$s expired before it was paid; no received amount was reported. A late deposit can still settle it. The order stays open: the payer can start a new payment for it.';
    public const NOTE_EXPIRED_ORDER_CLOSED = 'Liddie payment %1$s expired before it was paid; no received amount was reported. A late deposit can still settle it. The order is closed: the payer must place a new order.';
    public const NOTE_CANCELLED = 'Liddie payment %1$s was cancelled before it was paid; no received amount was reported. The order stays open: the payer can start a new payment for it.';
    public const NOTE_CANCELLED_ORDER_CLOSED = 'Liddie payment %1$s was cancelled before it was paid; no received amount was reported. The order is closed: the payer must place a new order.';
    /**
     * A partial payment the payer can still complete, in the words of the admin order panel
     * rows (STATUS_PARTIALLY_PAID, REQUESTED, RECEIVED, REMAINING): never "x of y received so
     * far". %2$s, %3$s and %4$s are figures with their coin ("0.4797 LTC"; the bare amount when
     * the read-back names no valid coin, FIGURE_NOT_CONFIRMED when it gives no usable amount).
     * Example: "Liddie payment 6b23... status: Partially paid. Requested: 0.4797 LTC. Received:
     * 0.2398 LTC. Remaining: 0.2399 LTC. The payer can still send the remaining amount."
     */
    public const NOTE_PARTIALLY_PAID = 'Liddie payment %1$s status: ' . self::STATUS_PARTIALLY_PAID . '. '
        . self::REQUESTED . ': %2$s. ' . self::RECEIVED . ': %3$s. ' . self::REMAINING . ': %4$s. '
        . 'The payer can still send the remaining amount.';
    /**
     * A payment that settled with less than it requested, in the same panel words as
     * NOTE_PARTIALLY_PAID: %2$s Requested, %3$s Received, %4$s Remaining, each a figure with its
     * coin (FIGURE_NOT_CONFIRMED when the read-back gives no usable amount). Never "settled underpaid
     * (received x of y)".
     */
    public const NOTE_UNDERPAID = 'Liddie payment %1$s status: ' . self::STATUS_UNDERPAID . '. '
        . self::REQUESTED . ': %2$s. ' . self::RECEIVED . ': %3$s. ' . self::REMAINING . ': %4$s. '
        . 'The order was not fulfilled: review it, then refund the payer or ask for the remaining amount.';
    /**
     * A payment that ended (expired, cancelled or failed) after part of the amount was received.
     * It is never a clean expiry: the order is held as Underpaid and the payer is not offered a
     * new payment for the full total. %5$s is the status word it ended with (STATUS_EXPIRED or
     * STATUS_CANCELLED); %2$s to %4$s as in NOTE_UNDERPAID. Received (and so Remaining) is
     * FIGURE_NOT_CONFIRMED when the read-back no longer reports the amount an earlier read-back
     * showed (stale or missing).
     */
    public const NOTE_UNDERPAID_ENDED = 'Liddie payment %1$s status: ' . self::STATUS_UNDERPAID . ' (%5$s after part of the amount was received). '
        . self::REQUESTED . ': %2$s. ' . self::RECEIVED . ': %3$s. ' . self::REMAINING . ': %4$s. '
        . 'The order was not fulfilled and the payer is not asked to pay the full total again: review it, then refund the payer or ask for the remaining amount.';

    /**
     * Every currency of the Liddie registry: ticker => [symbol, coin name, network, icon file
     * in assets/coins]. Order follows the registry (natives first, then tokens).
     */
    public const COINS = [
        'BTC' => ['BTC', 'Bitcoin', 'Bitcoin', 'btc.svg'],
        'LTC' => ['LTC', 'Litecoin', 'Litecoin', 'ltc.svg'],
        'DOGE' => ['DOGE', 'Dogecoin', 'Dogecoin', 'doge.svg'],
        'DASH' => ['DASH', 'Dash', 'Dash', 'dash.svg'],
        'BCH' => ['BCH', 'Bitcoin Cash', 'Bitcoin Cash', 'bch.svg'],
        'ETH' => ['ETH', 'Ethereum', 'Ethereum', 'eth.svg'],
        'MATIC' => ['MATIC', 'Polygon', 'Polygon', 'matic.svg'],
        'BNB' => ['BNB', 'BNB', 'BNB Smart Chain', 'bnb.svg'],
        'ETH_BASE' => ['ETH', 'Ethereum', 'Base', 'base.svg'],
        'AVAX' => ['AVAX', 'Avalanche', 'Avalanche', 'avax.svg'],
        'SOL' => ['SOL', 'Solana', 'Solana', 'sol.svg'],
        'XRP' => ['XRP', 'XRP', 'XRP Ledger', 'xrp.svg'],
        'TRX' => ['TRX', 'Tron', 'Tron', 'trx.svg'],
        'USDT_ERC20' => ['USDT', 'Tether USD', 'Ethereum', 'usdt.svg'],
        'USDT_POLYGON' => ['USDT', 'Tether USD', 'Polygon', 'usdt.svg'],
        'USDT_BSC' => ['USDT', 'Tether USD', 'BNB Smart Chain', 'usdt.svg'],
        'USDC_ERC20' => ['USDC', 'USD Coin', 'Ethereum', 'usdc.svg'],
        'USDC_POLYGON' => ['USDC', 'USD Coin', 'Polygon', 'usdc.svg'],
        'USDC_AVAX' => ['USDC', 'USD Coin', 'Avalanche', 'usdc.svg'],
        'USDT_AVAX' => ['USDT', 'Tether USD', 'Avalanche', 'usdt.svg'],
        'USDT_BASE' => ['USDT', 'Tether USD', 'Base', 'usdt.svg'],
        'USDT_TRC20' => ['USDT', 'Tether USD', 'Tron', 'usdt.svg'],
        'USDC_SOL' => ['USDC', 'USD Coin', 'Solana', 'usdc.svg'],
    ];

    /** Fiat currencies whose ISO 4217 minor unit is not 2. Anything not listed uses 2 decimals. */
    private const FIAT_DECIMALS = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0,
        'PYG' => 0, 'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
    ];

    /** @return list<string> Every Liddie ticker, registry order. */
    public static function tickers(): array
    {
        return array_keys(self::COINS);
    }

    public static function isTicker(string $ticker): bool
    {
        return isset(self::COINS[$ticker]);
    }

    /** "USDT (Tron)", "BTC (Bitcoin)", "ETH (Base)"; the ticker itself for an unknown one. */
    public static function displayName(string $ticker): string
    {
        $coin = self::COINS[$ticker] ?? null;

        return $coin === null ? $ticker : sprintf('%s (%s)', $coin[0], $coin[2]);
    }

    /** "USDT"; the ticker itself for an unknown one. */
    public static function symbol(string $ticker): string
    {
        return self::COINS[$ticker][0] ?? $ticker;
    }

    /** "Tether USD"; the ticker itself for an unknown one. */
    public static function coinName(string $ticker): string
    {
        return self::COINS[$ticker][1] ?? $ticker;
    }

    /** "Tron"; null for an unknown ticker. */
    public static function network(string $ticker): ?string
    {
        return self::COINS[$ticker][2] ?? null;
    }

    /** File name of the coin icon in the core icon set (assets/coins); null for an unknown ticker. */
    public static function iconFile(string $ticker): ?string
    {
        return self::COINS[$ticker][3] ?? null;
    }

    /** Decimals of a fiat amount in an ISO 4217 currency. */
    public static function fiatDecimals(string $currency): int
    {
        return self::FIAT_DECIMALS[strtoupper($currency)] ?? 2;
    }

    /**
     * A minimum as the plain figure to show: the currency's decimals, a fraction beyond them
     * rounded UP (a minimum shown lower than the real one would invite a refusal). Null for
     * anything that is not a positive plain decimal.
     */
    public static function minimumAmount(string $amount, string $currency): ?string
    {
        if (!Decimal::isPlainDecimal($amount) || !Decimal::isPositive($amount)) {
            return null;
        }
        $decimals = self::fiatDecimals($currency);
        $normalized = Decimal::normalize($amount);
        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '');
        $kept = substr(str_pad($fraction, $decimals, '0'), 0, $decimals);
        $rest = substr($fraction, $decimals);
        $digits = ltrim($whole . $kept, '0');
        $digits = $digits === '' ? '0' : $digits;
        if (trim($rest, '0') !== '') {
            $digits = self::incrementDigits($digits);
        }
        $digits = str_pad($digits, $decimals + 1, '0', STR_PAD_LEFT);
        if ($decimals === 0) {
            return $digits;
        }

        return substr($digits, 0, -$decimals) . '.' . substr($digits, -$decimals);
    }

    /** "Minimum 23.00 EUR"; null when the amount is not a positive plain decimal or the code is not ISO-shaped. */
    public static function minimumLine(string $amount, string $currency): ?string
    {
        $currency = strtoupper($currency);
        $figure = self::minimumAmount($amount, $currency);
        if ($figure === null || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            return null;
        }

        return sprintf(self::MINIMUM_LINE, $figure, $currency);
    }

    /** The short status word of a CustomerStatus. */
    public static function statusLabel(CustomerStatus $status): string
    {
        return match ($status) {
            CustomerStatus::Paid => self::STATUS_PAID,
            CustomerStatus::Processing => self::STATUS_CONFIRMING,
            CustomerStatus::AwaitingPayment => self::STATUS_AWAITING_PAYMENT,
            CustomerStatus::PartiallyPaid => self::STATUS_PARTIALLY_PAID,
            CustomerStatus::Underpaid => self::STATUS_UNDERPAID,
            CustomerStatus::UnderReview => self::STATUS_UNDER_REVIEW,
            CustomerStatus::Expired => self::STATUS_EXPIRED,
            CustomerStatus::Cancelled => self::STATUS_CANCELLED,
            CustomerStatus::Unknown => self::STATUS_PAYMENT_NOT_FOUND,
        };
    }

    /**
     * Every status heading a payer or merchant can read, by concept: the CustomerStatus words
     * and STATUS_BELOW_MINIMUM. One word per concept: no two are equal.
     *
     * @return array<string, string>
     */
    public static function statusHeadings(): array
    {
        $headings = [];
        foreach (CustomerStatus::cases() as $status) {
            $headings[$status->name] = self::statusLabel($status);
        }
        $headings['BelowMinimum'] = self::STATUS_BELOW_MINIMUM;

        return $headings;
    }

    /**
     * The order status names a platform creates, by the core OrderState family they stand for.
     *
     * @return array{awaitingPayment: string, partiallyPaid: string, underpaid: string, underReview: string, expiredOrCancelled: string}
     */
    public static function orderStateNames(): array
    {
        return [
            'awaitingPayment' => self::ORDER_STATE_AWAITING_PAYMENT,
            'partiallyPaid' => self::ORDER_STATE_PARTIALLY_PAID,
            'underpaid' => self::ORDER_STATE_UNDERPAID,
            'underReview' => self::ORDER_STATE_UNDER_REVIEW,
            'expiredOrCancelled' => self::ORDER_STATE_EXPIRED_OR_CANCELLED,
        ];
    }

    /**
     * The shopper sentences, by concept. Each value IS the CustomerMessages constant (one
     * definition); this map only names the concept so adapters and tests can walk it.
     *
     * @return array<string, string>
     */
    public static function shopperMessages(): array
    {
        return [
            'belowMinimum' => CustomerMessages::BELOW_MINIMUM,
            'belowMinimumAnyCoin' => CustomerMessages::BELOW_MINIMUM_ANY_COIN,
            'belowMinimumInvoice' => CustomerMessages::BELOW_MINIMUM_INVOICE,
            'belowMinimumAnyCoinInvoice' => CustomerMessages::BELOW_MINIMUM_ANY_COIN_INVOICE,
            'belowMinimumWithFigure' => CustomerMessages::BELOW_MINIMUM_WITH_FIGURE,
            'belowMinimumAnyCoinWithFigure' => CustomerMessages::BELOW_MINIMUM_ANY_COIN_WITH_FIGURE,
            'belowMinimumWithFigureInvoice' => CustomerMessages::BELOW_MINIMUM_WITH_FIGURE_INVOICE,
            'belowMinimumAnyCoinWithFigureInvoice' => CustomerMessages::BELOW_MINIMUM_ANY_COIN_WITH_FIGURE_INVOICE,
            'possiblyBelowMinimum' => CustomerMessages::POSSIBLY_BELOW_MINIMUM,
            'possiblyBelowMinimumAnyCoin' => CustomerMessages::POSSIBLY_BELOW_MINIMUM_ANY_COIN,
            'possiblyBelowMinimumInvoice' => CustomerMessages::POSSIBLY_BELOW_MINIMUM_INVOICE,
            'possiblyBelowMinimumAnyCoinInvoice' => CustomerMessages::POSSIBLY_BELOW_MINIMUM_ANY_COIN_INVOICE,
            'unavailable' => CustomerMessages::NOT_AVAILABLE,
            'notPayable' => CustomerMessages::ORDER_NOT_PAYABLE,
            'notPayableInvoice' => CustomerMessages::INVOICE_NOT_PAYABLE,
            'unsupportedCurrency' => CustomerMessages::UNSUPPORTED_CURRENCY,
            'unsupportedCurrencyInvoice' => CustomerMessages::UNSUPPORTED_CURRENCY_INVOICE,
            'unsupportedCurrencyNamed' => CustomerMessages::UNSUPPORTED_CURRENCY_NAMED,
            'unsupportedCurrencyNamedInvoice' => CustomerMessages::UNSUPPORTED_CURRENCY_NAMED_INVOICE,
            'invalidAmount' => CustomerMessages::INVALID_AMOUNT,
            'invalidAmountInvoice' => CustomerMessages::INVALID_AMOUNT_INVOICE,
            'changed' => CustomerMessages::ORDER_CHANGED,
            'changedInvoice' => CustomerMessages::INVOICE_CHANGED,
            'paid' => CustomerMessages::STATUS_PAID,
            'paidInvoice' => CustomerMessages::STATUS_PAID_INVOICE,
            'processing' => CustomerMessages::STATUS_PROCESSING,
            'awaitingPayment' => CustomerMessages::STATUS_AWAITING_PAYMENT,
            'awaitingPaymentOnPaymentPage' => CustomerMessages::STATUS_AWAITING_PAYMENT_ON_PAYMENT_PAGE,
            'partiallyPaid' => CustomerMessages::STATUS_PARTIALLY_PAID,
            'partiallyPaidInvoice' => CustomerMessages::STATUS_PARTIALLY_PAID_INVOICE,
            'partiallyPaidOnPaymentPage' => CustomerMessages::STATUS_PARTIALLY_PAID_ON_PAYMENT_PAGE,
            'partiallyPaidInvoiceOnPaymentPage' => CustomerMessages::STATUS_PARTIALLY_PAID_INVOICE_ON_PAYMENT_PAGE,
            'underpaid' => CustomerMessages::STATUS_UNDERPAID,
            'underpaidInvoice' => CustomerMessages::STATUS_UNDERPAID_INVOICE,
            'underReview' => CustomerMessages::STATUS_UNDER_REVIEW,
            'underReviewInvoice' => CustomerMessages::STATUS_UNDER_REVIEW_INVOICE,
            'expired' => CustomerMessages::STATUS_EXPIRED,
            'expiredInvoice' => CustomerMessages::STATUS_EXPIRED_INVOICE,
            'cancelled' => CustomerMessages::STATUS_CANCELLED,
            'cancelledInvoice' => CustomerMessages::STATUS_CANCELLED_INVOICE,
            'expiredOrderClosed' => CustomerMessages::STATUS_EXPIRED_ORDER_CLOSED,
            'cancelledOrderClosed' => CustomerMessages::STATUS_CANCELLED_ORDER_CLOSED,
            'unknown' => CustomerMessages::STATUS_UNKNOWN,
            'unknownInvoice' => CustomerMessages::STATUS_UNKNOWN_INVOICE,
            'lastConfirmed' => CustomerMessages::STATUS_LAST_CONFIRMED,
            'awaitingPaymentCheckAgain' => CustomerMessages::STATUS_AWAITING_PAYMENT_CHECK_AGAIN,
            'partiallyPaidCheckAgain' => CustomerMessages::STATUS_PARTIALLY_PAID_CHECK_AGAIN,
            'partiallyPaidCheckAgainInvoice' => CustomerMessages::STATUS_PARTIALLY_PAID_CHECK_AGAIN_INVOICE,
            'expiredCheckAgain' => CustomerMessages::STATUS_EXPIRED_CHECK_AGAIN,
            'cancelledCheckAgain' => CustomerMessages::STATUS_CANCELLED_CHECK_AGAIN,
            'temporary' => CustomerMessages::TEMPORARY,
            'rejected' => CustomerMessages::REJECTED,
            'testMode' => CustomerMessages::TEST_MODE,
        ];
    }

    /** "1299" + 1 => "1300", "999" + 1 => "1000". */
    private static function incrementDigits(string $digits): string
    {
        $i = \strlen($digits) - 1;
        while ($i >= 0 && $digits[$i] === '9') {
            $digits[$i] = '0';
            $i--;
        }

        return $i < 0 ? '1' . $digits : substr_replace($digits, (string) ((int) $digits[$i] + 1), $i, 1);
    }
}
