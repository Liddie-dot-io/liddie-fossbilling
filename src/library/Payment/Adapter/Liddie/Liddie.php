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
use LiddieFOSSBilling\Checkout\CheckoutView;
use LiddieFOSSBilling\Checkout\CoinCatalogue;
use LiddieFOSSBilling\Config\GatewayConfig;
use LiddieFOSSBilling\I18n\Text;
use LiddieFOSSBilling\Ipn\IpnProcessor;
use LiddieFOSSBilling\Ipn\IpnResult;
use LiddieFOSSBilling\Ipn\LegacyReturn;
use LiddieFOSSBilling\LiddieGateway;
use LiddieFOSSBilling\Platform\FossFactory;
use LiddieFOSSBilling\Platform\FossTransactions;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CheckoutUrls;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;

require_once __DIR__ . '/lib/bootstrap.php';

class Payment_Adapter_Liddie implements FOSSBilling\InjectionAwareInterface
{
    public const VERSION = LiddieFOSSBilling\LiddieGateway::VERSION;

    protected ?Pimple\Container $di = null;

    private ?LiddieGateway $gateway = null;

    /** @var array<array-key, mixed> */
    private array $config;

    /** @var list<string> Configuration problems (empty when the gateway is usable). */
    private array $problems;

    /**
     * FOSSBilling builds the adapter in two situations:
     *
     * - Saving the gateway settings (ServicePayGateway::validateGatewayConfig, a config without
     *   gateway_id): a gateway that cannot work is refused here, with every problem for the
     *   merchant, so the settings are not saved.
     * - Every payment page and IPN request (a config with gateway_id): the problems are NOT
     *   thrown here, because the payment page would show the merchant's setup details to the
     *   payer. The payer gets a generic text, the details are logged, and an IPN request
     *   answers 503 so Liddie retries the webhook later.
     *
     * @param mixed $config FOSSBilling passes an array; anything else counts as empty.
     */
    public function __construct($config)
    {
        $this->config = is_array($config) ? $config : [];
        $this->problems = GatewayConfig::problems($this->config);
        if ($this->problems !== [] && !isset($this->config['gateway_id'])) {
            throw new Payment_Exception(self::problemSummary($this->problems), null, 503);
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
                        // Literal msgid for the extractor; TermsAdoptionTest asserts it is core Terms::ACCEPTED_COINS.
                        'label' => __trans('Accepted coins'),
                        'description' => __trans('The payer picks one of these coins before paying. Select none to let the payer choose on the Liddie checkout page. Each coin has a minimum payment amount; the Liddie page under Extensions lists it next to each selected coin.'),
                        'multiOptions' => CoinCatalogue::options(),
                    ],
                ],
                GatewayConfig::FIELD_EXPIRES_IN_MINUTES => [
                    'text', [
                        // Literal msgids for the extractor; GlueTest asserts they equal core
                        // Terms::PAYMENT_LIFETIME_LABEL and PAYMENT_LIFETIME_HELP.
                        'label' => __trans('Payment lifetime (minutes)'),
                        'description' => __trans('How long the payer has to send the payment, from 1 to 2880 minutes. Leave empty for the Liddie default.'),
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

        $paymentPage = $this->di()['url']->link('invoice/banklink/' . $invoice->hash . '/' . (int) ($this->config['gateway_id'] ?? 0));
        if ($this->problems !== []) {
            $this->logProblems();
            $view = new CheckoutView(CheckoutView::REFUSED, [], null, Text::forCreationFailure(new PaymentCreationFailed(PaymentCreationFailed::NOT_CONFIGURED, 'not configured')), 'danger', null, false, PaymentCreationFailed::NOT_CONFIGURED);
        } else {
            $view = (new CheckoutFlow($gateway))->view($invoiceId, $this->requestedCoin(), self::checkoutUrls($paymentPage), $this->requestedSwitchToken(), FossFactory::moduleActive($this->di()), $this->requestedReturn());
        }

        $renderer = new CheckoutRenderer(
            rtrim($this->di()['tools']->url('/library/Payment/Adapter/Liddie'), '/') . '/',
            $paymentPage,
            $invoice->total,
            $invoice->currency,
            (bool) ($this->config['auto_redirect'] ?? false),
            $gateway->config()->environment === Environment::Sandbox,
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
        if ($this->problems !== []) {
            $this->logProblems();
            throw new Payment_Exception('The Liddie payment gateway is not fully configured; the notification will be retried', null, 503);
        }
        $gateway = $this->gateway();
        $result = (new IpnProcessor($gateway))->process($transactionId, is_array($data) ? $data : []);
        (new FossTransactions($gateway->database()))->record($transactionId, $result);
        if (!$result->ok()) {
            throw new Payment_Exception($result->note, null, $result->httpStatus);
        }
        $this->sendLegacyReturnToPaymentPage($result);
    }

    /**
     * A payment started before 0.2.1 returns the payer through ipn.php, which would land on
     * the bare invoice page. Send the payer to the Liddie payment page instead, which states
     * the payment (LegacyReturn). FOSSBilling's own emitResponse() answers and ends the
     * request, as ipn.php does for its redirect; the transaction note is already recorded.
     */
    private function sendLegacyReturnToPaymentPage(IpnResult $result): void
    {
        $request = $this->di['request'] ?? null;
        if (!is_object($request) || !isset($request->query, $request->server) || $result->invoiceId === null) {
            return;
        }
        $query = $request->query->all();
        $script = $request->server->get('SCRIPT_NAME');
        $invoice = $this->gateway()->billing()->invoice($result->invoiceId);
        $page = $invoice === null ? null : $this->di()['url']->link('invoice/banklink/' . $invoice->hash . '/' . (int) ($this->config['gateway_id'] ?? 0));
        $target = LegacyReturn::target($result, is_array($query) ? $query : [], is_string($script) ? $script : '', is_string($page) ? $page : null);
        if ($target !== null && function_exists('emitResponse') && class_exists(\Symfony\Component\HttpFoundation\RedirectResponse::class)) {
            emitResponse(new \Symfony\Component\HttpFoundation\RedirectResponse($target, 303));
        }
    }

    public function getGateway(): LiddieGateway
    {
        return $this->gateway();
    }

    private function gateway(): LiddieGateway
    {
        return $this->gateway ??= FossFactory::gateway($this->di(), $this->config);
    }

    private function di(): Pimple\Container
    {
        return $this->di ?? throw new Payment_Exception('The Liddie payment gateway is not initialised', null, 503);
    }

    /** The merchant's setup problems, for the FOSSBilling log (the admin page lists them too). */
    private function logProblems(): void
    {
        // Box_Log provides its levels through __call, so method_exists() would be false.
        $logger = $this->di['logger'] ?? null;
        if (is_object($logger) && is_callable([$logger, 'err'])) {
            $logger->err('Liddie: the payment gateway is not fully configured, so payers cannot pay with it: ' . implode(' ', $this->problems));
        }
    }

    /**
     * Every problem as one short numbered sentence each (FOSSBilling shows the refusal in one
     * toast, which keeps no line breaks).
     *
     * @param list<string> $problems
     */
    public static function problemSummary(array $problems): string
    {
        $items = [];
        foreach ($problems as $index => $problem) {
            $items[] = '(' . ($index + 1) . ') ' . __trans($problem);
        }

        return __trans('The Liddie settings were not saved.') . ' ' . implode(' ', $items);
    }

    /**
     * Where Liddie sends the payer back, after paying and after leaving the checkout: this
     * payment page with the return marker, which reads the payment back and states its state
     * (received and remaining for a partial payment, expired, cancelled). Not FOSSBilling's
     * ipn.php redirect, which lands on the bare invoice and records a transaction for every
     * return.
     */
    public static function checkoutUrls(string $paymentPageUrl): CheckoutUrls
    {
        $returnUrl = CheckoutFlow::returnUrl($paymentPageUrl);

        return new CheckoutUrls($returnUrl, $returnUrl);
    }

    /** Whether the payer is coming back from the Liddie checkout (CheckoutFlow::RETURN_MARKER). */
    private function requestedReturn(): bool
    {
        $request = $this->di['request'] ?? null;
        if (!is_object($request) || !isset($request->query)) {
            return false;
        }

        return $request->query->get(CheckoutFlow::RETURN_MARKER) === '1';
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
        $intro = htmlspecialchars(__trans('Accept crypto payments with Liddie. The payer picks a coin, pays on the secure Liddie checkout page, and the invoice is marked as paid once the payment is read back from Liddie and verified.'), ENT_QUOTES, 'UTF-8');
        $setup = htmlspecialchars(__trans('In the Liddie dashboard, create a webhook that points to the IPN Callback URL shown on this page, then paste the API key and the webhook signing secret below. Use the Liddie page under Extensions to test the connection.'), ENT_QUOTES, 'UTF-8');

        return '<p>' . $intro . '</p><p class="mb-0">' . $setup . '</p>' . self::narrowFormStyle();
    }

    /**
     * FOSSBilling puts "Leave blank to keep the saved credential." both in a saved key's
     * placeholder and in the help text under the field, so the page said it twice (and a
     * phone-width field cut the placeholder mid-sentence). The placeholder is made transparent
     * at every width: the help text under the field says it once. The "Configured" badge
     * still marks a saved credential. Scoped to the four Liddie key fields of this settings
     * page (the description is shown only here).
     */
    private static function narrowFormStyle(): string
    {
        // The gateway page (Invoice module) names the fields "gateway-config-<name>", the
        // theme's form macro "el-<name>": both are covered.
        $selectors = [];
        foreach (GatewayConfig::SECRET_FIELDS as $field) {
            $selectors[] = '#gateway-config-' . $field . '::placeholder';
            $selectors[] = '#el-' . $field . '::placeholder';
        }

        return '<style>' . implode(',', $selectors) . '{color:transparent}</style>';
    }
}
