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

    /** USD per EUR assumed at worst, in tenths, when no rate is known. */
    private const EUR_USD_HIGH_TENTHS = 16;

    /** A cache entry stamped further than this in the future is foreign or forged. */
    private const CLOCK_SKEW_SECONDS = 60;

    private const TICKER = '/^[A-Z0-9_]{2,20}$/D';
    private const ISO = '/^[A-Z]{3}$/D';

    private readonly float $timeoutSeconds;

    /** @var array<string, string>|null|false Per-instance memo of usdMinimums(); false when not read yet. */
    private array|null|false $memo = false;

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
        $entry = $this->readEntry($this->listKey());
        if ($entry !== null) {
            $age = $this->now() - $entry['at'];
            if ($entry['data'] !== null && $age < self::FRESH_SECONDS) {
                return $this->memo = $entry['data'];
            }
            if ($entry['data'] === null && $age < self::FAILURE_BACKOFF_SECONDS) {
                return $this->memo = null;
            }
        }

        return $this->refresh();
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
     *
     * @param string|null $ticker The ticker the payment was requested in, when the payer chose one.
     */
    public function learn(PaymentCreationFailed $failure, ?string $ticker): void
    {
        if ($failure->reason !== PaymentCreationFailed::BELOW_MINIMUM || $failure->minimumAmount === null || $failure->minimumCurrency === null) {
            return;
        }
        $currency = strtoupper($failure->minimumCurrency);
        if (preg_match(self::ISO, $currency) !== 1) {
            return;
        }
        $decimals = Terms::fiatDecimals($currency);
        $units = self::toUnits($failure->minimumAmount, $decimals, true);
        if ($units === null || $units < 1 || $units > self::maxStatedUnits($decimals)) {
            return;
        }
        if ($ticker !== null && preg_match(self::TICKER, $ticker) === 1) {
            $this->writeValue($this->statedKey($ticker, $currency), $units, self::STATED_SECONDS);
        }
        $usdCents = $failure->minimumUsd === null ? null : self::toUnits($failure->minimumUsd, 2, true);
        if ($currency === 'USD' || $decimals !== 2 || $usdCents === null || $usdCents < 1) {
            return;
        }
        $rate = intdiv($units * self::RATE_SCALE, $usdCents);
        if ($rate >= self::RATE_MIN && $rate <= self::RATE_MAX) {
            $this->writeValue($this->rateKey($currency), $rate, self::RATE_SECONDS);
        }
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
            $stated = $this->readValue($this->statedKey($ticker, $currency), self::STATED_SECONDS);
            if ($stated !== null && $stated <= self::maxStatedUnits($decimals)) {
                return self::exact($stated, $currency, $decimals);
            }
        }
        if ($usdCents === null) {
            return $none;
        }
        $rate = $decimals === 2 ? $this->readValue($this->rateKey($currency), self::RATE_SECONDS) : null;
        if ($rate !== null && $rate >= self::RATE_MIN && $rate <= self::RATE_MAX) {
            $estimate = intdiv($usdCents * $rate + self::RATE_SCALE - 1, self::RATE_SCALE);

            return new MinimumThreshold(
                $currency,
                $decimals,
                self::unitsText($estimate, $decimals),
                intdiv($estimate * (100 - self::ESTIMATE_MARGIN_PERCENT), 100),
                intdiv($estimate * (100 + self::ESTIMATE_MARGIN_PERCENT) + 99, 100),
            );
        }
        if ($currency !== 'EUR') {
            return $none;
        }
        // No figure in EUR yet: disable only what the band proves (a total under
        // minimum / 1.6 is below even if 1 EUR were worth 1.6 USD), and show no amount.
        return new MinimumThreshold($currency, $decimals, null, intdiv($usdCents * 10 + self::EUR_USD_HIGH_TENTHS - 1, self::EUR_USD_HIGH_TENTHS), null);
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
        $line = $threshold->amount === null ? null : Terms::minimumLine($threshold->amount, $threshold->currency);

        return new MinimumHint($ticker, $status, $threshold->amount, $threshold->currency, $line);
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

    /** Forgets the list and every learned figure of this store and environment (uninstall, tests). */
    public function forget(): void
    {
        $this->cache->delete($this->listKey());
        foreach (['USD', 'EUR'] as $currency) {
            $this->cache->delete($this->rateKey($currency));
            foreach (Terms::tickers() as $ticker) {
                $this->cache->delete($this->statedKey($ticker, $currency));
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

    private function writeValue(string $key, int $value, int $ttl): void
    {
        $this->store($key, ['at' => $this->now(), 'value' => $value], $ttl);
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

    /** @return array{at: int, data: mixed, value: mixed, failed: mixed}|null With `at` not in the future. */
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

        return ['at' => $at, 'data' => $decoded['data'] ?? null, 'value' => $decoded['value'] ?? null, 'failed' => $decoded['failed'] ?? null];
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

    /** Short, platform-safe key (WordPress transient names are limited to 172 characters). */
    private function key(string $what): string
    {
        return 'liddie_min_' . substr(hash('sha256', $this->environment->value . '|' . $this->storeId . '|' . $what), 0, 32);
    }

    private static function exact(int $units, string $currency, int $decimals): MinimumThreshold
    {
        return new MinimumThreshold($currency, $decimals, self::unitsText($units, $decimals), $units, $units);
    }

    /**
     * A plain decimal to whole minor units (a fraction beyond them rounded up for a minimum,
     * down for a total), or null. At most 9 whole digits, so the arithmetic never overflows.
     */
    public static function toUnits(string $value, int $decimals, bool $roundUp): ?int
    {
        if (preg_match('/^(\d{1,9})(?:\.(\d{1,18}))?$/D', $value, $parts) !== 1) {
            return null;
        }
        $fraction = $parts[2] ?? '';
        $units = (int) $parts[1] * self::scale($decimals) + (int) str_pad(substr($fraction, 0, $decimals), $decimals, '0');
        if ($roundUp && trim(substr($fraction, $decimals), '0') !== '') {
            $units++;
        }

        return $units;
    }

    private static function unitsText(int $units, int $decimals): string
    {
        if ($decimals === 0) {
            return (string) $units;
        }
        $scale = self::scale($decimals);

        return intdiv($units, $scale) . '.' . str_pad((string) ($units % $scale), $decimals, '0', STR_PAD_LEFT);
    }

    private static function maxStatedUnits(int $decimals): int
    {
        return (int) self::toUnits(self::MAX_STATED, $decimals, true);
    }

    /** 10 to the power of $decimals (0 to 3 for ISO 4217 minor units), as an int. */
    private static function scale(int $decimals): int
    {
        $scale = 1;
        for ($i = 0; $i < $decimals; $i++) {
            $scale *= 10;
        }

        return $scale;
    }
}
