<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Billing;

use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * Invoice totals as two-decimal strings, without float arithmetic in the adapter.
 *
 * FOSSBilling computes an invoice total with tax as a PHP float (InvoiceService::getTotalWithTax).
 * That float is turned into the shortest decimal string that reads back as the same float
 * (so 0.1 + 0.2 reads "0.30000000000000004", and 10.005 reads "10.005"), then rounded half
 * up to the cent on the digits. Anything that is not a finite, non-negative number reads as
 * "0.00", which the adapter never charges.
 */
final class InvoiceMoney
{
    public static function total(mixed $platformTotal): string
    {
        if (\is_string($platformTotal)) {
            $decimal = Decimal::isPlainDecimal(trim($platformTotal)) ? Decimal::normalize(trim($platformTotal)) : null;
        } else {
            $decimal = Decimal::fromJsonNumber($platformTotal);
        }

        return $decimal === null ? '0.00' : self::toCents($decimal);
    }

    /** Round a plain decimal half up to two decimals ("10.005" -> "10.01", "7" -> "7.00"). */
    public static function toCents(string $decimal): string
    {
        [$whole, $fraction] = array_pad(explode('.', Decimal::normalize($decimal), 2), 2, '');
        $cents = str_pad(substr($fraction, 0, 2), 2, '0');
        $digits = ltrim($whole, '0') . $cents;
        if (($fraction[2] ?? '0') >= '5') {
            $digits = self::increment($digits);
        }
        $digits = str_pad(ltrim($digits, '0'), 3, '0', STR_PAD_LEFT);

        return substr($digits, 0, -2) . '.' . substr($digits, -2);
    }

    private static function increment(string $digits): string
    {
        $result = '';
        $carry = 1;
        for ($i = \strlen($digits) - 1; $i >= 0; $i--) {
            $sum = (int) $digits[$i] + $carry;
            $result = (string) ($sum % 10) . $result;
            $carry = intdiv($sum, 10);
        }

        return ($carry > 0 ? '1' : '') . $result;
    }
}
