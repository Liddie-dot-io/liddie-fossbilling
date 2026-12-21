<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Fake;

use LiddieFOSSBilling\Checkout\PaymentReadRecorder;
use LiddieFOSSBilling\Config\GatewayConfig;
use LiddieFOSSBilling\Db\PdoDatabase;
use LiddieFOSSBilling\Db\Schema;
use LiddieFOSSBilling\LiddieGateway;
use LiddieFOSSBilling\Vendor\Liddie\Http\Transport;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFactory;

/**
 * Wires a real LiddieGateway (and so the real core and SDK client) to an SQLite database,
 * an in-memory FOSSBilling invoice side and a scripted HTTP transport.
 */
final class Harness
{
    public PdoDatabase $db;
    public FakeBilling $billing;
    public RecordingLogger $log;
    public FakeClock $clock;
    public ScriptedTransport $transport;

    public function __construct()
    {
        $pdo = new \PDO('sqlite::memory:');
        $this->db = new PdoDatabase($pdo);
        Schema::ensure($this->db);
        $this->db->execute('INSERT INTO liddie_meta (name, value) VALUES (?, ?)', ['store_id', Fixtures::STORE]);
        $this->billing = new FakeBilling();
        $this->log = new RecordingLogger();
        $this->clock = new FakeClock();
        $this->transport = new ScriptedTransport([]);
        $this->seedMinimums(self::PUBLISHED_MINIMUMS);
    }

    /** The sandbox's published USD minimums (GET /api/v1/min-orders, measured 2026-12-17). */
    public const PUBLISHED_MINIMUMS = [
        'BTC' => '25', 'USDT_TRC20' => '25', 'USDT_ERC20' => '25', 'USDC_ERC20' => '25',
        'ETH' => '10', 'MATIC' => '10', 'BNB' => '10', 'ETH_BASE' => '10', 'AVAX' => '10',
        'LTC' => '5', 'DOGE' => '5', 'DASH' => '5', 'BCH' => '5', 'SOL' => '5', 'XRP' => '5', 'TRX' => '5',
        'USDT_POLYGON' => '5', 'USDT_BSC' => '5', 'USDC_SOL' => '5',
    ];

    /**
     * Put fresh published-minimums lists in the cache, as the scheduled check would: one
     * scripted read each of GET /api/v1/min-orders, ?fiat=USD and ?fiat=EUR (the lists a
     * checkout in each currency reads) through the core prefetch. Without $eur the rows carry
     * only the USD figure (an API that states no floor in the store currency: the EUR band
     * applies); with it, the ?fiat=EUR rows also state the exact minimumAmount in EUR, as the
     * live API does (measured 2026-12-20: BTC 23, ETH 9.20, LTC 4.60 for 25/10/5 USD).
     *
     * @param array<string, string> $usd
     * @param array<string, string>|null $eur Exact EUR floors per ticker (a subset of $usd).
     */
    public function seedMinimums(array $usd, ?array $eur = null): void
    {
        $plain = [];
        $stated = [];
        foreach ($usd as $ticker => $minimum) {
            $plain[] = ['currency' => $ticker, 'minAmountUsd' => (float) $minimum];
            $stated[] = isset($eur[$ticker])
                ? ['currency' => $ticker, 'minAmountUsd' => (float) $minimum, 'minimumAmount' => (float) $eur[$ticker], 'minimumCurrency' => 'EUR', 'minimumUsd' => (float) $minimum]
                : ['currency' => $ticker, 'minAmountUsd' => (float) $minimum];
        }
        $saved = $this->transport;
        $this->transport = new ScriptedTransport([
            ScriptedTransport::json(200, ['ok' => true, 'data' => $plain]),
            ScriptedTransport::json(200, ['ok' => true, 'data' => $plain]),
            ScriptedTransport::json(200, ['ok' => true, 'data' => $stated]),
        ]);
        $minimums = $this->gateway()->minimums();
        $minimums->refresh();
        $minimums->refresh('USD');
        $minimums->refresh('EUR');
        $this->transport = $saved;
    }

    /** Forget the cached published minimums and every learned figure (a cold cache). */
    public function forgetMinimums(): void
    {
        $this->gateway()->minimums()->forget();
    }

    /**
     * @param list<array{0: int, 1: string}|\LiddieFOSSBilling\Vendor\Liddie\Http\TransportException> $script
     */
    public function script(array $script): void
    {
        $this->transport = new ScriptedTransport($script);
    }

    /**
     * @param list<string> $coins
     * @param array<string, mixed> $override
     */
    public function gateway(array $coins = ['LTC'], array $override = []): LiddieGateway
    {
        // Wired like production (LiddieGateway's default factory): the recorder wraps the transport.
        $readBacks = new PaymentReadRecorder();
        $factory = new ApiFactory($this->clock, $readBacks->around(fn (): Transport => $this->transport), 5.0, 0);

        return new LiddieGateway(GatewayConfig::fromArray(Fixtures::config($coins, $override)), $this->db, $this->billing, $this->log, $this->clock, $factory, $readBacks);
    }

    public function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    /** @return array<string, mixed>|null */
    public function row(int $invoiceId = Fixtures::INVOICE): ?array
    {
        return $this->db->fetchRow('SELECT * FROM liddie_invoice WHERE invoice_id = ?', [$invoiceId]);
    }
}
