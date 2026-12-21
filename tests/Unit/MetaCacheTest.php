<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Checkout\CheckoutFlow;
use LiddieFOSSBilling\Store\MetaCache;
use LiddieFOSSBilling\Tests\Fake\Fixtures;
use LiddieFOSSBilling\Tests\Fake\Harness;
use LiddieFOSSBilling\Tests\Fake\ScriptedTransport;
use LiddieFOSSBilling\Vendor\Liddie\Http\TransportException;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\CheckoutUrls;
use PHPUnit\Framework\TestCase;

/**
 * The core prefetch on the adapter's liddie_meta cache: one shared copy per store, and a
 * cache that lies (poisoned, future-stamped, foreign) never disables a coin.
 */
final class MetaCacheTest extends TestCase
{
    private Harness $h;
    private CheckoutUrls $urls;

    protected function setUp(): void
    {
        $this->h = new Harness();
        $this->urls = new CheckoutUrls('https://billing.example/ipn.php', 'https://billing.example/invoice/x');
    }

    public function testValuesRoundTripAndForeignKeysAreRefused(): void
    {
        $cache = new MetaCache($this->h->db, $this->h->log);
        $key = 'liddie_min_' . str_repeat('ab', 16);

        $cache->set($key, '{"at":1}', 600);
        self::assertSame('{"at":1}', $cache->get($key));
        $cache->set($key, '{"at":2}', 600);
        self::assertSame('{"at":2}', $cache->get($key), 'A second write replaces the value');
        $cache->delete($key);
        self::assertNull($cache->get($key));

        $cache->set('store_id', 'stolen', 600);
        self::assertSame(Fixtures::STORE, $cache->get('store_id') ?? Fixtures::STORE, 'Never overwrites the store id');
        $row = $this->h->db->fetchRow('SELECT value FROM liddie_meta WHERE name = ?', ['store_id']);
        self::assertSame(Fixtures::STORE, $row['value'] ?? null);
        self::assertNull($cache->get('store_id'), 'Only core cache keys are read');
    }

    public function testAColdCacheCostsOnePublicReadWithoutTheApiKeyAndIsSharedAfterwards(): void
    {
        $this->h->forgetMinimums();
        $this->h->billing->add(8, '10.00', 'USD');
        $this->h->script([ScriptedTransport::json(200, ['ok' => true, 'data' => [['currency' => 'BTC', 'minAmountUsd' => 25], ['currency' => 'LTC', 'minAmountUsd' => 5]]])]);

        $view = (new CheckoutFlow($this->h->gateway(['BTC', 'LTC'])))->view(8, null, $this->urls);

        self::assertSame(['BTC'], $view->blocked);
        self::assertCount(1, $this->h->transport->requests);
        $request = $this->h->transport->requests[0];
        self::assertSame('GET', $request['method']);
        self::assertStringEndsWith('/api/v1/min-orders?fiat=USD', $request['url'], 'The list in the invoice currency');
        self::assertStringNotContainsString(Fixtures::API_KEY, implode(' ', $request['headers']));

        (new CheckoutFlow($this->h->gateway(['BTC', 'LTC'])))->view(8, null, $this->urls);
        self::assertSame(1, $this->requestCount(), 'A second page view (a new gateway object) reads the shared cache');
    }

    private function requestCount(): int
    {
        return \count($this->h->transport->requests);
    }

    public function testAnUnreachableListNeverDisablesACoinAndIsNotAskedAgainForTwoMinutes(): void
    {
        $this->h->forgetMinimums();
        $this->h->billing->add(8, '3.00', 'USD');
        $this->h->script([new TransportException('down')]);

        $view = (new CheckoutFlow($this->h->gateway(['BTC', 'LTC'])))->view(8, null, $this->urls);
        $again = (new CheckoutFlow($this->h->gateway(['BTC', 'LTC'])))->view(8, null, $this->urls);

        self::assertSame([], $view->blocked);
        self::assertSame([], $again->blocked);
        self::assertCount(1, $this->h->transport->requests);
        self::assertStringContainsString('Could not read the Liddie minimum orders', $this->h->log->dump());
    }

    public function testAPoisonedCacheIsIgnoredAndReadAgain(): void
    {
        $this->h->billing->add(8, '30.00', 'USD');
        // Every cached minimums row is replaced by a lie: absurd figures stamped in the future.
        foreach ($this->h->db->fetchAll('SELECT name FROM liddie_meta WHERE name LIKE ?', ['liddie_min_%']) as $row) {
            $this->h->db->execute('UPDATE liddie_meta SET value = ? WHERE name = ?', [
                json_encode(['at' => $this->h->now() + 86400, 'data' => ['LTC' => '9999', 'BTC' => '9999']], JSON_THROW_ON_ERROR),
                \LiddieFOSSBilling\Db\Row::str($row['name'] ?? null),
            ]);
        }
        $this->h->script([ScriptedTransport::json(200, ['ok' => true, 'data' => [['currency' => 'LTC', 'minAmountUsd' => 5]]])]);

        $view = (new CheckoutFlow($this->h->gateway(['BTC', 'LTC'])))->view(8, null, $this->urls);

        self::assertSame([], $view->blocked, 'A future-stamped entry is foreign: read again, nothing disabled');
        self::assertCount(1, $this->h->transport->requests);
    }
}
