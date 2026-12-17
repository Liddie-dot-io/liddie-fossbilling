<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Checkout;

use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\Db\Schema;
use LiddieFOSSBilling\Vendor\Liddie\Http\Transport;
use LiddieFOSSBilling\Vendor\Liddie\Http\TransportException;
use LiddieFOSSBilling\Vendor\Liddie\LiddieClient;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\MinimumAmountChecker;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\MinimumCheck;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * The minimum payment of each coin, for the checkout picker.
 *
 * Two sources, both advisory display data that never decide anything about money (Liddie
 * still refuses a payment below its minimum, and that refusal is explained to the payer):
 *
 * - Published: ONE public read of GET /api/v1/min-orders (no key sent), the USD minimum of
 *   every coin, kept in liddie_meta for TTL seconds and refreshed by the scheduled check. A
 *   cold cache costs one short request while the payment page renders, never one per coin.
 *   A failed read is remembered for UNKNOWN_TTL seconds, so an unreachable Liddie costs one
 *   short request per two minutes at most.
 * - Learned: the exact minimum Liddie stated in the invoice currency in a coded refusal
 *   (CodedMinimum), kept for LEARNED_TTL seconds. Accepted only when it agrees with the
 *   published USD minimum through the exchange-rate band, so one lying answer cannot
 *   disable a coin.
 *
 * An unknown minimum never disables or hides a coin.
 */
final class Minimums
{
    public const TTL = 900;
    public const UNKNOWN_TTL = 120;
    public const LEARNED_TTL = 3600;
    public const RENDER_TIMEOUT_SECONDS = 3.0;
    public const REFRESH_TIMEOUT_SECONDS = 10.0;
    private const MAX_LEARNED = 64;

    /** 1 EUR is assumed to be worth between 0.8 and 1.6 USD (the core's band, in tenths). */
    private const EUR_USD_LOW_TENTHS = 8;
    private const EUR_USD_HIGH_TENTHS = 16;

    /** @var array<string, string>|null Published minimums read during this request. */
    private ?array $published = null;

    /**
     * @param \Closure(): Transport $transport
     */
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly \Closure $transport,
        private readonly Environment $environment,
        private readonly Logger $logger,
    ) {
        Schema::ensure($db);
    }

    /**
     * Published USD minimum per coin (plain decimals). Empty when unknown.
     *
     * @return array<string, string>
     */
    public function published(): array
    {
        if ($this->published !== null) {
            return $this->published;
        }
        $cached = $this->readPublished();
        if ($cached !== null) {
            return $this->published = $cached;
        }

        return $this->published = $this->fetchAndStore(self::RENDER_TIMEOUT_SECONDS) ?? [];
    }

    /**
     * Re-read the published minimums when the cached list is older than $minAgeSeconds or
     * missing (the scheduled check, every 5 minutes). True when nothing was needed or Liddie answered.
     */
    public function refreshIfStale(int $minAgeSeconds = 600): bool
    {
        $value = $this->get($this->key('published'));
        $at = \is_array($value) && \is_int($value['at'] ?? null) ? $value['at'] : null;
        $age = $at === null ? null : $this->now() - $at;
        if ($age !== null && $age >= 0 && $age < $minAgeSeconds && ($value['ok'] ?? null) === true) {
            return true;
        }

        return $this->refresh();
    }

    /** Re-read the published minimums. True when Liddie answered. */
    public function refresh(): bool
    {
        $fresh = $this->fetchAndStore(self::REFRESH_TIMEOUT_SECONDS);
        $this->published = $fresh ?? $this->published;

        return $fresh !== null;
    }

    /** Remember the exact minimum Liddie stated for a coin in a coded refusal. */
    public function learn(string $coin, CodedMinimum $minimum): void
    {
        if (!CoinCatalogue::isKnown($coin)) {
            return;
        }
        if (!$this->corroborated($coin, $minimum)) {
            return;
        }
        $entries = $this->readLearned();
        unset($entries[$coin . '|' . $minimum->currency]);
        $entries[$coin . '|' . $minimum->currency] = ['amount' => $minimum->amount, 'at' => $this->now()];
        $this->put($this->key('learned'), ['entries' => \array_slice($entries, -self::MAX_LEARNED, null, true)]);
    }

    /**
     * Whether a minimum from a coded refusal agrees with the published USD minimum of the coin
     * (through the exchange-rate band). Unknown published figure: accepted (the refusal itself
     * came from Liddie). A disagreeing figure is logged and never shown or remembered.
     */
    public function corroborated(string $coin, CodedMinimum $minimum): bool
    {
        $usd = $this->published()[$coin] ?? null;
        if ($usd === null || self::agrees($minimum, $usd)) {
            return true;
        }
        $this->logger->log('warning', 'Ignored a minimum from a Liddie refusal that disagrees with the published minimum', ['payCurrency' => $coin, 'minimumCurrency' => $minimum->currency]);

        return false;
    }

    /** The exact minimum Liddie stated recently for this coin in this currency, if any. */
    public function learned(string $coin, string $currency): ?CodedMinimum
    {
        $entry = $this->readLearned()[$coin . '|' . strtoupper($currency)] ?? null;
        if ($entry === null) {
            return null;
        }
        $age = $this->now() - $entry['at'];
        if ($age < 0 || $age > self::LEARNED_TTL) {
            return null;
        }

        return CodedMinimum::of($entry['amount'], $currency);
    }

    /** Where the invoice total stands against the minimum of one coin. */
    public function forCoin(string $coin, string $currency, string $total): MinimumStatus
    {
        if (!Decimal::isPlainDecimal($total)) {
            return MinimumStatus::unknown();
        }
        $learned = $this->learned($coin, $currency);
        if ($learned !== null) {
            return new MinimumStatus($learned->isAbove($total, $currency) ? MinimumCheck::BELOW : MinimumCheck::MET, $learned);
        }

        return self::againstUsd($this->published()[$coin] ?? null, $currency, $total);
    }

    /**
     * The payer chooses the coin on the Liddie checkout page: the total is below only when it
     * is below the LOWEST published minimum of every coin.
     */
    public function forAnyCoin(string $currency, string $total): MinimumStatus
    {
        if (!Decimal::isPlainDecimal($total)) {
            return MinimumStatus::unknown();
        }
        $lowest = null;
        foreach ($this->published() as $usd) {
            if ($lowest === null || Decimal::compare($usd, $lowest) < 0) {
                $lowest = $usd;
            }
        }

        return self::againstUsd($lowest, $currency, $total);
    }

    /**
     * Parses the public list answer: rows of {currency, minAmountUsd}. Anything malformed
     * (wrong types, non-positive or absurd figures, unknown tickers) is dropped.
     *
     * @return array<string, string>
     */
    public static function parse(string $raw): array
    {
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        $rows = \is_array($decoded) && \is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        $result = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || !\is_string($row['currency'] ?? null) || !CoinCatalogue::isKnown($row['currency'])) {
                continue;
            }
            $minimum = CodedMinimum::of($row['minAmountUsd'] ?? null, 'USD');
            if ($minimum !== null) {
                $result[$row['currency']] = $minimum->amount;
            }
        }

        return $result;
    }

    private static function againstUsd(?string $usd, string $currency, string $total): MinimumStatus
    {
        $figure = $usd === null ? null : CodedMinimum::of($usd, 'USD');
        if ($figure === null) {
            return MinimumStatus::unknown();
        }
        $status = MinimumAmountChecker::compare(strtoupper($currency), $total, $figure->amount);

        return new MinimumStatus($status, $status === MinimumCheck::UNKNOWN ? null : $figure);
    }

    /** A minimum stated in EUR must be the USD minimum converted at a rate inside the band. */
    private static function agrees(CodedMinimum $minimum, string $usd): bool
    {
        if ($minimum->currency === 'USD') {
            return Decimal::equals($minimum->display(), CodedMinimum::twoDecimalsUp($usd));
        }
        $usdTenths = Decimal::multiplyBy($usd, 10);

        // usd / 1.6 <= eur <= usd / 0.8
        return Decimal::compare(Decimal::multiplyBy($minimum->amount, self::EUR_USD_HIGH_TENTHS), $usdTenths) >= 0
            && Decimal::compare(Decimal::multiplyBy($minimum->amount, self::EUR_USD_LOW_TENTHS), $usdTenths) <= 0;
    }

    /** @return array<string, string>|null Null when Liddie could not be read. */
    private function fetchAndStore(float $timeoutSeconds): ?array
    {
        $minimums = $this->fetch($timeoutSeconds);
        $this->put($this->key('published'), ['at' => $this->now(), 'ok' => $minimums !== null, 'usd' => $minimums ?? []]);

        return $minimums;
    }

    /** @return array<string, string>|null */
    private function fetch(float $timeoutSeconds): ?array
    {
        $url = LiddieClient::ENVIRONMENTS[$this->environment->value]['apiBase'] . '/api/v1/min-orders';
        try {
            [$status, $raw] = ($this->transport)()->send('GET', $url, ['Accept' => 'application/json'], null, $timeoutSeconds);
        } catch (TransportException $e) {
            $this->logger->log('warning', 'Could not read the Liddie minimum payments (network)', ['exception' => $e::class]);

            return null;
        }
        if ($status !== 200) {
            $this->logger->log('warning', 'Could not read the Liddie minimum payments', ['httpStatus' => $status]);

            return null;
        }

        return self::parse($raw);
    }

    /** @return array<string, string>|null Null when there is no fresh entry. */
    private function readPublished(): ?array
    {
        $value = $this->get($this->key('published'));
        if ($value === null || !\is_int($value['at'] ?? null)) {
            return null;
        }
        $ok = ($value['ok'] ?? null) === true;
        $age = $this->now() - $value['at'];
        if ($age < 0 || $age > ($ok ? self::TTL : self::UNKNOWN_TTL)) {
            return null;
        }
        $minimums = [];
        foreach (\is_array($value['usd'] ?? null) ? $value['usd'] : [] as $coin => $usd) {
            $figure = \is_string($coin) && CoinCatalogue::isKnown($coin) ? CodedMinimum::of($usd, 'USD') : null;
            if ($figure !== null) {
                $minimums[$coin] = $figure->amount;
            }
        }

        return $minimums;
    }

    /** @return array<string, array{amount: string, at: int}> */
    private function readLearned(): array
    {
        $value = $this->get($this->key('learned'));
        $entries = [];
        foreach (\is_array($value['entries'] ?? null) ? $value['entries'] : [] as $key => $entry) {
            if (\is_string($key) && preg_match('/^[A-Z0-9_]{2,20}\|(USD|EUR)$/D', $key) === 1 && \is_array($entry)
                && \is_string($entry['amount'] ?? null) && \is_int($entry['at'] ?? null) && CodedMinimum::of($entry['amount'], substr($key, -3)) !== null) {
                $entries[$key] = ['amount' => $entry['amount'], 'at' => $entry['at']];
            }
        }

        return $entries;
    }

    private function key(string $kind): string
    {
        return 'minimums:' . $kind . ':' . $this->environment->value;
    }

    /** @return array<array-key, mixed>|null */
    private function get(string $name): ?array
    {
        $row = $this->db->fetchRow('SELECT value FROM liddie_meta WHERE name = ?', [$name]);
        if ($row === null) {
            return null;
        }
        try {
            $value = json_decode(Row::str($row['value']), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($value) ? $value : null;
    }

    /**
     * Cache write. The figures are display data: a failed write is logged and the page goes
     * on (it only means the next page view reads the list again), never a broken payment page.
     *
     * @param array<string, mixed> $value
     */
    private function put(string $name, array $value): void
    {
        try {
            $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if ($this->db->execute('UPDATE liddie_meta SET value = ? WHERE name = ?', [$json, $name]) === 0) {
                $this->db->execute($this->db->insertIgnore() . ' INTO liddie_meta (name, value) VALUES (?, ?)', [$name, $json]);
            }
        } catch (\JsonException | \PDOException | \RuntimeException $e) {
            $this->logger->log('warning', 'Could not cache the Liddie minimum payments: ' . $e->getMessage(), ['exception' => $e::class]);
        }
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
