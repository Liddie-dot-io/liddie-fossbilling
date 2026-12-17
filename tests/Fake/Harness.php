<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Fake;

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
     * Put a fresh published-minimums entry in the cache, as the scheduled check would.
     *
     * @param array<string, string> $usd
     */
    public function seedMinimums(array $usd, bool $ok = true, ?int $at = null): void
    {
        $this->db->execute('DELETE FROM liddie_meta WHERE name = ?', ['minimums:published:sandbox']);
        $this->db->execute('INSERT INTO liddie_meta (name, value) VALUES (?, ?)', [
            'minimums:published:sandbox',
            json_encode(['at' => $at ?? $this->now(), 'ok' => $ok, 'usd' => $usd], JSON_THROW_ON_ERROR),
        ]);
    }

    /** Forget the cached published minimums (a cold cache). */
    public function forgetMinimums(): void
    {
        $this->db->execute('DELETE FROM liddie_meta WHERE name LIKE ?', ['minimums:%']);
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
        $factory = new ApiFactory($this->clock, fn (): Transport => $this->transport, 5.0, 0);

        return new LiddieGateway(GatewayConfig::fromArray(Fixtures::config($coins, $override)), $this->db, $this->billing, $this->log, $this->clock, $factory, fn (): Transport => $this->transport);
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
