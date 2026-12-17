<?php

declare(strict_types=1);

namespace LiddieFOSSBilling;

use LiddieFOSSBilling\Billing\InvoiceBilling;
use LiddieFOSSBilling\Checkout\Minimums;
use LiddieFOSSBilling\Config\GatewayConfig;
use LiddieFOSSBilling\Config\GatewaySettingsStore;
use LiddieFOSSBilling\Config\StoreIdentity;
use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Store\EventStore;
use LiddieFOSSBilling\Store\InvoiceOrderStore;
use LiddieFOSSBilling\Vendor\Liddie\Http\CurlTransport;
use LiddieFOSSBilling\Vendor\Liddie\Http\Transport;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFactory;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\LiddieApi;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\PluginCore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;

/**
 * Composition root of the FOSSBilling adapter: one gateway configuration, the adapter's
 * stores and the shared core. Everything FOSSBilling-specific is behind InvoiceBilling and
 * the Database, so the whole money path runs in unit tests against fakes.
 */
final class LiddieGateway
{
    public const PLATFORM = 'fossbilling';
    public const VERSION = '0.1.1';

    private readonly InvoiceOrderStore $orders;
    private readonly EventStore $events;
    private readonly StoreIdentity $identity;
    private readonly ApiFactory $apiFactory;
    /** @var \Closure(): Transport */
    private readonly \Closure $transport;
    private ?Minimums $minimums = null;
    /** @var array<string, PluginCore> */
    private array $cores = [];

    public function __construct(
        private readonly GatewayConfig $config,
        private readonly Database $db,
        private readonly InvoiceBilling $billing,
        private readonly Logger $logger,
        private readonly Clock $clock,
        ?ApiFactory $apiFactory = null,
        ?\Closure $transport = null,
    ) {
        $this->orders = new InvoiceOrderStore($db, $billing, $clock, $config->gatewayId);
        $this->events = new EventStore($db, $clock);
        $this->identity = new StoreIdentity($db);
        $this->apiFactory = $apiFactory ?? new ApiFactory($clock);
        $this->transport = $transport ?? static fn (): Transport => new CurlTransport();
    }

    /** The published and learned minimum payment of each coin (checkout picker). */
    public function minimums(): Minimums
    {
        return $this->minimums ??= new Minimums($this->db, $this->clock, $this->transport, $this->config->environment, $this->logger());
    }

    /** The core, optionally for a checkout in which the payer picked $payCurrency. */
    public function core(?string $payCurrency = null): PluginCore
    {
        $key = $payCurrency ?? '';

        return $this->cores[$key] ??= PluginCore::create(
            new GatewaySettingsStore($this->config, $this->identity, $payCurrency),
            $this->orders,
            $this->events,
            $this->logger,
            self::PLATFORM,
            $this->clock,
            $this->apiFactory,
        );
    }

    /** A client for adapter-level reads (the coin switch at checkout). */
    public function api(): LiddieApi
    {
        return $this->apiFactory->create($this->config->toSettings($this->identity->storeId()));
    }

    public function config(): GatewayConfig
    {
        return $this->config;
    }

    public function orders(): InvoiceOrderStore
    {
        return $this->orders;
    }

    public function events(): EventStore
    {
        return $this->events;
    }

    public function billing(): InvoiceBilling
    {
        return $this->billing;
    }

    public function database(): Database
    {
        return $this->db;
    }

    public function clock(): Clock
    {
        return $this->clock;
    }

    /** The core's redacting logger. */
    public function logger(): Logger
    {
        return $this->core()->logger();
    }
}
