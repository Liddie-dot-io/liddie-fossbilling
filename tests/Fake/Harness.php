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

        return new LiddieGateway(GatewayConfig::fromArray(Fixtures::config($coins, $override)), $this->db, $this->billing, $this->log, $this->clock, $factory);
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
