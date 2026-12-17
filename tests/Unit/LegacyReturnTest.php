<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Ipn\IpnResult;
use LiddieFOSSBilling\Ipn\LegacyReturn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A payment started before 0.2.1 returns the payer through ipn.php. Once that return is
 * handled, the payer is sent to the Liddie payment page of the invoice (which states the
 * payment), never anywhere else, and only from the live ipn.php request that asked for it.
 */
final class LegacyReturnTest extends TestCase
{
    private const PAGE = 'https://billing.example/invoice/banklink/abc123/3';
    private const QUERY = ['gateway_id' => '3', 'invoice_id' => '7', 'invoice_hash' => 'abc123', 'redirect' => '1'];

    public function testAHandledReturnGoesToThePaymentPageWithTheReturnMarker(): void
    {
        $result = IpnResult::handled(IpnResult::KIND_RETURN, 'read back', 7, '6a0000000000000000000001');

        self::assertSame(self::PAGE . '?liddie_return=1', LegacyReturn::target($result, self::QUERY, '/ipn.php', self::PAGE));
        self::assertSame(self::PAGE . '?liddie_return=1', LegacyReturn::target($result, self::QUERY, '/billing/ipn.php', self::PAGE), 'FOSSBilling in a sub-folder');
        self::assertSame(self::PAGE . '?liddie_return=1', LegacyReturn::target(IpnResult::handled(IpnResult::KIND_RETURN, 'no payment', 7, null), self::QUERY, '/ipn.php', self::PAGE));
        self::assertSame('/invoice/banklink/abc123/3?liddie_return=1', LegacyReturn::target($result, self::QUERY, '/ipn.php', '/invoice/banklink/abc123/3'));
    }

    /** @return iterable<string, array{0: IpnResult, 1: array<string, string>, 2: string, 3: ?string}> */
    public static function untouched(): iterable
    {
        $ok = IpnResult::handled(IpnResult::KIND_RETURN, 'read back', 7, null);
        yield 'a webhook' => [IpnResult::handled(IpnResult::KIND_WEBHOOK, 'paid', 7, null), self::QUERY, '/ipn.php', self::PAGE];
        yield 'a refused return (forged hash)' => [IpnResult::failed(IpnResult::KIND_RETURN, 403, 'refused', 7), self::QUERY, '/ipn.php', self::PAGE];
        yield 'a return without an invoice' => [IpnResult::handled(IpnResult::KIND_RETURN, 'x', null, null), self::QUERY, '/ipn.php', self::PAGE];
        yield 'an unknown request' => [IpnResult::failed(IpnResult::KIND_UNKNOWN, 400, 'x'), self::QUERY, '/ipn.php', self::PAGE];
        yield 'reprocessed from the admin API' => [$ok, self::QUERY, '/index.php', self::PAGE];
        yield 'reprocessed by the cron' => [$ok, [], 'cron.php', self::PAGE];
        yield 'a script that only ends in ipn.php' => [$ok, self::QUERY, '/notipn.php', self::PAGE];
        yield 'no redirect asked' => [$ok, array_diff_key(self::QUERY, ['redirect' => true]), '/ipn.php', self::PAGE];
        yield 'no invoice hash' => [$ok, array_diff_key(self::QUERY, ['invoice_hash' => true]), '/ipn.php', self::PAGE];
        yield 'no payment page known' => [$ok, self::QUERY, '/ipn.php', null];
        yield 'a protocol-relative page' => [$ok, self::QUERY, '/ipn.php', '//evil.example/invoice/banklink/abc123/3'];
        yield 'a backslash page' => [$ok, self::QUERY, '/ipn.php', '/\\evil.example/invoice'];
        yield 'a script page' => [$ok, self::QUERY, '/ipn.php', 'javascript:alert(1)'];
        yield 'a page with a quote' => [$ok, self::QUERY, '/ipn.php', 'https://billing.example/invoice/"><script>'];
        yield 'a relative page' => [$ok, self::QUERY, '/ipn.php', 'invoice/banklink/abc123/3'];
        yield 'credentials in the host part' => [$ok, self::QUERY, '/ipn.php', 'https://billing.example\\@evil.example/x'];
    }

    /** @param array<string, string> $query */
    #[DataProvider('untouched')]
    public function testAnythingElseKeepsTheIpnAnswer(IpnResult $result, array $query, string $script, ?string $page): void
    {
        self::assertNull(LegacyReturn::target($result, $query, $script, $page));
    }
}
