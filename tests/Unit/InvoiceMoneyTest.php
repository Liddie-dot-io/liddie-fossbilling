<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Tests\Unit;

use LiddieFOSSBilling\Billing\InvoiceMoney;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * FOSSBilling hands invoice totals over as PHP floats. They become two-decimal strings
 * without float arithmetic, and anything odd becomes "0.00", which is never charged.
 */
final class InvoiceMoneyTest extends TestCase
{
    /** @return iterable<string, array{0: mixed, 1: string}> */
    public static function totals(): iterable
    {
        yield 'plain' => [49.9, '49.90'];
        yield 'integer' => [35, '35.00'];
        yield 'half cent rounds up' => [10.005, '10.01'];
        yield 'float noise' => [0.1 + 0.2, '0.30'];
        yield 'tax total' => [12.1 * 1.21, '14.64'];
        yield 'carry' => [99.995, '100.00'];
        yield 'below half a cent' => [0.004, '0.00'];
        yield 'string from the database' => ['49.90', '49.90'];
        yield 'negative' => [-5.0, '0.00'];
        yield 'not a number' => [NAN, '0.00'];
        yield 'infinite' => [INF, '0.00'];
        yield 'markup string' => ['<b>5</b>', '0.00'];
        yield 'null' => [null, '0.00'];
        yield 'array' => [[5], '0.00'];
    }

    #[DataProvider('totals')]
    public function testTotalsBecomeTwoDecimalStrings(mixed $total, string $expected): void
    {
        self::assertSame($expected, InvoiceMoney::total($total));
    }
}
