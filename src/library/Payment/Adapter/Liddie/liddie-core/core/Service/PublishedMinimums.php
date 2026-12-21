<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

use LiddieFOSSBilling\Vendor\Liddie\Http\Transport;
use LiddieFOSSBilling\Vendor\Liddie\LiddieClient;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\PluginCore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Cache;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * Prefetches the minimum order of every coin from the public list `GET /api/v1/min-orders`
 * (one unauthenticated request, never one per coin, the API key is never sent) so a
 * checkout can disable a coin that is below its minimum BEFORE the payer clicks and print
 * its figure ("Minimum 23.00 EUR").
 *
 * Zero-trust, both ways:
 * - The prefetch only improves the display. Liddie's answer to the payment request stays
 *   the final word (AMOUNT_BELOW_MINIMUM), so a coin that passes here can still be refused.
 * - Nothing here throws into a checkout. A failed, slow or malformed read falls back to
 *   today's behaviour (every coin selectable, no figure), is logged, and is retried after
 *   a short back-off. A stale cache entry is never used: past FRESH_SECONDS the list is read
 *   again, and if that read fails the coins are shown without a minimum rather than with an
 *   old one.
 *
 * What the list says, by store currency: a USD store compares exactly. A store in another
 * currency converts the USD figures with the rate a refusal implied (learn(), RATE_SECONDS,
 * an estimate that disables a coin only ESTIMATE_MARGIN_PERCENT below it); without a rate a
 * EUR store disables only what a 0.8 to 1.6 USD-per-EUR band proves and shows no EUR amount:
 * the hint carries Liddie's own USD figure instead (MinimumHint::$publishedUsd, quote()), so
 * the payer is quoted a true figure ("minimum 25.00 USD"), never one converted at a guess.
 *
 * THE RULE: a certain below-minimum refusal from Liddie is the final word. Its record is the
 * refused total (REFUSED_MARKER_SECONDS) and, when the refusal carried one, the minimum
 * Liddie stated in the order currency (STATED_SECONDS), each kept with the refusal's USD
 * minimum (its anchor) and its time. A record outranks every list read fetched BEFORE it,
 * in every store currency (USD included). It yields only to
 * - a list fetched AFTER it that shows a LOWER USD minimum than its anchor (Liddie lowered
 *   the minimum; the record is deleted), or
 * - a list fetched AFTER it that proves the cart total meets the minimum (exact in USD, the
 *   worst rate of the band in EUR; for that total only), or
 * - a later refusal whose USD minimum is lower than its anchor (Liddie's newer answer), or
 * - its expiry.
 * A stated figure without an anchor is never kept as a figure (nothing could tell when it is
 * out of date); the refused total still is, together with the figure its own refusal stated
 * (checked against that refusal), so a disabled coin is quoted with Liddie's figure for as
 * long as the refusal stands, whatever expired meanwhile. A refusal without a figure quotes
 * none, and the next refusal's figure replaces the stored one. A missing or throwing list never removes a
 * record, and a failing cache never throws into a checkout. "After" is measured with this
 * clock: a list stamped later than now counts as read before every record.
 *
 * Residuals by design: past MAX_INDEXED_KEYS live keys the least recently written key is
 * deleted early; a cache that drops only the index write leaves a key forget() finds only
 * by name (USD and EUR); a list cached stale upstream but fetched after a refusal counts as
 * after it. Every key this class writes is recorded in a bounded, least-recently-written
 * per-store index whose lifetime is refreshed on every write, so forget() finds every live key.
 */
final class PublishedMinimums
{
    /** A successful read is used for ten minutes, then read again. */
    public const FRESH_SECONDS = 600;

    /** After a failed read, the next attempt waits two minutes (one short request at most per two minutes). */
    public const FAILURE_BACKOFF_SECONDS = 120;

    public const DEFAULT_TIMEOUT_SECONDS = 2.0;

    /** A checkout render never waits longer than this for the list, whatever the adapter asks. */
    public const MAX_TIMEOUT_SECONDS = 5.0;

    /** A minimum Liddie stated in the store currency is kept for six hours (unless a later list shows it lowered). */
    public const STATED_SECONDS = 21600;

    /** A store-currency-per-USD rate learned from a refusal converts the list for twelve hours. */
    public const RATE_SECONDS = 43200;

    /** A converted (not stated) minimum disables a coin only 2 % below it and hints up to 2 % above it. */
    public const ESTIMATE_MARGIN_PERCENT = 2;

    /** A refused total (and every smaller one) is shown as below for thirty minutes (unless a later list lets it go). */
    public const REFUSED_MARKER_SECONDS = 1800;

    /** Keys the per-store index holds at most; the least recently written key is deleted from the cache when it is evicted. */
    public const MAX_INDEXED_KEYS = 256;

    /** Rows of the list that are read at most; more is not a minimums list. */
    public const MAX_ROWS = 200;

    /** A published minimum above 10 000 USD is not believed (it would disable a coin on a lie). */
    public const MAX_MINIMUM_USD = '10000';

    /** A stated minimum above 20 000 units of the store currency is not believed (twice the USD cap, any rate in the accepted band). */
    private const MAX_STATED = '20000';

    /** The index outlives every key it lists: it is rewritten with this lifetime on every write. */
    private const INDEX_SECONDS = self::RATE_SECONDS;

    /** Rates in millionths; outside 0.5 to 2 store units per USD a learned rate is a lie. */
    private const RATE_SCALE = 1_000_000;
    private const RATE_MIN = 500_000;
    private const RATE_MAX = 2_000_000;

    /** USD per EUR assumed at worst (high) and at best (low), in tenths, when no rate is known. */
    private const EUR_USD_HIGH_TENTHS = 16;
    private const EUR_USD_LOW_TENTHS = 8;

    /** The pseudo-ticker of the "payer picks on Liddie" choice in cache keys. */
    private const ANY_COIN = '*';

    private const KEY_PREFIX = 'liddie_min_';
    private const KEY_SHAPE = '/^liddie_min_[0-9a-f]{32}$/D';

    /** A cache entry stamped further than this in the future is foreign or forged. */
    private const CLOCK_SKEW_SECONDS = 60;

    private const TICKER = '/^[A-Z0-9_]{2,20}$/D';
    private const ISO = '/^[A-Z]{3}$/D';

    private readonly float $timeoutSeconds;

    /** @var array{at: int, data: array<string, string>|null}|false Per-instance memo of the list and when it was fetched; false when not read yet. */
    private array|false $memo = false;

    /**
     * @param string $storeId Scopes the cache keys, so two stores (or a test run) sharing a cache never read each other's figures.
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly Cache $cache,
        private readonly Clock $clock,
        private readonly Logger $logger,
        private readonly Environment $environment,
        private readonly string $storeId,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ) {
        $this->timeoutSeconds = is_finite($timeoutSeconds) && $timeoutSeconds > 0.0
            ? min($timeoutSeconds, self::MAX_TIMEOUT_SECONDS)
            : self::DEFAULT_TIMEOUT_SECONDS;
    }

    public function timeoutSeconds(): float
    {
        return $this->timeoutSeconds;
    }

    /**
     * Minimum in USD per ticker (plain decimals), from a fresh cache entry or one request.
     * Null when unknown: the read failed, timed out, was malformed, or failed recently.
     *
     * @return array<string, string>|null
     */
    public function usdMinimums(): ?array
    {
        return $this->list()['data'];
    }

    /**
     * Reads the list now, whatever the cache holds (a scheduled task may call it to keep the
     * cache warm so a checkout render never waits). Never throws.
     *
     * @return array<string, string>|null
     */
    public function refresh(): ?array
    {
        return $this->read()['data'];
    }

    /** @return array{at: int, data: array<string, string>|null} One request; the answer is cached and memoised. */
    private function read(): array
    {
        $minimums = $this->fetch();
        $this->writeEntry($this->listKey(), $minimums, $minimums === null ? self::FAILURE_BACKOFF_SECONDS : self::FRESH_SECONDS);

        return $this->memo = ['at' => $this->now(), 'data' => $minimums];
    }

    /** The published USD minimum of one ticker, or the LOWEST of all when $ticker is null (the payer picks on Liddie). */
    public function usdMinimum(?string $ticker): ?string
    {
        $all = $this->usdMinimums();

        return $all === null ? null : self::pick($all, $ticker);
    }

    /**
     * Remembers what a coded below-minimum refusal stated: the exact minimum of the coin in
     * the order currency, and the store-currency-per-USD rate implied by its two figures.
     * Both come from one Liddie answer the core already validated; anything odd is ignored.
     *
     * The figure is kept only with its anchor, the refusal's own USD minimum (a USD figure is
     * its own anchor): a figure without one could never be told out of date, so it is not
     * kept (rememberRefusal() still keeps the refused total). A newer figure replaces the
     * older one, and drops a refused-total record whose anchor is higher than its own (Liddie
     * lowered the minimum since).
     *
     * @param string|null $ticker The ticker the payment was requested in, when the payer chose one.
     * @return bool True when the coin's stated figure was kept (written and read back).
     */
    public function learn(PaymentCreationFailed $failure, ?string $ticker): bool
    {
        if ($failure->reason !== PaymentCreationFailed::BELOW_MINIMUM || $failure->minimumAmount === null || $failure->minimumCurrency === null) {
            return false;
        }
        $currency = strtoupper($failure->minimumCurrency);
        if (preg_match(self::ISO, $currency) !== 1) {
            return false;
        }
        $decimals = Terms::fiatDecimals($currency);
        $units = self::toUnits($failure->minimumAmount, $decimals, true);
        if ($units === null || $units < 1 || $units > self::maxStatedUnits($decimals)) {
            return false;
        }
        $usdCents = self::anchorCents($failure->minimumUsd);
        $anchor = $currency === 'USD' ? ($usdCents ?? $units) : $usdCents;
        if ($anchor !== null && !self::plausibleStated($units, $anchor, $currency, $decimals)) {
            // The refusal's two figures contradict each other: keep neither.
            return false;
        }
        $kept = false;
        if ($ticker !== null && preg_match(self::TICKER, $ticker) === 1 && $anchor !== null) {
            $key = $this->statedKey($ticker, $currency);
            $this->write($key, ['at' => $this->now(), 'value' => $units, 'usd' => $anchor], self::STATED_SECONDS);
            $kept = ($this->readFigure($key, $currency)['units'] ?? null) === $units;
            $marker = $this->readMarker($this->markerKey($ticker, $currency), $currency);
            if ($kept && $marker !== null && $marker['usd'] !== null && $anchor < $marker['usd']) {
                // A newer answer from Liddie shows a lower USD minimum than the older refusal's: it no longer stands.
                $this->drop($this->markerKey($ticker, $currency));
            }
        }
        if ($currency !== 'USD' && $decimals === 2 && $usdCents !== null) {
            $rate = intdiv($units * self::RATE_SCALE, $usdCents);
            if (self::plausibleRate($rate, $currency)) {
                $this->write($this->rateKey($currency), ['at' => $this->now(), 'value' => $rate], self::RATE_SECONDS);
            }
        }

        return $kept;
    }

    /**
     * Remembers a below-minimum refusal of $total so the next checkout can disable the coin
     * before the click: the figure Liddie stated (learn()) and, for a CERTAIN refusal, the
     * refused total itself (learnRefusedWithoutFigure(), anchored to the refusal's USD
     * minimum). A code-less refusal that only probably means the minimum marks nothing.
     * Never throws.
     *
     * @param string|null $ticker The coin the payment was requested in; null when the payer picks on Liddie.
     * @param string $fiatCurrency The order currency.
     * @param string $total The refused order total, plain decimal in $fiatCurrency.
     * @return bool True when the next assess() of this coin, currency and total shows it as below.
     */
    public function rememberRefusal(PaymentCreationFailed $failure, ?string $ticker, string $fiatCurrency, string $total): bool
    {
        if ($failure->reason !== PaymentCreationFailed::BELOW_MINIMUM) {
            return false;
        }
        $kept = $this->learn($failure, $ticker);
        if ($failure->minimumCertain) {
            $sameCurrency = strtoupper((string) $failure->minimumCurrency) === strtoupper($fiatCurrency);
            $this->mark($ticker, $fiatCurrency, $total, $failure->minimumUsd, $kept && $sameCurrency, $sameCurrency ? $failure->minimumAmount : null);
        }

        return $this->assess($ticker, $fiatCurrency, $total)->isDisabled();
    }

    /**
     * Marks $total (and any smaller total) of this coin and currency as refused below the
     * minimum for REFUSED_MARKER_SECONDS, without a figure: Liddie refused it, so its minimum
     * is above it. A later, larger refusal raises the mark; a smaller one never lowers it
     * unless it carries a lower USD minimum (Liddie lowered it), and the older part of the
     * mark is cut below what a list fetched after it proves enough. A stated figure the refused
     * total already meets is out of date and is dropped. Ignored for an odd ticker, currency
     * or total, or a total above the stated-figure cap.
     *
     * @param string|null $ticker The coin; null when the payer picks on Liddie.
     * @param string|null $minimumUsd The refusal's USD minimum (its anchor), when it carried one.
     * @return bool True when the mark was written and read back.
     */
    public function learnRefusedWithoutFigure(?string $ticker, string $fiatCurrency, string $total, ?string $minimumUsd = null): bool
    {
        return $this->mark($ticker, $fiatCurrency, $total, $minimumUsd, false);
    }

    /** The thresholds of one coin (null: the payer picks on Liddie, so the lowest minimum) in the store currency. */
    public function threshold(?string $ticker, string $fiatCurrency): MinimumThreshold
    {
        $state = $this->state($ticker, $fiatCurrency);

        return $state['figure'] === null ? $state['list'] : self::withFigure($state['figure'], $state);
    }

    /**
     * Where an order total stands for one coin, with the line to print. Never throws.
     *
     * @param string $total Plain decimal total in $fiatCurrency.
     */
    public function assess(?string $ticker, string $fiatCurrency, string $total): MinimumHint
    {
        $state = $this->state($ticker, $fiatCurrency);
        $units = self::toUnits($total, $state['list']->decimals, false);
        $figure = $state['figure'];
        $threshold = $figure === null || ($units !== null && self::provenAfter($figure, $state, $units))
            ? $state['list']
            : self::withFigure($figure, $state);
        $status = self::status($threshold, $total);
        $amount = $threshold->amount;
        $marker = $state['marker'];
        $refused = null;
        if ($marker !== null && $units !== null && $units <= $marker['units'] && !self::provenAfter($marker, $state, $units)) {
            $refused = $marker;
            if ($status !== MinimumCheck::BELOW) {
                // Liddie refused this total: below, and no figure the total already meets.
                $status = MinimumCheck::BELOW;
                $amount = null;
            }
            if ($amount === null && $marker['min'] !== null) {
                // The figure Liddie stated with that refusal (above the refused total by construction).
                $amount = Decimal::fromUnits($marker['min'], $threshold->decimals);
            }
        }
        $line = $amount === null ? null : Terms::minimumLine($amount, $threshold->currency);
        $publishedUsd = $amount === null && $status === MinimumCheck::BELOW ? self::publishedUsd($state, $refused) : null;

        return new MinimumHint($ticker, $status, $amount, $threshold->currency, $line, $publishedUsd);
    }

    /**
     * The USD minimum Liddie itself gave for a coin disabled without a figure in the store
     * currency, so the payer is quoted a TRUE figure ("minimum 25.00 USD") rather than none
     * and never a converted one:
     * - the list figure (read within FRESH_SECONDS) when no refusal of this total stands, or
     *   when the list was fetched after it (Liddie's newer word; a lower one already deleted
     *   the refusal);
     * - otherwise the standing refusal's own USD minimum (its anchor): an older list may
     *   predate a raise, so it is never quoted against a newer refusal.
     * Null when neither is known. Display only: it never changes whether the coin is disabled.
     *
     * @param array{list: MinimumThreshold, view: array{at: int, cents: int|null}|null, figure: mixed, marker: mixed} $state
     * @param array{at: int, units: int, usd: int|null, min: int|null}|null $marker The refusal record that covers this total, if any
     */
    private static function publishedUsd(array $state, ?array $marker): ?string
    {
        if ($state['list']->currency === 'USD') {
            // A USD store already quotes the list or the stated figure in its own currency.
            return null;
        }
        $view = $state['view'];
        if ($view !== null && $view['cents'] !== null && ($marker === null || $view['at'] > $marker['at'])) {
            return Decimal::fromUnits($view['cents'], 2);
        }

        return $marker === null || $marker['usd'] === null ? null : Decimal::fromUnits($marker['usd'], 2);
    }

    /**
     * assess() for every coin of a checkout, with ONE read of the list.
     *
     * @param list<string> $tickers
     * @return array<string, MinimumHint>
     */
    public function assessAll(array $tickers, string $fiatCurrency, string $total): array
    {
        $hints = [];
        foreach ($tickers as $ticker) {
            $hints[$ticker] = $this->assess($ticker, $fiatCurrency, $total);
        }

        return $hints;
    }

    /**
     * @return MinimumCheck::MET|MinimumCheck::BELOW|MinimumCheck::UNCERTAIN|MinimumCheck::UNKNOWN
     */
    public static function status(MinimumThreshold $threshold, string $total): string
    {
        $units = self::toUnits($total, $threshold->decimals, false);
        if ($units === null || !$threshold->isKnown()) {
            return MinimumCheck::UNKNOWN;
        }
        if ($threshold->belowUnits !== null && $units < $threshold->belowUnits) {
            return MinimumCheck::BELOW;
        }
        if ($threshold->hintUnits !== null && $units < $threshold->hintUnits) {
            return MinimumCheck::UNCERTAIN;
        }

        return MinimumCheck::MET;
    }

    /**
     * Forgets the list and every learned figure, rate and marker of this store and
     * environment, in every currency (uninstall, tests): every live key is in the index.
     * USD and EUR keys are also cleared by name, for entries written before the index.
     */
    public function forget(): void
    {
        foreach ($this->readIndex() as $key) {
            $this->drop($key);
        }
        $this->drop($this->indexKey());
        $this->drop($this->listKey());
        foreach (['USD', 'EUR'] as $currency) {
            $this->drop($this->rateKey($currency));
            $this->drop($this->markerKey(null, $currency));
            foreach (Terms::tickers() as $ticker) {
                $this->drop($this->statedKey($ticker, $currency));
                $this->drop($this->markerKey($ticker, $currency));
            }
        }
        $this->memo = false;
    }

    /**
     * Parses the public list: rows of {currency, minAmountUsd}. Malformed rows (wrong types,
     * odd tickers, zero, negative, non-finite or implausibly high figures) are dropped; a
     * ticker listed twice keeps its LOWER figure (a lie can then hide a minimum, never invent
     * one). Null when the body is not a minimums list or no row is usable.
     *
     * @return array<string, string>|null
     */
    public static function parse(string $raw): ?array
    {
        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!\is_array($decoded) || ($decoded['ok'] ?? null) !== true) {
            return null;
        }
        $rows = $decoded['data'] ?? null;
        if (!\is_array($rows) || !array_is_list($rows) || \count($rows) > self::MAX_ROWS) {
            return null;
        }
        $result = [];
        foreach ($rows as $row) {
            $ticker = \is_array($row) ? ($row['currency'] ?? null) : null;
            if (!\is_string($ticker) || preg_match(self::TICKER, $ticker) !== 1) {
                continue;
            }
            $minimum = Decimal::fromJsonNumber($row['minAmountUsd'] ?? null);
            if ($minimum === null || !Decimal::isPositive($minimum) || Decimal::compare($minimum, self::MAX_MINIMUM_USD) > 0) {
                continue;
            }
            if (!isset($result[$ticker]) || Decimal::compare($minimum, $result[$ticker]) < 0) {
                $result[$ticker] = $minimum;
            }
        }

        return $result === [] ? null : $result;
    }

    /**
     * A plain decimal to whole minor units (a fraction beyond them rounded up for a minimum,
     * down for a total), or null. Kept for adapters; same as Decimal::toUnits().
     */
    public static function toUnits(string $value, int $decimals, bool $roundUp): ?int
    {
        return Decimal::toUnits($value, $decimals, $roundUp);
    }

    // --- The rule ---------------------------------------------------------------------------

    /**
     * Everything assess() and threshold() need for one coin and currency: what the list says
     * on its own, when it was fetched, and the refusal records still standing (a record a
     * later list shows to be lowered is deleted here).
     *
     * @return array{list: MinimumThreshold, view: array{at: int, cents: int|null}|null, figure: array{at: int, units: int, usd: int|null, min: int|null}|null, marker: array{at: int, units: int, usd: int|null, min: int|null}|null}
     */
    private function state(?string $ticker, string $fiatCurrency): array
    {
        $currency = strtoupper($fiatCurrency);
        $decimals = Terms::fiatDecimals($currency);
        if (preg_match(self::ISO, $currency) !== 1) {
            return ['list' => MinimumThreshold::none($currency, $decimals), 'view' => null, 'figure' => null, 'marker' => null];
        }
        $view = $this->view($this->list(), $ticker);
        $list = $this->listThreshold($view['cents'] ?? null, $currency, $decimals);
        if ($ticker !== null && preg_match(self::TICKER, $ticker) !== 1) {
            return ['list' => $list, 'view' => $view, 'figure' => null, 'marker' => null];
        }
        $figure = null;
        if ($ticker !== null) {
            $figure = $this->standing($this->statedKey($ticker, $currency), $this->readFigure($this->statedKey($ticker, $currency), $currency), $view, $ticker);
        }
        $markerKey = $this->markerKey($ticker, $currency);
        $marker = $this->standing($markerKey, $this->readMarker($markerKey, $currency), $view, $ticker);

        return ['list' => $list, 'view' => $view, 'figure' => $figure, 'marker' => $marker];
    }

    /**
     * The record unless a list fetched after it shows a lower USD minimum than its anchor:
     * then Liddie lowered the minimum and the record is deleted for good.
     *
     * @param array{at: int, units: int, usd: int|null, min: int|null}|null $record
     * @param array{at: int, cents: int|null}|null $view
     * @return array{at: int, units: int, usd: int|null, min: int|null}|null
     */
    private function standing(string $key, ?array $record, ?array $view, ?string $ticker): ?array
    {
        if ($record === null || !self::lowered($record, $view)) {
            return $record;
        }
        $this->drop($key);
        $this->logger->log('info', 'Liddie lowered a minimum since it refused a payment; that refusal no longer disables the coin', ['currency' => $ticker ?? self::ANY_COIN]);

        return null;
    }

    /**
     * @param array{at: int, units: int, usd: int|null, min: int|null} $record
     * @param array{at: int, cents: int|null}|null $view
     */
    private static function lowered(array $record, ?array $view): bool
    {
        return $view !== null && $view['cents'] !== null && $record['usd'] !== null
            && $view['at'] > $record['at'] && $view['cents'] < $record['usd'];
    }

    /**
     * Whether a list fetched after the record proves $units meet the minimum (exactly in USD,
     * at the worst rate of the band in EUR). Only for that total; the record stays.
     *
     * @param array{at: int, units: int, usd: int|null, min: int|null} $record
     * @param array{list: MinimumThreshold, view: array{at: int, cents: int|null}|null, figure: mixed, marker: mixed} $state
     */
    private static function provenAfter(array $record, array $state, int $units): bool
    {
        return $state['view'] !== null && $state['view']['at'] > $record['at'] && $state['list']->provesMet($units);
    }

    /**
     * The stated figure as the threshold, unless a list fetched after it is at least as strict
     * (Liddie raised the minimum since): then the list.
     *
     * @param array{at: int, units: int, usd: int|null, min: int|null} $figure
     * @param array{list: MinimumThreshold, view: array{at: int, cents: int|null}|null, figure: mixed, marker: mixed} $state
     */
    private static function withFigure(array $figure, array $state): MinimumThreshold
    {
        $list = $state['list'];
        if ($state['view'] !== null && $state['view']['at'] > $figure['at'] && $list->belowUnits !== null && $list->belowUnits >= $figure['units']) {
            return $list;
        }

        return self::exact($figure['units'], $list->currency, $list->decimals);
    }

    /**
     * Writes or raises the refused-total record (see learnRefusedWithoutFigure()).
     *
     * The record also keeps the figure the refusal stated in this currency ($stated), so the
     * refusal is always quoted with it ("minimum 23.00 EUR") for as long as it disables the
     * coin, even after the stated-figure and rate entries expired, or when the figure had no
     * USD anchor to be kept as a stated figure. It is checked against the refusal itself: it
     * must exceed the refused total (and fit the refusal's USD anchor when it carried one). A
     * later refusal's figure replaces it; a later refusal of a total at or above it drops it
     * (out of date); without any figure the record quotes none.
     *
     * @param bool $ownFigure The same refusal just stated a figure in this currency: keep it.
     * @param string|null $stated The minimum the refusal stated in $fiatCurrency, when it did.
     */
    private function mark(?string $ticker, string $fiatCurrency, string $total, ?string $minimumUsd, bool $ownFigure, ?string $stated = null): bool
    {
        $currency = strtoupper($fiatCurrency);
        if (preg_match(self::ISO, $currency) !== 1 || ($ticker !== null && preg_match(self::TICKER, $ticker) !== 1)) {
            return false;
        }
        $decimals = Terms::fiatDecimals($currency);
        $units = self::toUnits($total, $decimals, false);
        if ($units === null || $units < 1 || $units > self::maxStatedUnits($decimals)) {
            return false;
        }
        $own = self::anchorCents($minimumUsd);
        $anchor = $own;
        $min = $stated === null ? null : self::toUnits($stated, $decimals, true);
        if ($min !== null && ($min <= $units || $min > self::maxStatedUnits($decimals) || ($own !== null && !self::plausibleStated($min, $own, $currency, $decimals)))) {
            $min = null;
        }
        $key = $this->markerKey($ticker, $currency);
        $old = $this->readMarker($key, $currency);
        $cached = $this->cachedList();
        $view = $cached === null ? null : $this->view($cached, $ticker);
        if ($old !== null && !self::lowered($old, $view) && !($anchor !== null && $old['usd'] !== null && $anchor < $old['usd'])) {
            // The older refusal still stands, except for totals a list fetched after it proves
            // enough. Both refusals now share one record: it may be dropped for a lowered
            // minimum only below BOTH anchors (never when either refusal had none).
            $list = $this->listThreshold($view['cents'] ?? null, $currency, $decimals);
            $oldUnits = $view !== null && $view['at'] > $old['at'] && $list->aboveUnits !== null ? min($old['units'], $list->aboveUnits - 1) : $old['units'];
            $units = max($units, $oldUnits);
            $anchor = $anchor === null || $old['usd'] === null ? null : min($anchor, $old['usd']);
            // The newest stated figure wins; one the merged refused total reaches is out of date.
            $min ??= $old['min'];
            if ($min !== null && $min <= $units) {
                $min = null;
            }
        }
        $entry = ['at' => $this->now(), 'value' => $units];
        if ($anchor !== null) {
            $entry['usd'] = $anchor;
        }
        if ($min !== null) {
            $entry['min'] = $min;
        }
        $this->write($key, $entry, self::REFUSED_MARKER_SECONDS);
        if (!$ownFigure && $ticker !== null) {
            $figure = $this->readFigure($this->statedKey($ticker, $currency), $currency);
            if ($figure !== null && ($figure['units'] <= $units || ($own !== null && $figure['usd'] !== null && $own < $figure['usd']))) {
                // Liddie refused a total the stated figure says is enough, or now shows a lower
                // USD minimum than the figure's: the figure is out of date.
                $this->drop($this->statedKey($ticker, $currency));
            }
        }

        return ($this->readMarker($key, $currency)['units'] ?? null) === $units;
    }

    /**
     * What the list alone says in the store currency. aboveUnits is what the list PROVES (the
     * exact USD figure, or the worst rate of the EUR band), never an estimate.
     */
    private function listThreshold(?int $usdCents, string $currency, int $decimals): MinimumThreshold
    {
        $none = MinimumThreshold::none($currency, $decimals);
        if ($usdCents === null) {
            return $none;
        }
        if ($currency === 'USD') {
            return self::exact($usdCents, $currency, $decimals);
        }
        $bandProof = $currency === 'EUR' && $decimals === 2
            ? intdiv($usdCents * 10 + self::EUR_USD_LOW_TENTHS - 1, self::EUR_USD_LOW_TENTHS)
            : null;
        $rate = $decimals === 2 ? $this->readValue($this->rateKey($currency), self::RATE_SECONDS) : null;
        if ($rate !== null && self::plausibleRate($rate, $currency)) {
            $estimate = intdiv($usdCents * $rate + self::RATE_SCALE - 1, self::RATE_SCALE);
            $hint = intdiv($estimate * (100 + self::ESTIMATE_MARGIN_PERCENT) + 99, 100);

            return new MinimumThreshold(
                $currency,
                $decimals,
                Decimal::fromUnits($estimate, $decimals),
                intdiv($estimate * (100 - self::ESTIMATE_MARGIN_PERCENT), 100),
                $hint,
                $bandProof,
            );
        }
        if ($bandProof === null) {
            return $none;
        }

        // No figure in EUR yet: disable only what the band proves (a total under
        // minimum / 1.6 is below even if 1 EUR were worth 1.6 USD), and show no amount. A
        // total of minimum / 0.8 or more meets it even if 1 EUR were worth only 0.8 USD.
        return new MinimumThreshold(
            $currency,
            $decimals,
            null,
            intdiv($usdCents * 10 + self::EUR_USD_HIGH_TENTHS - 1, self::EUR_USD_HIGH_TENTHS),
            null,
            $bandProof,
        );
    }

    // --- The list ---------------------------------------------------------------------------

    /** @return array{at: int, data: array<string, string>|null} The list (null data when unknown) and when it was fetched. */
    private function list(): array
    {
        if ($this->memo !== false) {
            return $this->memo;
        }
        $cached = $this->cachedList();
        if ($cached !== null) {
            return $this->memo = $cached;
        }

        return $this->read();
    }

    /**
     * The list from the memo or a fresh cache entry, without any request; null data inside the
     * failure back-off; null when the cache holds nothing usable.
     *
     * @return array{at: int, data: array<string, string>|null}|null
     */
    private function cachedList(): ?array
    {
        if ($this->memo !== false) {
            return $this->memo;
        }
        $entry = $this->readEntry($this->listKey());
        if ($entry === null) {
            return null;
        }
        $age = $this->now() - $entry['at'];
        if (($entry['data'] !== null && $age < self::FRESH_SECONDS) || ($entry['data'] === null && $age < self::FAILURE_BACKOFF_SECONDS)) {
            return $entry;
        }

        return null;
    }

    /**
     * @param array{at: int, data: array<string, string>|null} $list
     * @return array{at: int, cents: int|null}|null Null when the list is unknown; cents null when it does not list the coin.
     */
    private function view(array $list, ?string $ticker): ?array
    {
        if ($list['data'] === null) {
            return null;
        }
        $minimum = self::pick($list['data'], $ticker);
        // A list stamped later than this clock (a clock stepped back, or another server's
        // clock ahead) cannot be placed after a refusal: it counts as read before every record.
        $at = $list['at'] > $this->now() ? 0 : $list['at'];

        return ['at' => $at, 'cents' => $minimum === null ? null : self::toUnits($minimum, 2, true)];
    }

    /** @param array<string, string> $all */
    private static function pick(array $all, ?string $ticker): ?string
    {
        if ($ticker !== null) {
            return $all[$ticker] ?? null;
        }
        $lowest = null;
        foreach ($all as $value) {
            if ($lowest === null || Decimal::compare($value, $lowest) < 0) {
                $lowest = $value;
            }
        }

        return $lowest;
    }

    /** @return array<string, string>|null */
    private function fetch(): ?array
    {
        $url = LiddieClient::ENVIRONMENTS[$this->environment->value]['apiBase'] . '/api/v1/min-orders';
        $headers = ['Accept' => 'application/json', 'User-Agent' => 'liddie-plugin-core/' . PluginCore::VERSION];
        try {
            [$status, $raw] = $this->transport->send('GET', $url, $headers, null, $this->timeoutSeconds);
        } catch (\Throwable $e) {
            // TransportException (network, timeout) and anything a platform transport throws:
            // a checkout must never fail because the minimums could not be read.
            $this->logger->log('warning', 'Could not read the Liddie minimum orders (network error or timeout); coins are shown without a minimum', ['exception' => $e::class]);

            return null;
        }
        if ($status < 200 || $status >= 300) {
            $this->logger->log('warning', 'Could not read the Liddie minimum orders; coins are shown without a minimum', ['httpStatus' => $status]);

            return null;
        }
        $minimums = self::parse($raw);
        if ($minimums === null) {
            $this->logger->log('warning', 'Liddie answered the minimum orders read with an unexpected body; coins are shown without a minimum', ['httpStatus' => $status, 'bytes' => \strlen($raw)]);
        }

        return $minimums;
    }

    // --- The cache (untrusted: everything read is re-validated) -----------------------------

    /**
     * A cache entry of the list, re-validated: null when absent, malformed, foreign or
     * stamped in the future.
     *
     * @return array{at: int, data: array<string, string>|null}|null
     */
    private function readEntry(string $key): ?array
    {
        $decoded = $this->decode($this->fetchRaw($key));
        if ($decoded === null) {
            return null;
        }
        $data = $decoded['data'];
        if ($data === null) {
            // Only an explicit failure marker suppresses a read; anything else is foreign.
            return $decoded['failed'] === true ? ['at' => $decoded['at'], 'data' => null] : null;
        }
        if (!\is_array($data) || $data === []) {
            return null;
        }
        $minimums = [];
        foreach ($data as $ticker => $value) {
            if (!\is_string($ticker) || preg_match(self::TICKER, $ticker) !== 1 || !\is_string($value)
                || !Decimal::isPlainDecimal($value) || !Decimal::isPositive($value) || Decimal::compare($value, self::MAX_MINIMUM_USD) > 0) {
                return null;
            }
            $minimums[$ticker] = Decimal::normalize($value);
        }

        return ['at' => $decoded['at'], 'data' => $minimums];
    }

    /** @param array<string, string>|null $data */
    private function writeEntry(string $key, ?array $data, int $ttl): void
    {
        $this->store($key, $data === null ? ['at' => $this->now(), 'failed' => true] : ['at' => $this->now(), 'data' => $data], $ttl);
    }

    /** A learned rate still within its lifetime, or null. */
    private function readValue(string $key, int $lifetime): ?int
    {
        $decoded = $this->decode($this->fetchRaw($key));
        $value = $decoded['value'] ?? null;
        if ($decoded === null || !\is_int($value) || $value < 1 || $this->now() - $decoded['at'] >= $lifetime) {
            return null;
        }

        return $value;
    }

    /**
     * A stated figure within its lifetime and the cap, with the anchor it REQUIRES and that
     * its two figures agree with (a forged or pre-anchor entry is not believed).
     *
     * @return array{at: int, units: int, usd: int|null, min: int|null}|null
     */
    private function readFigure(string $key, string $currency): ?array
    {
        $decimals = Terms::fiatDecimals($currency);
        $record = $this->readRecord($key, self::STATED_SECONDS, $decimals);
        if ($record === null || $record['usd'] === null || !self::plausibleStated($record['units'], $record['usd'], $currency, $decimals)) {
            return null;
        }
        $record['min'] = null;

        return $record;
    }

    /** @return array{at: int, units: int, usd: int|null, min: int|null}|null A refused total within its lifetime and the cap; its anchor when valid. */
    private function readMarker(string $key, string $currency): ?array
    {
        $decimals = Terms::fiatDecimals($currency);
        $record = $this->readRecord($key, self::REFUSED_MARKER_SECONDS, $decimals);
        if ($record === null) {
            return null;
        }
        $min = $record['min'];
        // The stated figure of the refusal: above the refused total, within the cap, and fitting
        // the anchor when there is one. Anything else is not believed (the record stays, without it).
        $record['min'] = \is_int($min) && $min > $record['units'] && $min <= self::maxStatedUnits($decimals)
            && ($record['usd'] === null || self::plausibleStated($min, $record['usd'], $currency, $decimals)) ? $min : null;

        return $record;
    }

    /** @return array{at: int, units: int, usd: int|null, min: int|null}|null */
    private function readRecord(string $key, int $lifetime, int $decimals): ?array
    {
        $decoded = $this->decode($this->fetchRaw($key));
        $units = $decoded['value'] ?? null;
        if ($decoded === null || !\is_int($units) || $units < 1 || $units > self::maxStatedUnits($decimals) || $this->now() - $decoded['at'] >= $lifetime) {
            return null;
        }
        $usd = $decoded['usd'];

        $min = $decoded['min'];

        return ['at' => $decoded['at'], 'units' => $units, 'usd' => \is_int($usd) && $usd >= 1 && $usd <= self::maxUsdCents() ? $usd : null, 'min' => \is_int($min) ? $min : null];
    }

    /**
     * Writes a learned entry and records its key as the most recently written in the index,
     * whose lifetime is refreshed, so forget() finds every live key.
     *
     * @param array<string, mixed> $entry
     */
    private function write(string $key, array $entry, int $ttl): void
    {
        $this->store($key, $entry, $ttl);
        $keys = array_values(array_filter($this->readIndex(), static fn (string $indexed): bool => $indexed !== $key));
        $keys[] = $key;
        while (\count($keys) > self::MAX_INDEXED_KEYS) {
            // Evicted from the index means deleted from the cache: forget() never misses a key.
            $evicted = array_shift($keys);
            $this->drop($evicted);
        }
        $this->store($this->indexKey(), ['at' => $this->now(), 'keys' => $keys], self::INDEX_SECONDS);
    }

    /** @return list<string> The keys recorded for this store and environment, least recently written first; anything malformed is dropped. */
    private function readIndex(): array
    {
        $keys = $this->decode($this->fetchRaw($this->indexKey()))['keys'] ?? null;
        if (!\is_array($keys)) {
            return [];
        }
        $index = $this->indexKey();
        $valid = [];
        foreach ($keys as $key) {
            if (\is_string($key) && preg_match(self::KEY_SHAPE, $key) === 1 && $key !== $index && !\in_array($key, $valid, true)) {
                $valid[] = $key;
            }
        }

        return \array_slice($valid, -self::MAX_INDEXED_KEYS);
    }

    /** A cache read that never throws into a checkout: a failing backend reads as empty. */
    private function fetchRaw(string $key): ?string
    {
        try {
            return $this->cache->get($key);
        } catch (\Throwable $e) {
            $this->logger->log('warning', 'Could not read the Liddie minimum orders cache', ['exception' => $e::class]);

            return null;
        }
    }

    /** A cache delete that never throws into a checkout. */
    private function drop(string $key): void
    {
        try {
            $this->cache->delete($key);
        } catch (\Throwable $e) {
            $this->logger->log('warning', 'Could not clear a Liddie minimum orders cache entry', ['exception' => $e::class]);
        }
    }

    /** @param array<string, mixed> $entry */
    private function store(string $key, array $entry, int $ttl): void
    {
        try {
            $this->cache->set($key, json_encode($entry, JSON_THROW_ON_ERROR), $ttl);
        } catch (\Throwable $e) {
            // A cache that cannot write only costs one more request later.
            $this->logger->log('warning', 'Could not cache the Liddie minimum orders', ['exception' => $e::class]);
        }
    }

    /** @return array{at: int, data: mixed, value: mixed, failed: mixed, usd: mixed, keys: mixed, min: mixed}|null With `at` not in the future. */
    private function decode(?string $raw): ?array
    {
        if ($raw === null || $raw === '' || \strlen($raw) > 65536) {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        $at = \is_array($decoded) ? ($decoded['at'] ?? null) : null;
        if (!\is_array($decoded) || !\is_int($at) || $at > $this->now() + self::CLOCK_SKEW_SECONDS) {
            return null;
        }

        return [
            'at' => $at,
            'data' => $decoded['data'] ?? null,
            'value' => $decoded['value'] ?? null,
            'failed' => $decoded['failed'] ?? null,
            'usd' => $decoded['usd'] ?? null,
            'keys' => $decoded['keys'] ?? null,
            'min' => $decoded['min'] ?? null,
        ];
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    private function listKey(): string
    {
        return $this->key('list');
    }

    private function statedKey(string $ticker, string $currency): string
    {
        return $this->key('stated|' . $ticker . '|' . $currency);
    }

    private function rateKey(string $currency): string
    {
        return $this->key('rate|' . $currency);
    }

    private function markerKey(?string $ticker, string $currency): string
    {
        return $this->key('refused|' . ($ticker ?? self::ANY_COIN) . '|' . $currency);
    }

    private function indexKey(): string
    {
        return $this->key('index');
    }

    /** Short, platform-safe key (WordPress transient names are limited to 172 characters). */
    private function key(string $what): string
    {
        return self::KEY_PREFIX . substr(hash('sha256', $this->environment->value . '|' . $this->storeId . '|' . $what), 0, 32);
    }

    private static function exact(int $units, string $currency, int $decimals): MinimumThreshold
    {
        return new MinimumThreshold($currency, $decimals, Decimal::fromUnits($units, $decimals), $units, $units, $units);
    }

    /** A refusal's USD minimum in cents when it is a sane figure, else null. */
    private static function anchorCents(?string $minimumUsd): ?int
    {
        $cents = $minimumUsd === null ? null : self::toUnits($minimumUsd, 2, true);

        return $cents !== null && $cents >= 1 && $cents <= self::maxUsdCents() ? $cents : null;
    }

    /**
     * Whether a stated minimum ($units in the store currency) can be explained by its USD
     * anchor $usdCents: USD must equal it (one cent of rounding), EUR must fit the 0.8 to 1.6
     * USD-per-EUR band (one cent of rounding either way); for other currencies the core knows
     * no band and accepts it.
     */
    private static function plausibleStated(int $units, int $usdCents, string $currency, int $decimals): bool
    {
        if ($currency === 'USD') {
            return abs($units - $usdCents) <= 1;
        }
        if ($currency !== 'EUR' || $decimals !== 2) {
            return true;
        }

        // units / usdCents must lie within 10/16 to 10/8 EUR per USD.
        return ($units + 1) * self::EUR_USD_HIGH_TENTHS >= $usdCents * 10
            && ($units - 1) * self::EUR_USD_LOW_TENTHS <= $usdCents * 10;
    }

    /**
     * A store-currency-per-USD rate (millionths) worth converting with: 0.5 to 2 in general,
     * and in EUR only inside the 0.8 to 1.6 USD-per-EUR band (0.625 to 1.25 EUR per USD), so
     * an estimate can never disable a total the band proves meets the minimum.
     */
    private static function plausibleRate(int $rate, string $currency): bool
    {
        if ($currency === 'EUR') {
            return $rate * self::EUR_USD_HIGH_TENTHS >= self::RATE_SCALE * 10 && $rate * self::EUR_USD_LOW_TENTHS <= self::RATE_SCALE * 10;
        }

        return $rate >= self::RATE_MIN && $rate <= self::RATE_MAX;
    }

    private static function maxStatedUnits(int $decimals): int
    {
        return (int) self::toUnits(self::MAX_STATED, $decimals, true);
    }

    private static function maxUsdCents(): int
    {
        return (int) self::toUnits(self::MAX_MINIMUM_USD, 2, true);
    }
}
