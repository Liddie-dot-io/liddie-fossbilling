<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Checkout\PaymentReadRecorder;
use LiddieFOSSBilling\Config\GatewayConfig;
use LiddieFOSSBilling\LiddieGateway;
use LiddieFOSSBilling\Tests\Fake\Fixtures;
use LiddieFOSSBilling\Tests\Fake\Harness;
use LiddieFOSSBilling\Tests\Fake\ScriptedTransport;
use LiddieFOSSBilling\Vendor\Liddie\Http\CurlTransport;
use LiddieFOSSBilling\Vendor\Liddie\Http\Transport;
use LiddieFOSSBilling\Vendor\Liddie\Http\TransportException;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The recorder keeps only successful payment reads, keyed by the id that was requested,
 * never changes what the SDK receives, and stays bounded whatever the API answers.
 */
final class PaymentReadRecorderTest extends TestCase
{
    private const BASE = 'https://sandbox.liddie.io/api/v1/payments/';
    private const ID = '6a0000000000000000000001';

    public function testASuccessfulPaymentReadIsKeptAndPassedThroughUnchanged(): void
    {
        $recorder = new PaymentReadRecorder();
        $answer = ScriptedTransport::json(200, ['_id' => self::ID, 'status' => 'PARTIALLY_PAID']);
        $transport = $recorder->wrap(new ScriptedTransport([$answer]));

        self::assertSame($answer, $transport->send('GET', self::BASE . self::ID, [], null, 5.0));
        self::assertSame(['_id' => self::ID, 'status' => 'PARTIALLY_PAID'], $recorder->payment(self::ID));
        self::assertNull($recorder->payment('6a0000000000000000000002'));
    }

    /** @return iterable<string, array{0: string, 1: string, 2: array{0: int, 1: string}}> */
    public static function ignoredAnswers(): iterable
    {
        yield 'not found' => ['GET', self::BASE . self::ID, ScriptedTransport::json(404, ['ok' => false, 'error' => ['code' => 'PAYMENT_NOT_FOUND', 'message' => 'x']])];
        yield 'edge challenge' => ['GET', self::BASE . self::ID, ScriptedTransport::edgeChallenge()];
        yield 'rate limited' => ['GET', self::BASE . self::ID, ScriptedTransport::json(429, ['ok' => false])];
        yield 'a POST to the payment path' => ['POST', self::BASE . self::ID, ScriptedTransport::json(200, ['_id' => self::ID, 'status' => 'PARTIALLY_PAID'])];
        yield 'a PATCH to the payment path' => ['PATCH', self::BASE . self::ID, ScriptedTransport::json(200, ['_id' => self::ID, 'status' => 'PARTIALLY_PAID'])];
        yield 'a PUT to the payment path' => ['PUT', self::BASE . self::ID, ScriptedTransport::json(200, ['_id' => self::ID, 'status' => 'PARTIALLY_PAID'])];
        yield 'a DELETE of the payment path' => ['DELETE', self::BASE . self::ID, ScriptedTransport::json(200, ['_id' => self::ID, 'status' => 'CANCELLED'])];
        yield 'a lower-case get' => ['get', self::BASE . self::ID, ScriptedTransport::json(200, ['_id' => self::ID, 'status' => 'PARTIALLY_PAID'])];
        yield 'a cancel' => ['POST', self::BASE . self::ID . '/cancel', ScriptedTransport::json(200, ['_id' => self::ID, 'status' => 'CANCELLED'])];
        yield 'a creation' => ['POST', 'https://sandbox.liddie.io/api/v1/payments', ScriptedTransport::json(201, ['_id' => self::ID])];
        yield 'the payment list' => ['GET', 'https://sandbox.liddie.io/api/v1/payments', ScriptedTransport::json(200, ['items' => []])];
        yield 'another path' => ['GET', self::BASE . self::ID . '/simulate', ScriptedTransport::json(200, ['_id' => self::ID])];
        yield 'not JSON' => ['GET', self::BASE . self::ID, [200, '{not json']];
        yield 'an empty object' => ['GET', self::BASE . self::ID, [200, '{}']];
        yield 'a list' => ['GET', self::BASE . self::ID, [200, '[1,2]']];
        yield 'an empty body' => ['GET', self::BASE . self::ID, [200, '']];
        yield 'an oversized body' => ['GET', self::BASE . self::ID, [200, '{"_id":"' . self::ID . '","pad":"' . str_repeat('a', PaymentReadRecorder::MAX_BODY_BYTES) . '"}']];
        yield 'an id too long' => ['GET', self::BASE . str_repeat('a', 65), ScriptedTransport::json(200, ['_id' => 'x'])];
    }

    /** @param array{0: int, 1: string} $answer */
    #[DataProvider('ignoredAnswers')]
    public function testAnythingButASuccessfulPaymentReadIsNotKept(string $method, string $url, array $answer): void
    {
        $recorder = new PaymentReadRecorder();
        $transport = $recorder->wrap(new ScriptedTransport([$answer]));

        self::assertSame($answer, $transport->send($method, $url, [], null, 5.0));
        self::assertNull($recorder->payment(self::ID));
        self::assertNull($recorder->payment(str_repeat('a', 65)));
    }

    public function testATransportFailureIsRethrownAndNothingIsKept(): void
    {
        $recorder = new PaymentReadRecorder();
        $transport = $recorder->wrap(new ScriptedTransport([new TransportException('network down')]));

        try {
            $transport->send('GET', self::BASE . self::ID, [], null, 5.0);
            self::fail('The failure must reach the SDK');
        } catch (TransportException) {
        }
        self::assertNull($recorder->payment(self::ID));
    }

    public function testTheLatestReadOfAPaymentWinsAndResetForgetsEverything(): void
    {
        $recorder = new PaymentReadRecorder();
        $transport = $recorder->wrap(new ScriptedTransport([
            ScriptedTransport::json(200, ['_id' => self::ID, 'status' => 'WAITING']),
            ScriptedTransport::json(200, ['_id' => self::ID, 'status' => 'PARTIALLY_PAID']),
        ]));
        $transport->send('GET', self::BASE . self::ID, [], null, 5.0);
        $transport->send('GET', self::BASE . self::ID, [], null, 5.0);

        self::assertSame('PARTIALLY_PAID', $recorder->payment(self::ID)['status'] ?? null);
        $recorder->reset();
        self::assertNull($recorder->payment(self::ID));
    }

    public function testAtMostMaxPaymentsAreKeptOldestFirstOutEvenForNumericIds(): void
    {
        $recorder = new PaymentReadRecorder();
        $count = PaymentReadRecorder::MAX_PAYMENTS + 3;
        $script = [];
        for ($i = 1; $i <= $count; $i++) {
            $script[] = ScriptedTransport::json(200, ['n' => $i]);
        }
        $transport = $recorder->wrap(new ScriptedTransport($script));
        for ($i = 1; $i <= $count; $i++) {
            $transport->send('GET', self::BASE . (string) (1000 + $i), [], null, 5.0);
        }

        for ($i = 1; $i <= 3; $i++) {
            self::assertNull($recorder->payment((string) (1000 + $i)), 'evicted: ' . $i);
        }
        for ($i = 4; $i <= $count; $i++) {
            self::assertSame(['n' => $i], $recorder->payment((string) (1000 + $i)), 'kept under its own id: ' . $i);
        }
    }

    /** Production builds the gateway without a factory: its transport must go through the recorder. */
    public function testTheProductionGatewayRecordsWhatTheCoreReads(): void
    {
        $h = new Harness();
        $gateway = new LiddieGateway(GatewayConfig::fromArray(Fixtures::config()), $h->db, $h->billing, $h->log, $h->clock);
        $factory = (new \ReflectionProperty(LiddieGateway::class, 'apiFactory'))->getValue($gateway);
        self::assertInstanceOf(ApiFactory::class, $factory);
        $make = (new \ReflectionProperty(ApiFactory::class, 'transportFactory'))->getValue($factory);
        self::assertInstanceOf(\Closure::class, $make);
        $transport = $make();

        self::assertInstanceOf(Transport::class, $transport);
        self::assertNotInstanceOf(CurlTransport::class, $transport, 'The cURL transport is wrapped');
        self::assertTrue((new \ReflectionClass($transport))->isAnonymous());
        self::assertNull($gateway->readBacks()->payment(self::ID));
    }
}
