<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Db\PdoDatabase;
use LiddieFOSSBilling\Ipn\IpnResult;
use LiddieFOSSBilling\Log\FossLogger;
use LiddieFOSSBilling\Platform\FossFactory;
use LiddieFOSSBilling\Platform\FossTransactions;
use LiddieFOSSBilling\Tests\Fake\Fixtures;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Stubs/fossbilling.php';
require_once __DIR__ . '/../../src/library/Payment/Adapter/Liddie/Liddie.php';

/**
 * The FOSSBilling glue: the adapter entry points (Liddie.php), the logger bridge, the
 * transaction record and the module check, against the FOSSBilling stand-ins in
 * tests/Stubs and an in-memory SQLite database.
 */
final class GlueTest extends TestCase
{
    private \PDO $pdo;

    /** @var \ArrayObject<int, array{0: string, 1: string}> */
    private \ArrayObject $logged;

    protected function setUp(): void
    {
        $this->logged = new \ArrayObject();
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE extension (id INTEGER PRIMARY KEY, type TEXT, name TEXT, status TEXT)');
        $this->pdo->exec('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, status TEXT, note TEXT, error TEXT, error_code INTEGER, invoice_id INTEGER, txn_id TEXT, updated_at TEXT)');
    }

    public function testSavingABrokenConfigIsRefusedWithEveryProblemNumbered(): void
    {
        $config = Fixtures::config(['LTC'], ['test_api_key' => '', 'test_webhook_secret' => 'abc']);
        unset($config['gateway_id']);

        try {
            new \Payment_Adapter_Liddie($config);
            self::fail('A broken config must not be saved');
        } catch (\Payment_Exception $e) {
            self::assertStringStartsWith('The Liddie settings were not saved. (1) ', $e->getMessage());
            self::assertStringContainsString(' (2) ', $e->getMessage());
            self::assertStringNotContainsString("\n", $e->getMessage());
        }
    }

    public function testAPaymentPageWithABrokenConfigShowsAGenericTextAndLogsTheDetails(): void
    {
        $adapter = new \Payment_Adapter_Liddie(Fixtures::config(['LTC'], ['test_api_key' => Fixtures::LIVE_KEY]));
        $adapter->setDi($this->di());

        $html = $adapter->getHtml(null, Fixtures::INVOICE, null);

        self::assertStringNotContainsString('lid_', $html);
        self::assertStringNotContainsString('API key', $html);
        self::assertStringNotContainsString(Fixtures::LIVE_KEY, $html);
        self::assertStringContainsString('role="alert"', $html);
        self::assertNotSame([], array_filter($this->logged->getArrayCopy(), static fn (array $line): bool => $line[0] === 'err' && str_contains($line[1], 'not fully configured')));
        self::assertStringNotContainsString(Fixtures::LIVE_KEY, json_encode($this->logged->getArrayCopy(), JSON_THROW_ON_ERROR));
    }

    public function testAnIpnRequestWithABrokenConfigAnswers503WithoutDetails(): void
    {
        $adapter = new \Payment_Adapter_Liddie(Fixtures::config(['LTC'], ['test_webhook_secret' => '']));
        $adapter->setDi($this->di());

        try {
            $adapter->processTransaction(null, 1, [], Fixtures::GATEWAY);
            self::fail('A broken config must not process notifications');
        } catch (\Payment_Exception $e) {
            self::assertSame(503, $e->getCode());
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public function testTheTransactionRecordNeverDowngradesAProcessedTransaction(): void
    {
        $this->pdo->exec("INSERT INTO \"transaction\" (id, status) VALUES (1, 'processed'), (2, 'received')");
        $transactions = new FossTransactions(new PdoDatabase($this->pdo));

        $transactions->record(1, IpnResult::failed('webhook', 401, 'Refused signature', Fixtures::INVOICE));
        $transactions->record(2, IpnResult::handled('webhook', 'Paid', Fixtures::INVOICE, Fixtures::PAYMENT));

        $statement = $this->pdo->query('SELECT id, status, error_code, invoice_id, txn_id FROM "transaction" ORDER BY id');
        self::assertInstanceOf(\PDOStatement::class, $statement);
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame('processed', $rows[0]['status']);
        self::assertSame(401, (int) $rows[0]['error_code']);
        self::assertSame('processed', $rows[1]['status']);
        self::assertSame(Fixtures::PAYMENT, $rows[1]['txn_id']);
    }

    public function testTheReturnAndCancelAddressesAreThePaymentPageWithTheReturnMarkerNotIpn(): void
    {
        $urls = \Payment_Adapter_Liddie::checkoutUrls('https://billing.example/invoice/banklink/abc/3');

        self::assertSame('https://billing.example/invoice/banklink/abc/3?liddie_return=1', $urls->returnUrl);
        self::assertSame($urls->returnUrl, $urls->cancelUrl, 'Leaving the checkout also lands on the payment state, not on the bare invoice');
        self::assertStringNotContainsString('ipn.php', $urls->returnUrl, 'ipn.php records a FOSSBilling transaction for every request');
        self::assertSame('https://b.example/p?x=1&liddie_return=1', \LiddieFOSSBilling\Checkout\CheckoutFlow::returnUrl('https://b.example/p?x=1'));
    }

    /**
     * A payment started before 0.2.1 returns the payer through ipn.php, which would land on the
     * bare invoice page ("Payment methods", status Unpaid). Once the return is handled, the payer
     * is sent to the Liddie payment page with the return marker, which states the payment.
     */
    public function testALegacyIpnReturnSendsThePayerToThePaymentPageThatStatesThePayment(): void
    {
        $adapter = new \Payment_Adapter_Liddie(Fixtures::config(['LTC']));
        $hash = Fixtures::hashOf(Fixtures::INVOICE);
        $adapter->setDi($this->di(self::liveRequest(['gateway_id' => (string) Fixtures::GATEWAY, 'invoice_id' => (string) Fixtures::INVOICE, 'invoice_hash' => $hash, 'redirect' => '1'], '/ipn.php')));
        $this->pdo->exec("INSERT INTO \"transaction\" (id, status) VALUES (5, 'received')");

        try {
            $adapter->processTransaction(null, 5, ['get' => ['invoice_id' => (string) Fixtures::INVOICE, 'invoice_hash' => $hash, 'redirect' => '1']], Fixtures::GATEWAY);
            self::fail('The payer must be sent to the payment page');
        } catch (\RuntimeException $e) {
            self::assertSame('emitResponse 303 https://billing.example/invoice/banklink/' . $hash . '/' . Fixtures::GATEWAY . '?liddie_return=1', $e->getMessage());
        }
        $statement = $this->pdo->query('SELECT status, note FROM "transaction" WHERE id = 5');
        self::assertInstanceOf(\PDOStatement::class, $statement);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('processed', $row['status'], 'The note is recorded before the payer is sent on');
    }

    public function testARefusedLegacyReturnKeepsTheIpnAnswerAndRedirectsNowhereElse(): void
    {
        $adapter = new \Payment_Adapter_Liddie(Fixtures::config(['LTC']));
        $adapter->setDi($this->di(self::liveRequest(['invoice_id' => (string) Fixtures::INVOICE, 'invoice_hash' => 'forged', 'redirect' => '1'], '/ipn.php')));
        $this->pdo->exec("INSERT INTO \"transaction\" (id, status) VALUES (6, 'received')");

        try {
            $adapter->processTransaction(null, 6, ['get' => ['invoice_id' => (string) Fixtures::INVOICE, 'invoice_hash' => 'forged', 'redirect' => '1']], Fixtures::GATEWAY);
            self::fail('A forged return is refused');
        } catch (\Payment_Exception $e) {
            self::assertSame(403, $e->getCode());
        }
    }

    public function testAReturnTransactionReprocessedOutsideIpnSendsNothing(): void
    {
        $adapter = new \Payment_Adapter_Liddie(Fixtures::config(['LTC']));
        $hash = Fixtures::hashOf(Fixtures::INVOICE);
        // An administrator reprocessing the stored transaction: the live request is the admin API.
        $adapter->setDi($this->di(self::liveRequest([], '/index.php')));
        $this->pdo->exec("INSERT INTO \"transaction\" (id, status) VALUES (7, 'received')");

        $adapter->processTransaction(null, 7, ['get' => ['invoice_id' => (string) Fixtures::INVOICE, 'invoice_hash' => $hash, 'redirect' => '1']], Fixtures::GATEWAY);

        $this->addToAssertionCount(1);
    }

    public function testTheModuleCountsAsActiveOnlyWhenInstalled(): void
    {
        self::assertFalse(FossFactory::moduleActive($this->di()), 'a missing row means the module is not active');
        $this->pdo->exec("INSERT INTO extension (type, name, status) VALUES ('mod', 'liddie', 'deactivated')");
        self::assertFalse(FossFactory::moduleActive($this->di()));
        $this->pdo->exec("UPDATE extension SET status = 'installed'");
        self::assertTrue(FossFactory::moduleActive($this->di()));

        $this->pdo->exec('DROP TABLE extension');
        self::assertTrue(FossFactory::moduleActive($this->di()), 'a failed read must not stop payments');
    }

    public function testTheLoggerMapsLevelsAndFallsBackToInfoWhenALevelIsMissing(): void
    {
        $sink = new class () {
            /** @var list<array{0: string, 1: string}> */
            public array $lines = [];

            public function err(string $line): void
            {
                $this->lines[] = ['err', $line];
            }

            public function info(string $line): void
            {
                $this->lines[] = ['info', $line];
            }
        };
        $logger = new FossLogger($sink);

        $logger->log('error', 'Failed', ['invoice' => 7, 'retry' => true]);
        $logger->log('critical', 'Stuck');
        $logger->log('debug', 'Detail');

        self::assertSame([
            ['err', 'Liddie: Failed invoice=7 retry=true'],
            ['info', 'Liddie: Stuck'],
            ['info', 'Liddie: Detail'],
        ], $sink->lines);
    }

    /** @param array<string, string> $query */
    private static function liveRequest(array $query, string $script): object
    {
        $bag = static fn (array $values): object => new class ($values) {
            /** @param array<string, string> $values */
            public function __construct(private readonly array $values)
            {
            }

            /** @return array<string, string> */
            public function all(): array
            {
                return $this->values;
            }

            public function get(string $key): ?string
            {
                return $this->values[$key] ?? null;
            }
        };

        return new class ($bag($query), $bag(['SCRIPT_NAME' => $script])) {
            public function __construct(public readonly object $query, public readonly object $server)
            {
            }
        };
    }

    private function di(?object $request = null): \Pimple\Container
    {
        $invoice = (object) ['id' => Fixtures::INVOICE, 'hash' => Fixtures::hashOf(Fixtures::INVOICE), 'status' => 'unpaid', 'currency' => 'EUR', 'client_id' => 1];

        return new \Pimple\Container([
            'dbal' => new class ($this->pdo) {
                public function __construct(private readonly \PDO $pdo)
                {
                }

                public function getNativeConnection(): \PDO
                {
                    return $this->pdo;
                }
            },
            'db' => new class ($invoice) {
                public function __construct(private readonly object $invoice)
                {
                }

                public function load(string $type, int $id): ?object
                {
                    return $type === 'Invoice' && $id === Fixtures::INVOICE ? $this->invoice : null;
                }
            },
            'mod_service' => static fn (string $name): object => new class () {
                public function getTotalWithTax(object $model): float
                {
                    return 49.9;
                }
            },
            'logger' => new class ($this->logged) {
                /** @param \ArrayObject<int, array{0: string, 1: string}> $lines */
                public function __construct(private readonly \ArrayObject $lines)
                {
                }

                /** @param array<int, mixed> $arguments */
                public function __call(string $name, array $arguments): void
                {
                    $this->lines[] = [$name, \is_string($arguments[0] ?? null) ? $arguments[0] : ''];
                }
            },
            'tools' => new class () {
                public function url(string $path): string
                {
                    return 'https://billing.example' . $path;
                }
            },
            'url' => new class () {
                public function link(string $path): string
                {
                    return 'https://billing.example/' . $path;
                }
            },
            'request' => $request,
        ]);
    }

    /**
     * FOSSBilling's "Leave blank to keep the saved credential." is both the placeholder and the
     * help text under a saved key field: the page said it twice (and cut the placeholder on
     * phones). Only the help text shows it, at every width, for the four Liddie key fields only.
     */
    public function testTheCredentialPlaceholderIsHiddenWhereTheHelpTextSaysIt(): void
    {
        $config = \Payment_Adapter_Liddie::getConfig();
        $description = (string) $config['description'];

        $fields = ['api_key', 'webhook_secret', 'test_api_key', 'test_webhook_secret'];
        $selectors = [];
        foreach ($fields as $field) {
            // FOSSBilling 0.8.9's gateway page (modules/Invoice mod_invoice_gateway) ids, and the theme macro's.
            $selectors[] = '#gateway-config-' . $field . '::placeholder';
            $selectors[] = '#el-' . $field . '::placeholder';
        }
        self::assertStringContainsString('<style>' . implode(',', $selectors) . '{color:transparent}</style>', $description);
        self::assertStringNotContainsString('@media', $description, 'Every width, not only phones');
        self::assertStringNotContainsString('expires_in_minutes', $description);
    }

    /** The lifetime is typed in minutes, with the core label, help and error (FB: was seconds). */
    public function testTheLifetimeFieldIsInMinutesWithTheCoreTerms(): void
    {
        $form = \Payment_Adapter_Liddie::getConfig()['form'];

        self::assertArrayNotHasKey('expires_in', $form, 'No seconds field next to the minutes one');
        self::assertSame(['text', ['label' => \LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms::PAYMENT_LIFETIME_LABEL, 'description' => \LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms::PAYMENT_LIFETIME_HELP]], $form['expires_in_minutes']);
    }
}
