<?php

declare(strict_types=1);

/**
 * Liddie crypto payments for FOSSBilling: the payment adapter.
 *
 * Thin glue between FOSSBilling's payment gateway contract (getConfig, getHtml,
 * processTransaction) and the Liddie adapter classes in lib/, which build on the shared
 * Liddie plugin core and the official Liddie PHP SDK (scoped bundle in liddie-core/).
 *
 * Copyright 2026 Liddie. SPDX-License-Identifier: Apache-2.0
 */

use LiddieFOSSBilling\Checkout\CheckoutFlow;
use LiddieFOSSBilling\Checkout\CheckoutRenderer;
use LiddieFOSSBilling\Checkout\CoinCatalogue;
use LiddieFOSSBilling\Config\GatewayConfig;
use LiddieFOSSBilling\Ipn\IpnProcessor;
use LiddieFOSSBilling\LiddieGateway;
use LiddieFOSSBilling\Platform\FossFactory;
use LiddieFOSSBilling\Platform\FossTransactions;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CheckoutUrls;

require_once __DIR__ . '/lib/bootstrap.php';

class Payment_Adapter_Liddie implements FOSSBilling\InjectionAwareInterface
{
    public const VERSION = LiddieFOSSBilling\LiddieGateway::VERSION;

    protected ?Pimple\Container $di = null;

    private ?LiddieGateway $gateway = null;

    /** @var array<array-key, mixed> */
    private array $config;

    /**
     * FOSSBilling builds the adapter for every payment request and when the gateway is saved
     * as enabled. A gateway that cannot work is refused here, with a precise reason for the
     * merchant; the 503 code makes a webhook that arrives meanwhile be retried by Liddie.
     *
     * @param array<array-key, mixed> $config
     */
    public function __construct($config)
    {
        $this->config = is_array($config) ? $config : [];
        $problems = GatewayConfig::problems($this->config);
        if ($problems !== []) {
            throw new Payment_Exception('The Liddie payment gateway is not fully configured: :problems', [':problems' => implode(' ', array_map(static fn (string $p): string => __trans($p), $problems))], 503);
        }
    }

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public static function getConfig(): array
    {
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => self::adminDescription(),
            'logo' => [
                'logo' => 'Liddie/assets/liddie.svg',
                'height' => '28px',
                'width' => '120px',
            ],
            'form' => [
                GatewayConfig::FIELD_TEST_API_KEY => [
                    'password', [
                        'label' => __trans('Sandbox API key'),
                        'description' => __trans('A `lid_test_` key from the Liddie sandbox dashboard (Developers, API keys) with permission to create and read payments. Used while **Enable Test Mode** is on.'),
                        'required_when' => ['enabled' => true, 'test_mode' => true],
                        'secret' => true,
                    ],
                ],
                GatewayConfig::FIELD_TEST_WEBHOOK_SECRET => [
                    'password', [
                        'label' => __trans('Sandbox webhook signing secret'),
                        'description' => __trans('The 64-character signing secret of the sandbox webhook. Point the webhook to the **IPN Callback URL** shown below.'),
                        'required_when' => ['enabled' => true, 'test_mode' => true],
                        'secret' => true,
                    ],
                ],
                GatewayConfig::FIELD_API_KEY => [
                    'password', [
                        'label' => __trans('Live API key'),
                        'description' => __trans('A `lid_live_` key from the Liddie dashboard. Used while test mode is off.'),
                        'required_when' => ['enabled' => true, 'test_mode' => false],
                        'secret' => true,
                    ],
                ],
                GatewayConfig::FIELD_WEBHOOK_SECRET => [
                    'password', [
                        'label' => __trans('Live webhook signing secret'),
                        'description' => __trans('The 64-character signing secret of the live webhook.'),
                        'required_when' => ['enabled' => true, 'test_mode' => false],
                        'secret' => true,
                    ],
                ],
                GatewayConfig::FIELD_PAY_CURRENCIES => [
                    'multiselect', [
                        'label' => __trans('Currencies offered at checkout'),
                        'description' => __trans('The payer picks one of these before paying. Select none to let the payer choose on the Liddie checkout page. Each currency has a minimum payment amount.'),
                        'multiOptions' => CoinCatalogue::options(),
                    ],
                ],
                GatewayConfig::FIELD_EXPIRES_IN => [
                    'text', [
                        'label' => __trans('Payment lifetime in seconds (optional)'),
                        'description' => __trans('Between 60 and 172800. Leave empty for the Liddie default.'),
                    ],
                ],
            ],
        ];
    }

    /**
     * The payment step on the invoice page: the coin picker, then a link to the secure
     * Liddie checkout (or a clear message when the payment cannot be started).
     */
    public function getHtml($api_admin, $invoice_id, $subscription): string
    {
        $invoiceId = (int) $invoice_id;
        $gateway = $this->gateway();
        $invoice = $gateway->billing()->invoice($invoiceId);
        if ($invoice === null) {
            throw new Payment_Exception('Invoice not found', null, 404);
        }

        $requested = $this->requestedCoin();
        $returnUrl = is_string($this->config['redirect_url'] ?? null) ? $this->config['redirect_url'] : '';
        $cancelUrl = is_string($this->config['invoice_url'] ?? null) ? $this->config['invoice_url'] : $returnUrl;
        $urls = new CheckoutUrls($returnUrl, $cancelUrl);
        $view = (new CheckoutFlow($gateway))->view($invoiceId, $requested, $urls, $this->requestedSwitchToken());

        $renderer = new CheckoutRenderer(
            rtrim($this->di['tools']->url('/library/Payment/Adapter/Liddie/assets'), '/') . '/',
            $this->di['url']->link('invoice/banklink/' . $invoice->hash . '/' . (int) ($this->config['gateway_id'] ?? 0)),
            $invoice->total,
            $invoice->currency,
            (bool) ($this->config['auto_redirect'] ?? false),
        );

        return $renderer->render($view);
    }

    /**
     * Called by FOSSBilling for each request to ipn.php?gateway_id=<this gateway>: a Liddie
     * webhook or the payer returning from the checkout. The answer's HTTP status follows the
     * exception code (FOSSBilling maps 4xx/5xx codes to the status): 401 for a refused
     * signature, 503 so Liddie retries a delivery that could not be completed.
     */
    public function processTransaction($api_admin, $id, $data, $gateway_id): void
    {
        $transactionId = (int) $id;
        $gateway = $this->gateway();
        $result = (new IpnProcessor($gateway))->process($transactionId, is_array($data) ? $data : []);
        (new FossTransactions($gateway->database()))->record($transactionId, $result);
        if (!$result->ok()) {
            throw new Payment_Exception($result->note, null, $result->httpStatus);
        }
    }

    public function getGateway(): LiddieGateway
    {
        return $this->gateway();
    }

    private function gateway(): LiddieGateway
    {
        if ($this->di === null) {
            throw new Payment_Exception('The Liddie payment gateway is not initialised', null, 503);
        }

        return $this->gateway ??= FossFactory::gateway($this->di, $this->config);
    }

    /** The coin the payer picked on the payment page (validated against the store's list later). */
    private function requestedCoin(): ?string
    {
        $request = $this->di['request'] ?? null;
        if (!is_object($request) || !isset($request->query)) {
            return null;
        }
        $value = $request->query->get('currency');

        return is_string($value) && preg_match('/^[A-Z0-9_]{2,20}$/D', $value) === 1 ? $value : null;
    }

    /** The confirm token of a coin switch (CheckoutFlow::switchToken), when the payer clicked the confirm link. */
    private function requestedSwitchToken(): ?string
    {
        $request = $this->di['request'] ?? null;
        if (!is_object($request) || !isset($request->query)) {
            return null;
        }
        $value = $request->query->get('confirm_switch');

        return is_string($value) && preg_match('/^[a-f0-9]{32}$/D', $value) === 1 ? $value : null;
    }

    private static function adminDescription(): string
    {
        $intro = htmlspecialchars(__trans('Accept cryptocurrency payments with Liddie. The payer picks a currency, pays on the secure Liddie checkout page, and the invoice is marked as paid once the payment is read back from Liddie and verified.'), ENT_QUOTES, 'UTF-8');
        $setup = htmlspecialchars(__trans('In the Liddie dashboard, create a webhook that points to the IPN Callback URL shown on this page, then paste the API key and the webhook signing secret below. Use the Liddie page under Extensions to test the connection.'), ENT_QUOTES, 'UTF-8');

        return '<p>' . $intro . '</p><p class="mb-0">' . $setup . '</p>';
    }
}
