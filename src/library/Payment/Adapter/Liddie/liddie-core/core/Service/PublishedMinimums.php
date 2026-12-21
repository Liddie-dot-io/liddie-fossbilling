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
 * What the list says, by store currency: a USD or EUR store asks for the list in its own
 * currency (`?fiat=USD|EUR`). A row whose `minimumAmount` is stated in that currency carries
 * the floor the payment request enforces (the smallest cent amount that clears, the same
 * figure an AMOUNT_BELOW_MINIMUM refusal states): a total at or above it passes this screen,
 * a total below it is disabled, and it is the figure quoted. It is believed only when it fits
 * the row's own USD figures (`minimumUsd` equal to `minAmountUsd` within a cent; in EUR inside
 * the 0.8 to 1.6 USD-per-EUR band, so it never contradicts what the band proves; in USD within
 * a cent of it), else the row falls back to its USD figure. The lists are cached per currency,
 * so a USD list never answers a EUR store. A list without that field (an API that predates
 * it), a 400 for the currency or a EUR 503 falls back to the plain list and the rules below; the
 * fallback after a 503 is kept only FAILURE_BACKOFF_SECONDS, longer than the 30 s Retry-After
 * Liddie sends with a 503 (the transport exposes no headers), so the request in the store
 * currency is tried again at most once per back-off.
 *
 * Without such a figure: a USD store compares the USD figure exactly. A store in another
 * currency converts the USD figures with the rate a refusal implied (learn(), RATE_SECONDS,
 * an estimate that disables a coin only ESTIMATE_MARGIN_PERCENT below it); without a rate a
 * EUR store disables only what a 0.8 to 1.6 USD-per-EUR band proves and shows no EUR amount:
 * the hint carries Liddie's own USD figure instead (MinimumHint::$publishedUsd, quote()), so
 * the payer is quoted a true figure ("minimum 25.00 USD"), never one converted at a guess. A
 * USD figure the refused total itself proves met (a total worth at least that much at the
 * worst rate of the band) contradicts the refusal and is never quoted or kept as an anchor.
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

    /** The currencies Liddie states minimums in (`?fiat=`); any other store currency reads the plain list. */
    private const LIST_FIATS = ['USD', 'EUR'];

    /** The plain list (no `?fiat=`): USD figures only. */
    private const PLAIN = '';

    private readonly float $timeoutSeconds;

    /** @var array<string, array{at: int, data: array<string, string>|null, exact: array<string, string>, short: bool}> Per-instance memo of each list (by fiat slot) and when it was fetched. */
    private array $memo = [];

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
     * @param string|null $fiatCurrency The store currency: USD and EUR read (and cache) the list
     *     in that currency, so this warms what assess() reads; null or any other reads the plain list.
     * @return array<string, string>|null
     */
    public function usdMinimums(?string $fiatCurrency = null): ?array
    {
        return $this->list(self::slot($fiatCurrency))['data'];
    }

    /**
     * Reads the list now, whatever the cache holds (a scheduled task may call it to keep the
     * cache warm so a checkout render never waits; pass the store currency so the list the
     * checkout reads is the one warmed). Never throws.
     *
     * @param string|null $fiatCurrency As for usdMinimums().
     * @return array<string, string>|null
     */
    public function refresh(?string $fiatCurrency = null): ?array
    {
        return $this->read(self::slot($fiatCurrency))['data'];
    }

    /**
     * The minimum per ticker stated in $fiatCurrency (USD or EUR), the floor Liddie enforces,
     * as plain decimals with two places; only for the rows whose figure passed validation.
     * Empty for any other currency, an API that does not state it, or an unknown list.
     *
     * @return array<string, string>
     */
    public function fiatMinimums(string $fiatCurrency): array
    {
        $slot = self::slot($fiatCurrency);

        return $slot === self::PLAIN ? [] : $this->list($slot)['exact'];
    }

    /**
     * One request; the answer is cached and memoised.
     *
     * @return array{at: int, data: array<string, string>|null, exact: array<string, string>, short: bool}
     */
    private function read(string $slot): array
    {
        $list = $this->fetch($slot);
        $ttl = $list === null || $list['short'] ? self::FAILURE_BACKOFF_SECONDS : self::FRESH_SECONDS;
        $this->writeEntry($this->listKey($slot), $list, $ttl);
        $now = $this->now();

        return $this->memo[$slot] = $list === null
            ? ['at' => $now, 'data' => null, 'exact' => [], 'short' => false]
            : ['at' => $now, 'data' => $list['usd'], 'exact' => $list['exact'], 'short' => $list['short']];
    }

    /**
     * The published USD minimum of one ticker, or the LOWEST of all when $ticker is null (the payer picks on Liddie).
     *
     * @param string|null $fiatCurrency As for usdMinimums().
     */
    public function usdMinimum(?string $ticker, ?string $fiatCurrency = null): ?string
    {
        $all = $this->usdMinimums($fiatCurrency);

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
        // A figure the refused total already meets contradicts the refusal: never kept or quoted.
        $failure = $failure->consistentWith($fiatCurrency, $total);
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
            $listAfter = $state['view'] !== null && $state['view']['at'] > $marker['at'];
            $amountUnits = $amount === null ? null : self::toUnits($amount, $threshold->decimals, true);
            if ($amountUnits !== null && !$listAfter && ($amountUnits <= $marker['units'] || $marker['min'] !== null)) {
                // A figure read before the refusal is out of date: one the refused total meets is
                // never quoted, and the figure the refusal itself stated is Liddie's newer word.
                $amount = null;
            }
            if ($amount === null && $marker['min'] !== null) {
                // The figure Liddie stated with that refusal (above the refused total by construction).
                $amount = Decimal::fromUnits($marker['min'], $threshold->decimals);
            }
        }
        $line = $amount === null ? null : Terms::minimumLine($amount, $threshold->currency);
        $publishedUsd = $amount === null && $status === MinimumCheck::BELOW ? self::publishedUsd($state, $refused, $units) : null;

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
     * A candidate the refused total (or this total) is worth at least is never quoted: Liddie
     * refused that total, so its minimum is above it, and the figure is out of date or a lie.
     *
     * @param array{list: MinimumThreshold, view: array{at: int, cents: int|null, exact: int|null}|null, figure: mixed, marker: mixed} $state
     * @param array{at: int, units: int, usd: int|null, min: int|null}|null $marker The refusal record that covers this total, if any
     */
    private static function publishedUsd(array $state, ?array $marker, ?int $units): ?string
    {
        $list = $state['list'];
        if ($list->currency === 'USD') {
            // A USD store already quotes the list or the stated figure in its own currency.
            return null;
        }
        $total = max($marker['units'] ?? 0, $units ?? 0);
        $believable = static fn (?int $cents): bool => $cents !== null && !self::refutesUsdMinimum($cents, $total, $list->currency, $list->decimals);
        $view = $state['view'];
        if ($view !== null && $believable($view['cents']) && ($marker === null || $view['at'] > $marker['at'])) {
            return Decimal::fromUnits((int) $view['cents'], 2);
        }

        return $marker === null || !$believable($marker['usd']) ? null : Decimal::fromUnits((int) $marker['usd'], 2);
    }

    /**
     * Whether a total of $units minor units of $currency is proven to be worth at least
     * $usdCents: in USD exactly, in EUR at the worst rate of the band (1 EUR = 0.8 USD); never
     * for another currency (no band is known). A refusal of such a total contradicts that USD
     * minimum, so the figure must not be quoted or kept.
     */
    public static function refutesUsdMinimum(int $usdCents, int $units, string $currency, int $decimals): bool
    {
        if ($currency === 'USD' && $decimals === 2) {
            return $units >= $usdCents;
        }

        return $currency === 'EUR' && $decimals === 2 && $units * self::EUR_USD_LOW_TENTHS >= $usdCents * 10;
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
        $this->drop($this->listKey(self::PLAIN));
        foreach (self::LIST_FIATS as $currency) {
            $this->drop($this->listKey($currency));
        }
        foreach (['USD', 'EUR'] as $currency) {
            $this->drop($this->rateKey($currency));
            $this->drop($this->markerKey(null, $currency));
            foreach (Terms::tickers() as $ticker) {
                $this->drop($this->statedKey($ticker, $currency));
                $this->drop($this->markerKey($ticker, $currency));
            }
        }
        $this->memo = [];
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
        return self::parseList($raw, self::PLAIN)['usd'] ?? null;
    }

    /**
     * parse(), plus the floor each row states in $fiat (USD or EUR; nothing for the plain
     * list): `minimumAmount` is kept only when `minimumCurrency` is exactly $fiat, both it and
     * `minimumUsd` are positive JSON numbers (a string, a zero, a negative or an absurd figure
     * is not believed), `minimumUsd` matches the row's `minAmountUsd` within a cent, and the
     * amount fits that USD figure (fitsUsd()). A ticker listed twice keeps no stated floor (which
     * one is true cannot be told). A row whose floor is not believed keeps its USD figure, so it
     * falls back to the band, never to "met".
     *
     * @return array{usd: array<string, string>, exact: array<string, string>}|null
     */
    public static function parseList(string $raw, string $fiat): ?array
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
        $stated = \in_array($fiat, self::LIST_FIATS, true);
        $result = [];
        $exact = [];
        $seen = [];
        foreach ($rows as $row) {
            $ticker = \is_array($row) ? ($row['currency'] ?? null) : null;
            if (!\is_array($row) || !\is_string($ticker) || preg_match(self::TICKER, $ticker) !== 1) {
                continue;
            }
            $minimum = Decimal::fromJsonNumber($row['minAmountUsd'] ?? null);
            if ($minimum === null || !Decimal::isPositive($minimum) || Decimal::compare($minimum, self::MAX_MINIMUM_USD) > 0) {
                continue;
            }
            $floor = $stated ? self::statedFloor($row, $fiat, $minimum) : null;
            if (isset($seen[$ticker])) {
                unset($exact[$ticker]);
                $floor = null;
            } elseif ($floor !== null) {
                $exact[$ticker] = $floor;
            }
            $seen[$ticker] = true;
            if (!isset($result[$ticker]) || Decimal::compare($minimum, $result[$ticker]) < 0) {
                $result[$ticker] = $minimum;
            }
        }

        return $result === [] ? null : ['usd' => $result, 'exact' => $exact];
    }

    /**
     * The floor a row states in $fiat as a two-place plain decimal, or null when it is missing
     * or not believed (see parseList()).
     *
     * @param array<mixed> $row
     */
    private static function statedFloor(array $row, string $fiat, string $minAmountUsd): ?string
    {
        if (($row['minimumCurrency'] ?? null) !== $fiat) {
            return null;
        }
        $amount = Decimal::fromJsonNumber($row['minimumAmount'] ?? null);
        $usd = Decimal::fromJsonNumber($row['minimumUsd'] ?? null);
        $listCents = self::toUnits($minAmountUsd, 2, true);
        $usdCents = $usd === null ? null : self::toUnits($usd, 2, true);
        if ($amount === null || $listCents === null || $usdCents === null || $usdCents < 1 || abs($usdCents - $listCents) > 1) {
            return null;
        }
        $units = self::fitsUsd($amount, $listCents, $fiat);

        return $units === null ? null : Decimal::fromUnits($units, 2);
    }

    /**
     * A floor stated in $fiat as cents when its USD figure explains it, else null: in USD within
     * a cent of it; in EUR between what the 0.8 to 1.6 USD-per-EUR band proves below and above
     * (so a stated floor never disables a total the band proves met, nor lets through one the
     * band proves below). Rounded up to the cent; never zero, never above the stated-figure cap.
     */
    private static function fitsUsd(string $amount, int $usdCents, string $fiat): ?int
    {
        $units = self::toUnits($amount, 2, true);
        if ($units === null || $units < 1 || $units > self::maxStatedUnits(2)) {
            return null;
        }
        if ($fiat === 'USD') {
            return abs($units - $usdCents) <= 1 ? $units : null;
        }
        if ($fiat !== 'EUR') {
            return null;
        }
        $low = intdiv($usdCents * 10 + self::EUR_USD_HIGH_TENTHS - 1, self::EUR_USD_HIGH_TENTHS);
        $high = intdiv($usdCents * 10 + self::EUR_USD_LOW_TENTHS - 1, self::EUR_USD_LOW_TENTHS);

        return $units >= $low && $units <= $high ? $units : null;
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
     * @return array{list: MinimumThreshold, view: array{at: int, cents: int|null, exact: int|null}|null, figure: array{at: int, units: int, usd: int|null, min: int|null}|null, marker: array{at: int, units: int, usd: int|null, min: int|null}|null}
     */
    private function state(?string $ticker, string $fiatCurrency): array
    {
        $currency = strtoupper($fiatCurrency);
        $decimals = Terms::fiatDecimals($currency);
        if (preg_match(self::ISO, $currency) !== 1) {
            return ['list' => MinimumThreshold::none($currency, $decimals), 'view' => null, 'figure' => null, 'marker' => null];
        }
        $view = $this->view($this->list(self::slot($currency)), $ticker);
        $list = $this->listThreshold($view, $currency, $decimals);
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
     * @param array{at: int, cents: int|null, exact: int|null}|null $view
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
     * @param array{at: int, cents: int|null, exact: int|null}|null $view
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
     * @param array{list: MinimumThreshold, view: array{at: int, cents: int|null, exact: int|null}|null, figure: mixed, marker: mixed} $state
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
     * @param array{list: MinimumThreshold, view: array{at: int, cents: int|null, exact: int|null}|null, figure: mixed, marker: mixed} $state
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
        if ($own !== null && self::refutesUsdMinimum($own, $units, $currency, $decimals)) {
            // Liddie refused a total worth at least this USD minimum: the anchor contradicts
            // the refusal (out of date or a lie), so it is neither kept nor quoted.
            $this->logger->log('warning', 'A below-minimum refusal carried a USD minimum its own refused total meets; that figure is ignored', ['currency' => $ticker ?? self::ANY_COIN]);
            $own = null;
        }
        $anchor = $own;
        $min = $stated === null ? null : self::toUnits($stated, $decimals, true);
        if ($min !== null && ($min <= $units || $min > self::maxStatedUnits($decimals) || ($own !== null && !self::plausibleStated($min, $own, $currency, $decimals)))) {
            $min = null;
        }
        $key = $this->markerKey($ticker, $currency);
        $old = $this->readMarker($key, $currency);
        $cached = $this->cachedList(self::slot($currency));
        $view = $cached === null ? null : $this->view($cached, $ticker);
        if ($old !== null && !self::lowered($old, $view) && !($anchor !== null && $old['usd'] !== null && $anchor < $old['usd'])) {
            // The older refusal still stands, except for totals a list fetched after it proves
            // enough. Both refusals now share one record: it may be dropped for a lowered
            // minimum only below BOTH anchors (never when either refusal had none).
            $list = $this->listThreshold($view, $currency, $decimals);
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
     * floor it states in the store currency, the exact USD figure, or the worst rate of the EUR
     * band), never an estimate.
     *
     * @param array{at: int, cents: int|null, exact: int|null}|null $view
     */
    private function listThreshold(?array $view, string $currency, int $decimals): MinimumThreshold
    {
        $none = MinimumThreshold::none($currency, $decimals);
        $usdCents = $view['cents'] ?? null;
        if ($usdCents === null) {
            return $none;
        }
        if ($view !== null && $view['exact'] !== null && $decimals === 2 && \in_array($currency, self::LIST_FIATS, true)) {
            // The floor Liddie enforces, stated in the store currency by a list read in it.
            return self::exact($view['exact'], $currency, $decimals);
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

    /**
     * The list read for a store currency: USD and EUR have their own (`?fiat=`), every other
     * currency shares the plain one.
     */
    private static function slot(?string $fiatCurrency): string
    {
        $currency = strtoupper((string) $fiatCurrency);

        return \in_array($currency, self::LIST_FIATS, true) ? $currency : self::PLAIN;
    }

    /** @return array{at: int, data: array<string, string>|null, exact: array<string, string>, short: bool} The list (null data when unknown) and when it was fetched. */
    private function list(string $slot): array
    {
        $cached = $this->cachedList($slot);
        if ($cached !== null) {
            return $this->memo[$slot] = $cached;
        }

        return $this->read($slot);
    }

    /**
     * The list from the memo or a fresh cache entry, without any request; null data inside the
     * failure back-off; null when the cache holds nothing usable.
     *
     * A fallback list (read without the store currency after Liddie could not answer in it)
     * is fresh only for the failure back-off, so the request in the store currency is retried.
     *
     * @return array{at: int, data: array<string, string>|null, exact: array<string, string>, short: bool}|null
     */
    private function cachedList(string $slot): ?array
    {
        if (isset($this->memo[$slot])) {
            return $this->memo[$slot];
        }
        $entry = $this->readEntry($this->listKey($slot), $slot);
        if ($entry === null) {
            return null;
        }
        $age = $this->now() - $entry['at'];
        $fresh = $entry['data'] !== null && !$entry['short'] ? self::FRESH_SECONDS : self::FAILURE_BACKOFF_SECONDS;

        return $age < $fresh ? $entry : null;
    }

    /**
     * @param array{at: int, data: array<string, string>|null, exact: array<string, string>, short: bool} $list
     * @return array{at: int, cents: int|null, exact: int|null}|null Null when the list is unknown; cents null when it does not list the coin.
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

        return ['at' => $at, 'cents' => $minimum === null ? null : self::toUnits($minimum, 2, true), 'exact' => self::pickExact($list, $ticker)];
    }

    /**
     * The floor the list states in its currency for one ticker, in cents; for the payer-picks
     * choice the LOWEST, only when every listed coin states one (else a coin without a stated
     * floor could be the lowest). Null when none is stated.
     *
     * @param array{at: int, data: array<string, string>|null, exact: array<string, string>, short: bool} $list
     */
    private static function pickExact(array $list, ?string $ticker): ?int
    {
        $exact = $list['exact'];
        if ($ticker !== null) {
            return isset($exact[$ticker]) ? self::toUnits($exact[$ticker], 2, true) : null;
        }
        if ($exact === [] || \count($exact) !== \count($list['data'] ?? [])) {
            return null;
        }
        $lowest = null;
        foreach ($exact as $value) {
            $units = self::toUnits($value, 2, true);
            if ($units === null) {
                return null;
            }
            $lowest = $lowest === null ? $units : min($lowest, $units);
        }

        return $lowest;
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

    /**
     * One read of the list for $slot (`?fiat=` for USD and EUR). When Liddie answers that
     * request with a 400 (the currency is not offered) or, in EUR, a 503 (SWEEP_COST_UNPRICED:
     * no EUR rate just now; USD needs none), the plain list is read once instead, and after a
     * 503 it is kept for the back-off only. A network error, a 429 or any other answer is a
     * failed read (back-off, no second request).
     *
     * @return array{usd: array<string, string>, exact: array<string, string>, short: bool}|null
     */
    private function fetch(string $slot): ?array
    {
        $answer = $this->request($slot);
        if ($answer === null) {
            return null;
        }
        if ($slot !== self::PLAIN && ($answer === 400 || ($answer === 503 && $slot === 'EUR'))) {
            $status = $answer;
            $this->logger->log('info', 'Liddie could not state the minimum orders in the store currency; the USD list is used', ['httpStatus' => $status, 'fiat' => $slot]);
            $plain = $this->request(self::PLAIN);
            if (\is_array($plain)) {
                return ['usd' => $plain['usd'], 'exact' => [], 'short' => $status === 503];
            }

            return null;
        }
        if (\is_int($answer)) {
            $this->logger->log('warning', 'Could not read the Liddie minimum orders; coins are shown without a minimum', ['httpStatus' => $answer]);

            return null;
        }

        return $answer + ['short' => false];
    }

    /**
     * @return array{usd: array<string, string>, exact: array<string, string>}|int|null The parsed
     *     list; the HTTP status of a non-2xx answer; null after a network error or a bad body (logged).
     */
    private function request(string $slot): array|int|null
    {
        $url = LiddieClient::ENVIRONMENTS[$this->environment->value]['apiBase'] . '/api/v1/min-orders' . ($slot === self::PLAIN ? '' : '?fiat=' . $slot);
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
            return $status;
        }
        $list = self::parseList($raw, $slot);
        if ($list === null) {
            $this->logger->log('warning', 'Liddie answered the minimum orders read with an unexpected body; coins are shown without a minimum', ['httpStatus' => $status, 'bytes' => \strlen($raw)]);
        }

        return $list;
    }

    // --- The cache (untrusted: everything read is re-validated) -----------------------------

    /**
     * A cache entry of the list, re-validated: null when absent, malformed, foreign or
     * stamped in the future. A stated floor must belong to a listed coin and fit its USD figure
     * again (a forged floor makes the whole entry foreign, so the list is read again).
     *
     * @return array{at: int, data: array<string, string>|null, exact: array<string, string>, short: bool}|null
     */
    private function readEntry(string $key, string $slot): ?array
    {
        $decoded = $this->decode($this->fetchRaw($key));
        if ($decoded === null) {
            return null;
        }
        $data = $decoded['data'];
        if ($data === null) {
            // Only an explicit failure marker suppresses a read; anything else is foreign.
            return $decoded['failed'] === true ? ['at' => $decoded['at'], 'data' => null, 'exact' => [], 'short' => false] : null;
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
        $exact = [];
        $stated = $decoded['exact'] ?? [];
        if (!\is_array($stated) || ($slot === self::PLAIN && $stated !== [])) {
            return null;
        }
        foreach ($stated as $ticker => $value) {
            $usdCents = \is_string($ticker) && isset($minimums[$ticker]) ? self::toUnits($minimums[$ticker], 2, true) : null;
            if ($usdCents === null || !\is_string($value) || !Decimal::isPlainDecimal($value)
                || self::fitsUsd($value, $usdCents, $slot) !== self::toUnits($value, 2, true)) {
                return null;
            }
            $exact[$ticker] = $value;
        }

        return ['at' => $decoded['at'], 'data' => $minimums, 'exact' => $exact, 'short' => $decoded['short'] === true];
    }

    /** @param array{usd: array<string, string>, exact: array<string, string>, short: bool}|null $list */
    private function writeEntry(string $key, ?array $list, int $ttl): void
    {
        if ($list === null) {
            $this->store($key, ['at' => $this->now(), 'failed' => true], $ttl);

            return;
        }
        $entry = ['at' => $this->now(), 'data' => $list['usd']];
        if ($list['exact'] !== []) {
            $entry['exact'] = $list['exact'];
        }
        if ($list['short']) {
            $entry['short'] = true;
        }
        $this->store($key, $entry, $ttl);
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

    /** @return array{at: int, data: mixed, value: mixed, failed: mixed, usd: mixed, keys: mixed, min: mixed, exact: mixed, short: mixed}|null With `at` not in the future. */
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
            'exact' => $decoded['exact'] ?? null,
            'short' => $decoded['short'] ?? null,
        ];
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    /** The plain list keeps the key it always had; a list read in USD or EUR has its own. */
    private function listKey(string $slot): string
    {
        return $this->key($slot === self::PLAIN ? 'list' : 'list|' . $slot);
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
