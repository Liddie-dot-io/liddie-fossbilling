<?php

declare(strict_types=1);

/**
 * Liddie module for FOSSBilling: install hook, the cron hook and the admin actions.
 *
 * Copyright 2026 Liddie. SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Liddie;

use FOSSBilling\InjectionAwareInterface;
use LiddieFOSSBilling\Admin\Dashboard;
use LiddieFOSSBilling\Admin\DefaultTitle;
use LiddieFOSSBilling\Admin\LifetimeMinutes;
use LiddieFOSSBilling\Admin\InstalledVersion;
use LiddieFOSSBilling\Admin\Maintenance;
use LiddieFOSSBilling\Admin\StoreAlerts;
use LiddieFOSSBilling\Db\Schema;
use LiddieFOSSBilling\LiddieGateway;
use LiddieFOSSBilling\Platform\FossFactory;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\ConnectionStatus;

require_once \dirname(__DIR__, 2) . '/library/Payment/Adapter/Liddie/lib/bootstrap.php';

class Service implements InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View Liddie payments'),
                'description' => __trans('Allows the staff member to see the Liddie payment list and the connection status.'),
            ],
            'manage' => [
                'type' => 'bool',
                'display_name' => __trans('Manage Liddie payments'),
                'description' => __trans('Allows the staff member to test the connection, run the payment check and clear review flags.'),
            ],
            // FOSSBilling's standard permission for the Settings action of the Extensions list,
            // which opens the Liddie page (templates/admin/mod_liddie_settings.html.twig).
            'manage_settings' => [],
        ];
    }

    /** Creates the adapter's tables. They are kept on uninstall: they record which payment paid which invoice. */
    public function install(): bool
    {
        Schema::ensure(FossFactory::database($this->requireDi()));
        DefaultTitle::apply(FossFactory::database($this->requireDi()));
        LifetimeMinutes::apply(FossFactory::database($this->requireDi()));

        return true;
    }

    public function uninstall(): bool
    {
        $this->requireDi()['logger']->info('Liddie module uninstalled; the liddie_* tables were kept as the payment audit trail.');

        return true;
    }

    /**
     * Runs after every FOSSBilling cron run (every 5 minutes with the standard crontab): the
     * safety net that settles invoices whose webhook was lost. It never breaks the cron.
     */
    public static function onAfterAdminCronRun(\Box_Event $event): void
    {
        $di = $event->getDi();
        if (!$di instanceof \Pimple\Container) {
            return;
        }
        try {
            $service = new self();
            $service->setDi($di);
            $service->runPaymentCheck();
            // After an upgrade of the extension files, the Extensions list shows the new version.
            InstalledVersion::record(FossFactory::database($di));
            // A gateway installed after the module still carries FOSSBilling's install name.
            DefaultTitle::apply(FossFactory::database($di));
            // A lifetime saved in seconds (up to 0.2.1) moves to the minutes field.
            LifetimeMinutes::apply(FossFactory::database($di));
        } catch (\Throwable $e) {
            $di['logger']->err('Liddie: the scheduled payment check failed: ' . $e::class);
        }
    }

    /**
     * @return array{ran: bool, checked: int, paid: int, held: int, failures: int, stopped: ?string, completed: int, stillDue: int}
     */
    public function runPaymentCheck(): array
    {
        $gateway = $this->gateway();
        if ($gateway === null) {
            return ['ran' => false, 'checked' => 0, 'paid' => 0, 'held' => 0, 'failures' => 0, 'stopped' => 'not_configured', 'completed' => 0, 'stillDue' => 0];
        }

        return ['ran' => true] + (new Maintenance($gateway))->run();
    }

    /**
     * The key check, plus what the store's setup will make Liddie refuse even with a valid
     * key: invoice currencies Liddie does not take, and refusals already recorded (an invoice
     * currency that is not the account's display currency). A valid key with such a problem
     * answers ok with warnings, never a plain "Connected".
     *
     * @return array{ok: bool, status: string, message: string, httpStatus: ?int, secret: string, warnings: list<string>}
     */
    public function testConnection(): array
    {
        $di = $this->requireDi();
        $primary = FossFactory::primaryGateway($di);
        if ($primary === null) {
            return ['ok' => false, 'status' => 'not_installed', 'message' => __trans('Install the Liddie payment gateway first (Settings, Payment gateways).'), 'httpStatus' => null, 'secret' => 'missing', 'warnings' => []];
        }
        $gateway = FossFactory::gateway($di, $primary['config']);
        $config = $gateway->config();
        $report = $gateway->core()->connectionTester()->test($config->environment, $config->apiKey(), $config->webhookSecret());
        $warnings = $report->ok() ? $this->setupWarnings((int) $primary['id']) : [];

        return [
            'ok' => $report->ok(),
            'status' => $report->status->value,
            'message' => self::connectionMessage($report->status),
            'httpStatus' => $report->httpStatus,
            'secret' => $report->webhookSecret,
            'warnings' => $warnings,
        ];
    }

    /**
     * Setup problems that make Liddie refuse payments with a valid key. Plain text; the
     * admin page escapes it.
     *
     * @return list<string>
     */
    public function setupWarnings(int $gatewayId): array
    {
        $db = FossFactory::database($this->requireDi());
        $warnings = [];
        foreach ((new StoreAlerts($db, new \LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\SystemClock()))->all() as $alert) {
            $warnings[] = self::alertMessage($alert);
        }

        $default = $db->fetchRow('SELECT code FROM currency WHERE is_default = 1 ORDER BY id ASC LIMIT 1');
        $defaultCode = \is_string($default['code'] ?? null) ? strtoupper($default['code']) : null;
        $row = $db->fetchRow('SELECT accepted_currencies FROM pay_gateway WHERE id = ?', [$gatewayId]);
        $accepted = json_decode(\is_string($row['accepted_currencies'] ?? null) ? $row['accepted_currencies'] : '', true);
        $offered = \is_array($accepted) && $accepted !== [] ? array_values(array_filter($accepted, 'is_string')) : ($defaultCode !== null ? [$defaultCode] : []);
        $unsupported = array_values(array_diff(array_map('strtoupper', $offered), \LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreator::SUPPORTED_FIAT));
        if ($unsupported !== []) {
            $warnings[] = strtr(__trans('Liddie takes invoices in USD or EUR only. Invoices in :currencies cannot be paid with Liddie: remove them from the accepted currencies of the Liddie gateway.'), [':currencies' => implode(', ', $unsupported)]);
        }
        if (\count(array_intersect(array_map('strtoupper', $offered), \LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreator::SUPPORTED_FIAT)) > 1) {
            $warnings[] = __trans('The Liddie gateway accepts invoices in both USD and EUR. Liddie only takes invoices in your Liddie display currency: set the accepted currencies of the Liddie gateway to that one currency.');
        }

        return $warnings;
    }

    /**
     * @param array{kind: string, invoiceId: int, invoiceCurrency: ?string, displayCurrency: ?string, failure: ?string, at: string} $alert
     */
    public static function alertMessage(array $alert): string
    {
        if ($alert['kind'] === StoreAlerts::KIND_CURRENCY) {
            $text = $alert['displayCurrency'] !== null
                ? __trans('Liddie refused to start a payment for invoice #:invoice (:time UTC): the invoice is in :invoice_currency, but your Liddie display currency is :display_currency. Every invoice in :invoice_currency will be refused. Change the display currency in the Liddie dashboard, or set the accepted currencies of the Liddie gateway to :display_currency.')
                : __trans('Liddie refused to start a payment for invoice #:invoice (:time UTC): the invoice is in :invoice_currency, which is not your Liddie display currency. Every invoice in :invoice_currency will be refused. Change the display currency in the Liddie dashboard, or limit the accepted currencies of the Liddie gateway to your display currency.');

            return strtr($text, [
                ':invoice_currency' => (string) $alert['invoiceCurrency'],
                ':display_currency' => (string) $alert['displayCurrency'],
                ':invoice' => (string) $alert['invoiceId'],
                ':time' => $alert['at'],
            ]);
        }

        return strtr(__trans('Liddie refused to start a payment for invoice #:invoice (:time UTC) because of the store setup (:reason). Run Test connection and check the API key, its permissions and the environment.'), [
            ':invoice' => (string) $alert['invoiceId'],
            ':time' => $alert['at'],
            ':reason' => $alert['failure'] ?? 'unknown',
        ]);
    }

    /**
     * Everything the admin page shows. No key or secret, only whether they are set.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $di = $this->requireDi();
        InstalledVersion::record(FossFactory::database($di));
        DefaultTitle::apply(FossFactory::database($di));
        LifetimeMinutes::apply(FossFactory::database($di));
        $primary = FossFactory::primaryGateway($di);
        $dashboard = new Dashboard(FossFactory::database($di));
        $configured = false;
        $offered = [];
        $environment = null;
        if ($primary !== null) {
            $config = \LiddieFOSSBilling\Config\GatewayConfig::fromArray($primary['config']);
            $configured = $config->isComplete();
            $minimums = $configured ? FossFactory::gateway($di, $primary['config'])->minimums() : null;
            $display = (new StoreAlerts(FossFactory::database($di), new \LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\SystemClock()))->displayCurrency() ?? $dashboard->latestPaymentCurrency();
            $offered = Dashboard::offeredCurrencies($config->payCurrencies, $minimums, $display);
            $environment = $config->environment->value;
        }
        $recent = $dashboard->recent();
        $statuses = $dashboard->invoiceStatuses(array_map(static fn (array $row): int => $row['invoiceId'], $recent));
        foreach ($recent as $index => $row) {
            $recent[$index]['invoiceStatus'] = $statuses[$row['invoiceId']] ?? null;
        }

        return [
            'gateway' => $primary === null ? null : [
                'id' => $primary['id'],
                'title' => $primary['title'],
                'enabled' => $primary['enabled'],
                'environment' => $environment,
                'configured' => $configured,
                'currencies' => $offered,
                'minimums_pending' => array_filter($offered, static fn (array $coin): bool => $coin['minimum'] === null) !== [],
                'webhook_url' => rtrim((string) SYSTEM_URL, '/') . '/ipn.php?gateway_id=' . $primary['id'],
                'count' => $primary['count'],
            ],
            'warnings' => $primary === null ? [] : $this->setupWarnings((int) $primary['id']),
            // PHP-FPM / FastCGI: FOSSBilling's ipn.php answers 200 to a JSON webhook before the
            // gateway runs, so a webhook that could not be completed is not redelivered.
            'fastcgi' => \function_exists('fastcgi_finish_request'),
            'counts' => $dashboard->counts(),
            'recent' => $recent,
            'last_cron' => $di['mod_service']('system')->getParamValue('last_cron_exec'),
            'version' => LiddieGateway::VERSION,
            // The one word of the core term table for a payment held for the merchant's review.
            'review_label' => \LiddieFOSSBilling\I18n\Text::statusLabel(\LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CustomerStatus::UnderReview),
        ];
    }

    public function clearReview(int $invoiceId): bool
    {
        $gateway = $this->gateway();
        if ($gateway === null) {
            return false;
        }
        $cleared = $gateway->orders()->clearReview($invoiceId);
        if ($cleared) {
            $gateway->orders()->addNote((string) $invoiceId, 'Review flag cleared by an administrator.');
        }

        return $cleared;
    }

    public static function connectionMessage(ConnectionStatus $status): string
    {
        return match ($status) {
            ConnectionStatus::Ok => __trans('Connected. The API key is valid for the selected environment.'),
            ConnectionStatus::MissingKey => __trans('No API key is configured for the selected environment.'),
            ConnectionStatus::MalformedKey => __trans('The API key is malformed. Paste it again without spaces or hidden characters.'),
            ConnectionStatus::WrongEnvironment => __trans('The API key belongs to the other environment. Use a lid_test_ key with test mode on, or a lid_live_ key with test mode off.'),
            ConnectionStatus::BadKey => __trans('Liddie did not accept the API key. Check that it was not revoked.'),
            ConnectionStatus::InsufficientPermissions => __trans('The API key lacks the permissions to create and read payments.'),
            ConnectionStatus::EdgeChallenge => __trans('The Liddie network edge answered with a security challenge instead of the API. Nothing is wrong with your key; try again in a few minutes, and contact Liddie support if it persists.'),
            ConnectionStatus::RateLimited => __trans('Liddie is rate limiting this account right now. Try again in a minute.'),
            ConnectionStatus::Network => __trans('Liddie could not be reached from this server. Check the outgoing HTTPS connection and DNS.'),
            ConnectionStatus::ServiceUnavailable => __trans('Liddie is temporarily unavailable. Try again in a few minutes.'),
            ConnectionStatus::Unexpected => __trans('Liddie gave an unexpected answer. Try again, and contact Liddie support if it persists.'),
        };
    }

    private function gateway(): ?LiddieGateway
    {
        $di = $this->requireDi();
        $primary = FossFactory::primaryGateway($di);
        if ($primary === null) {
            return null;
        }
        $config = \LiddieFOSSBilling\Config\GatewayConfig::fromArray($primary['config']);
        if (!$config->isComplete()) {
            return null;
        }

        return FossFactory::gateway($di, $primary['config']);
    }

    private function requireDi(): \Pimple\Container
    {
        return $this->di ?? throw new \RuntimeException('The Liddie module is not initialised');
    }
}
