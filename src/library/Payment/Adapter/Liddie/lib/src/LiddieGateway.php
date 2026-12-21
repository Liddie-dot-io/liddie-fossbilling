<?php

declare(strict_types=1);

namespace LiddieFOSSBilling;

use LiddieFOSSBilling\Billing\InvoiceBilling;
use LiddieFOSSBilling\Checkout\PaymentReadRecorder;
use LiddieFOSSBilling\Store\MetaCache;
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
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PublishedMinimums;

/**
 * Composition root of the FOSSBilling adapter: one gateway configuration, the adapter's
 * stores and the shared core. Everything FOSSBilling-specific is behind InvoiceBilling and
 * the Database, so the whole money path runs in unit tests against fakes.
 */
final class LiddieGateway
{
    public const PLATFORM = 'fossbilling';
    public const VERSION = '0.2.2';

    private readonly InvoiceOrderStore $orders;
    private readonly EventStore $events;
    private readonly StoreIdentity $identity;
    private readonly ApiFactory $apiFactory;
    private readonly PaymentReadRecorder $readBacks;
    private ?PublishedMinimums $minimums = null;
    /** @var array<string, PluginCore> */
    private array $cores = [];

    /** A payment page never waits longer than this for the published minimums (the core caps it at 5 s). */
    public const MINIMUMS_TIMEOUT_SECONDS = 3.0;

    public function __construct(
        private readonly GatewayConfig $config,
        private readonly Database $db,
        private readonly InvoiceBilling $billing,
        private readonly Logger $logger,
        private readonly Clock $clock,
        ?ApiFactory $apiFactory = null,
        ?PaymentReadRecorder $readBacks = null,
    ) {
        $this->orders = new InvoiceOrderStore($db, $billing, $clock, $config->gatewayId);
        $this->events = new EventStore($db, $clock);
        $this->identity = new StoreIdentity($db);
        // The recorder sees what the core reads, so the payment page reuses the core's read.
        // A caller that brings its own factory wires the recorder into it, else nothing is
        // recorded and the page reads the payment itself.
        $this->readBacks = $readBacks ?? new PaymentReadRecorder();
        $this->apiFactory = $apiFactory ?? new ApiFactory($clock, $this->readBacks->around(static fn (): Transport => new CurlTransport()));
    }

    /** The payments read back from Liddie during this request (display reuse only). */
    public function readBacks(): PaymentReadRecorder
    {
        return $this->readBacks;
    }

    /**
     * The minimum of each coin, from the core prefetch (one public read of the published
     * list, cached in liddie_meta, plus the figures learned from Liddie's own refusals), always
     * in the invoice currency. The one source of every minimum this adapter shows.
     */
    public function minimums(): PublishedMinimums
    {
        return $this->minimums ??= $this->core()->publishedMinimums(new MetaCache($this->db, $this->logger()), self::MINIMUMS_TIMEOUT_SECONDS);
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

    /** The Liddie store id of this installation (the binding of every payment it creates). */
    public function storeId(): string
    {
        return $this->identity->storeId();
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
