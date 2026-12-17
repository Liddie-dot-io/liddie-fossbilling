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
use LiddieFOSSBilling\Admin\Maintenance;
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
        ];
    }

    /** Creates the adapter's tables. They are kept on uninstall: they record which payment paid which invoice. */
    public function install(): bool
    {
        Schema::ensure(FossFactory::database($this->requireDi()));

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
     * @return array{ok: bool, status: string, message: string, httpStatus: ?int, secret: string}
     */
    public function testConnection(): array
    {
        $primary = FossFactory::primaryGateway($this->requireDi());
        if ($primary === null) {
            return ['ok' => false, 'status' => 'not_installed', 'message' => __trans('Install the Liddie payment gateway first (Settings, Payment gateways).'), 'httpStatus' => null, 'secret' => 'missing'];
        }
        $gateway = FossFactory::gateway($this->requireDi(), $primary['config']);
        $config = $gateway->config();
        $report = $gateway->core()->connectionTester()->test($config->environment, $config->apiKey(), $config->webhookSecret());

        return [
            'ok' => $report->ok(),
            'status' => $report->status->value,
            'message' => self::connectionMessage($report->status),
            'httpStatus' => $report->httpStatus,
            'secret' => $report->webhookSecret,
        ];
    }

    /**
     * Everything the admin page shows. No key or secret, only whether they are set.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $di = $this->requireDi();
        $primary = FossFactory::primaryGateway($di);
        $dashboard = new Dashboard(FossFactory::database($di));
        $configured = false;
        $offered = [];
        $environment = null;
        if ($primary !== null) {
            $config = \LiddieFOSSBilling\Config\GatewayConfig::fromArray($primary['config']);
            $configured = $config->isComplete();
            $offered = $config->payCurrencies;
            $environment = $config->environment->value;
        }

        return [
            'gateway' => $primary === null ? null : [
                'id' => $primary['id'],
                'title' => $primary['title'],
                'enabled' => $primary['enabled'],
                'environment' => $environment,
                'configured' => $configured,
                'currencies' => $offered,
                'webhook_url' => rtrim((string) SYSTEM_URL, '/') . '/ipn.php?gateway_id=' . $primary['id'],
                'count' => $primary['count'],
            ],
            'counts' => $dashboard->counts(),
            'recent' => $dashboard->recent(),
            'last_cron' => $di['mod_service']('system')->getParamValue('last_cron_exec'),
            'version' => LiddieGateway::VERSION,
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
