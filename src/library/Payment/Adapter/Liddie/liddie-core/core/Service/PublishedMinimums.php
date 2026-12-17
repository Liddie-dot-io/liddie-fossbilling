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
 *   old one (a minimum that has since dropped must never disable a coin).
 *
 * Currency of the figure: the list is published in USD. A store priced in USD compares
 * exactly. Another currency shows a figure only from what Liddie itself stated: a coded
 * AMOUNT_BELOW_MINIMUM refusal carries the minimum in the order currency AND in USD
 * (learn()). The stated figure of that coin is used for STATED_SECONDS, and the rate the two
 * figures imply converts the other published minimums for RATE_SECONDS, with a margin (an
 * estimate disables a coin only ESTIMATE_MARGIN_PERCENT below it). Without a learned figure a
 * EUR store shows no amount and disables only what a 0.8 to 1.6 USD-per-EUR band proves.
 *
 * A stated figure never outlives what the fresh list says: it is stored with the USD
 * minimum it was stated against, and when the fresh list shows a LOWER USD minimum for the
 * coin (Liddie lowered it) the stated figure is dropped at once. A EUR figure that the fresh
 * USD minimum and the 0.8 to 1.6 band cannot explain (an absurd 19 999 EUR) is not used.
 * Only while the list cannot be read does a stated figure stand on its own.
 *
 * When Liddie refused a total as below the minimum but no usable figure could be kept (no
 * code, another currency, an absurd figure, a lost cache write), rememberRefusal() keeps a
 * short "refused" marker with that total: a total not above it is shown as below (no
 * amount) for REFUSED_MARKER_SECONDS, unless the fresh list proves the total now meets the
 * minimum. Every key this class writes is recorded in a bounded per-store index, so forget()
 * clears every currency without guessing.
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

    /** A minimum Liddie stated in the store currency is trusted for six hours. */
    public const STATED_SECONDS = 21600;

    /** A store-currency-per-USD rate learned from a refusal converts the list for twelve hours. */
    public const RATE_SECONDS = 43200;

    /** A converted (not stated) minimum disables a coin only 2 % below it and hints up to 2 % above it. */
    public const ESTIMATE_MARGIN_PERCENT = 2;

    /** A refusal without a usable figure marks that total (and smaller ones) below for thirty minutes. */
    public const REFUSED_MARKER_SECONDS = 1800;

    /** Keys the per-store index holds at most; the oldest key is deleted from the cache when it is evicted. */
    public const MAX_INDEXED_KEYS = 256;

    /** Rows of the list that are read at most; more is not a minimums list. */
    public const MAX_ROWS = 200;

    /** A published minimum above 10 000 USD is not believed (it would disable a coin on a lie). */
    public const MAX_MINIMUM_USD = '10000';

    /** A stated minimum above 20 000 units of the store currency is not believed (twice the USD cap, any rate in the accepted band). */
    private const MAX_STATED = '20000';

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

    /** @var array<string, string>|null|false Per-instance memo of usdMinimums(); false when not read yet. */
    private array|null|false $memo = false;

    /** Whether this instance already logged an implausible stated figure (one line per render, not per coin). */
    private bool $loggedImplausible = false;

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
        if ($this->memo !== false) {
            return $this->memo;
        }
        $cached = $this->cachedList();
        if ($cached !== false) {
            return $this->memo = $cached;
        }

        return $this->refresh();
    }

    /**
     * The list from a fresh cache entry without any request: the list, null inside the
     * failure back-off, false when the cache holds nothing usable.
     *
     * @return array<string, string>|null|false
     */
    private function cachedList(): array|null|false
    {
        if ($this->memo !== false) {
            return $this->memo;
        }
        $entry = $this->readEntry($this->listKey());
        if ($entry !== null) {
            $age = $this->now() - $entry['at'];
            if ($entry['data'] !== null && $age < self::FRESH_SECONDS) {
                return $entry['data'];
            }
            if ($entry['data'] === null && $age < self::FAILURE_BACKOFF_SECONDS) {
                return null;
            }
        }

        return false;
    }

    /**
     * Reads the list now, whatever the cache holds (a scheduled task may call it to keep the
     * cache warm so a checkout render never waits). Never throws.
     *
     * @return array<string, string>|null
     */
    public function refresh(): ?array
    {
        $minimums = $this->fetch();
        $this->writeEntry($this->listKey(), $minimums, $minimums === null ? self::FAILURE_BACKOFF_SECONDS : self::FRESH_SECONDS);

        return $this->memo = $minimums;
    }

    /** The published USD minimum of one ticker, or the LOWEST of all when $ticker is null (the payer picks on Liddie). */
    public function usdMinimum(?string $ticker): ?string
    {
        $all = $this->usdMinimums();
        if ($all === null) {
            return null;
        }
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
     * Remembers what a coded below-minimum refusal stated: the exact minimum of the coin in
     * the order currency, and the store-currency-per-USD rate implied by its two figures.
     * Both come from one Liddie answer the core already validated; anything odd is ignored.
     * The stated figure is kept with the USD minimum it was stated against (the refusal's own
     * USD figure, else the cached list's), so a later list showing a lower minimum drops it.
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
        $usdCents = $failure->minimumUsd === null ? null : self::toUnits($failure->minimumUsd, 2, true);
        $usdCents = $usdCents !== null && $usdCents >= 1 && $usdCents <= self::maxUsdCents() ? $usdCents : null;
        if ($usdCents !== null && !self::plausibleStated($units, $usdCents, $currency, $decimals)) {
            // The refusal's two figures contradict each other: keep neither.
            return false;
        }
        $kept = false;
        if ($ticker !== null && preg_match(self::TICKER, $ticker) === 1) {
            $anchor = $usdCents ?? $this->cachedUsdCents($ticker);
            $entry = ['at' => $this->now(), 'value' => $units];
            if ($anchor !== null) {
                $entry['usd'] = $anchor;
            }
            $this->write($this->statedKey($ticker, $currency), $entry, self::STATED_SECONDS);
            $stated = $this->readStated($ticker, $currency);
            $kept = $stated !== null && $stated['units'] === $units;
        }
        if ($currency === 'USD' || $decimals !== 2 || $usdCents === null) {
            return $kept;
        }
        $rate = intdiv($units * self::RATE_SCALE, $usdCents);
        if ($rate >= self::RATE_MIN && $rate <= self::RATE_MAX) {
            $this->write($this->rateKey($currency), ['at' => $this->now(), 'value' => $rate], self::RATE_SECONDS);
        }

        return $kept;
    }

    /**
     * Remembers a below-minimum refusal of $total so the next checkout can disable the coin
     * before the click: the figure Liddie stated when one can be kept (learn()), else a short
     * "refused without a figure" marker (learnRefusedWithoutFigure()). Only a CERTAIN
     * below-minimum refusal marks a total; a code-less one that only probably means the
     * minimum is not marked. Never throws.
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
        $this->learn($failure, $ticker);
        if ($this->assess($ticker, $fiatCurrency, $total)->isDisabled()) {
            return true;
        }
        if (!$failure->minimumCertain) {
            return false;
        }
        $this->learnRefusedWithoutFigure($ticker, $fiatCurrency, $total);

        return $this->assess($ticker, $fiatCurrency, $total)->isDisabled();
    }

    /**
     * Marks $total (and any smaller total) of this coin and currency as refused below the
     * minimum for REFUSED_MARKER_SECONDS, without a figure: Liddie refused it, so its minimum
     * is above it. A later, larger refusal raises the mark; a smaller one never lowers it
     * while it lasts. A fresh list that proves the total meets the minimum overrides it.
     * Ignored for an odd ticker, currency or total, or a total above the stated-figure cap.
     *
     * @param string|null $ticker The coin; null when the payer picks on Liddie.
     * @return bool True when the mark was written and read back.
     */
    public function learnRefusedWithoutFigure(?string $ticker, string $fiatCurrency, string $total): bool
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
        $key = $this->markerKey($ticker, $currency);
        $current = $this->readValue($key, self::REFUSED_MARKER_SECONDS);
        if ($current !== null && $current >= $units) {
            return true;
        }
        $this->write($key, ['at' => $this->now(), 'value' => $units], self::REFUSED_MARKER_SECONDS);

        return $this->readValue($key, self::REFUSED_MARKER_SECONDS) === $units;
    }

    /** The thresholds of one coin (null: the payer picks on Liddie, so the lowest minimum) in the store currency. */
    public function threshold(?string $ticker, string $fiatCurrency): MinimumThreshold
    {
        $currency = strtoupper($fiatCurrency);
        $decimals = Terms::fiatDecimals($currency);
        $none = MinimumThreshold::none($currency, $decimals);
        if (preg_match(self::ISO, $currency) !== 1) {
            return $none;
        }
        $minimumUsd = $this->usdMinimum($ticker);
        $usdCents = $minimumUsd === null ? null : self::toUnits($minimumUsd, 2, true);
        if ($currency === 'USD') {
            return $usdCents === null ? $none : self::exact($usdCents, $currency, $decimals);
        }
        if ($ticker !== null) {
            $stated = $this->usableStated($ticker, $currency, $decimals, $usdCents);
            if ($stated !== null) {
                return self::exact($stated, $currency, $decimals);
            }
        }
        if ($usdCents === null) {
            return $none;
        }
        $rate = $decimals === 2 ? $this->readValue($this->rateKey($currency), self::RATE_SECONDS) : null;
        if ($rate !== null && $rate >= self::RATE_MIN && $rate <= self::RATE_MAX) {
            $estimate = intdiv($usdCents * $rate + self::RATE_SCALE - 1, self::RATE_SCALE);

            $hint = intdiv($estimate * (100 + self::ESTIMATE_MARGIN_PERCENT) + 99, 100);

            return new MinimumThreshold(
                $currency,
                $decimals,
                Decimal::fromUnits($estimate, $decimals),
                intdiv($estimate * (100 - self::ESTIMATE_MARGIN_PERCENT), 100),
                $hint,
                $hint,
            );
        }
        if ($currency !== 'EUR') {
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
            intdiv($usdCents * 10 + self::EUR_USD_LOW_TENTHS - 1, self::EUR_USD_LOW_TENTHS),
        );
    }

    /**
     * The coin's stated figure when it may be used: always while the list is unreadable
     * ($usdCents null); with a fresh list only when the list does not show a lower USD
     * minimum than the one it was stated against (then it is deleted) and, for EUR, when the
     * band can explain it.
     */
    private function usableStated(string $ticker, string $currency, int $decimals, ?int $usdCents): ?int
    {
        $stated = $this->readStated($ticker, $currency);
        if ($stated === null) {
            return null;
        }
        if ($usdCents === null) {
            return $stated['units'];
        }
        if ($stated['usd'] !== null && $usdCents < $stated['usd']) {
            $this->cache->delete($this->statedKey($ticker, $currency));
            $this->logger->log('info', 'Liddie lowered a minimum since it was stated; the stated figure is no longer used', ['currency' => $ticker]);

            return null;
        }
        if (!self::plausibleStated($stated['units'], $usdCents, $currency, $decimals)) {
            if (!$this->loggedImplausible) {
                $this->loggedImplausible = true;
                $this->logger->log('warning', 'A stated minimum does not fit the published minimum; it is not used to disable a coin', ['currency' => $ticker]);
            }

            return null;
        }

        return $stated['units'];
    }

    /**
     * Where an order total stands for one coin, with the line to print. Never throws.
     *
     * @param string $total Plain decimal total in $fiatCurrency.
     */
    public function assess(?string $ticker, string $fiatCurrency, string $total): MinimumHint
    {
        $threshold = $this->threshold($ticker, $fiatCurrency);
        $status = self::status($threshold, $total);
        if ($status !== MinimumCheck::BELOW && $this->refusedBefore($ticker, $threshold, $total)) {
            $status = MinimumCheck::BELOW;
        }
        $line = $threshold->amount === null ? null : Terms::minimumLine($threshold->amount, $threshold->currency);

        return new MinimumHint($ticker, $status, $threshold->amount, $threshold->currency, $line);
    }

    /** Whether a live "refused without a figure" marker covers $total and nothing fresh proves it now meets the minimum. */
    private function refusedBefore(?string $ticker, MinimumThreshold $threshold, string $total): bool
    {
        if (preg_match(self::ISO, $threshold->currency) !== 1 || ($ticker !== null && preg_match(self::TICKER, $ticker) !== 1)) {
            return false;
        }
        $units = self::toUnits($total, $threshold->decimals, false);
        if ($units === null) {
            return false;
        }
        $marked = $this->readValue($this->markerKey($ticker, $threshold->currency), self::REFUSED_MARKER_SECONDS);
        if ($marked === null || $marked > self::maxStatedUnits($threshold->decimals) || $units > $marked) {
            return false;
        }

        return !$threshold->provesMet($units);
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
     * environment, in every currency (uninstall, tests): every key written is in the index.
     * USD and EUR keys are also cleared by name, for entries written before the index.
     */
    public function forget(): void
    {
        foreach ($this->readIndex() as $key) {
            $this->cache->delete($key);
        }
        $this->cache->delete($this->indexKey());
        $this->cache->delete($this->listKey());
        foreach (['USD', 'EUR'] as $currency) {
            $this->cache->delete($this->rateKey($currency));
            $this->cache->delete($this->markerKey(null, $currency));
            foreach (Terms::tickers() as $ticker) {
                $this->cache->delete($this->statedKey($ticker, $currency));
                $this->cache->delete($this->markerKey($ticker, $currency));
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

    /**
     * A cache entry of the list, re-validated (the cache is not trusted): null when absent,
     * malformed, foreign or stamped in the future.
     *
     * @return array{at: int, data: array<string, string>|null}|null
     */
    private function readEntry(string $key): ?array
    {
        $decoded = $this->decode($this->cache->get($key));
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

    /** A learned whole number still within its lifetime, or null. */
    private function readValue(string $key, int $lifetime): ?int
    {
        $decoded = $this->decode($this->cache->get($key));
        $value = $decoded['value'] ?? null;
        if ($decoded === null || !\is_int($value) || $value < 1 || $this->now() - $decoded['at'] >= $lifetime) {
            return null;
        }

        return $value;
    }

    /**
     * The stated figure of a coin (re-validated, within its lifetime and the cap) with the
     * USD cents it was stated against, when known.
     *
     * @return array{units: int, usd: int|null}|null
     */
    private function readStated(string $ticker, string $currency): ?array
    {
        $decoded = $this->decode($this->cache->get($this->statedKey($ticker, $currency)));
        $units = $decoded['value'] ?? null;
        if ($decoded === null || !\is_int($units) || $units < 1 || $this->now() - $decoded['at'] >= self::STATED_SECONDS
            || $units > self::maxStatedUnits(Terms::fiatDecimals($currency))) {
            return null;
        }
        $usd = $decoded['usd'];

        return ['units' => $units, 'usd' => \is_int($usd) && $usd >= 1 && $usd <= self::maxUsdCents() ? $usd : null];
    }

    /** The USD cents of one coin from the cached list, without a request; null when not cached. */
    private function cachedUsdCents(string $ticker): ?int
    {
        $list = $this->cachedList();
        $minimum = \is_array($list) ? ($list[$ticker] ?? null) : null;

        return $minimum === null ? null : self::toUnits($minimum, 2, true);
    }

    /**
     * Writes a learned entry and records its key in the index, so forget() can find it.
     *
     * @param array<string, mixed> $entry
     */
    private function write(string $key, array $entry, int $ttl): void
    {
        $this->store($key, $entry, $ttl);
        $this->index($key);
    }

    private function index(string $key): void
    {
        $keys = $this->readIndex();
        if (\in_array($key, $keys, true)) {
            return;
        }
        $keys[] = $key;
        while (\count($keys) > self::MAX_INDEXED_KEYS) {
            // Evicted from the index means deleted from the cache: forget() never misses a key.
            $evicted = array_shift($keys);
            $this->cache->delete($evicted);
        }
        $this->store($this->indexKey(), ['at' => $this->now(), 'keys' => $keys], self::RATE_SECONDS);
    }

    /** @return list<string> The keys recorded for this store and environment; anything malformed is dropped. */
    private function readIndex(): array
    {
        $keys = $this->decode($this->cache->get($this->indexKey()))['keys'] ?? null;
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

    /** @return array{at: int, data: mixed, value: mixed, failed: mixed, usd: mixed, keys: mixed}|null With `at` not in the future. */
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

    /**
     * Whether a stated minimum ($units in the store currency) can be explained by the USD
     * minimum $usdCents. EUR must fit the 0.8 to 1.6 USD-per-EUR band (one cent of rounding
     * either way); for other currencies the core knows no band and accepts it.
     */
    private static function plausibleStated(int $units, int $usdCents, string $currency, int $decimals): bool
    {
        if ($currency !== 'EUR' || $decimals !== 2) {
            return true;
        }

        // units / usdCents must lie within 10/16 to 10/8 EUR per USD.
        return ($units + 1) * self::EUR_USD_HIGH_TENTHS >= $usdCents * 10
            && ($units - 1) * self::EUR_USD_LOW_TENTHS <= $usdCents * 10;
    }

    /**
     * A plain decimal to whole minor units (a fraction beyond them rounded up for a minimum,
     * down for a total), or null. Kept for adapters; same as Decimal::toUnits().
     */
    public static function toUnits(string $value, int $decimals, bool $roundUp): ?int
    {
        return Decimal::toUnits($value, $decimals, $roundUp);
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
