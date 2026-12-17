<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Checkout;

use LiddieFOSSBilling\Vendor\Liddie\LiddieException;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreator;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * A minimum payment in a fiat currency: the exact floor Liddie stated in its coded refusal
 * of a total that is too small, or the published USD minimum of a coin.
 *
 * The coded refusal is
 * `400 {"ok":false,"error":{"code":"AMOUNT_BELOW_MINIMUM","minimumAmount":4.6,"minimumCurrency":"EUR",...}}`.
 * `minimumAmount` is in the request's fiat (the invoice currency), rounded up to the cent.
 *
 * Zero trust: read only from the structured fields of a coded refusal (never the message
 * text), only a positive plain decimal below MAX, only USD or EUR. Anything else is no figure.
 */
final class CodedMinimum
{
    public const ERROR_CODE = 'AMOUNT_BELOW_MINIMUM';

    /** Largest minimum accepted from an untrusted source; anything at or above it is a lie. */
    public const MAX = '1000000';

    private function __construct(
        public readonly string $amount,
        public readonly string $currency,
    ) {
    }

    /** A validated minimum, or null for anything that is not a sane positive amount in USD or EUR. */
    public static function of(mixed $amount, mixed $currency): ?self
    {
        if (!\is_string($currency)) {
            return null;
        }
        $currency = strtoupper($currency);
        $decimal = self::decimal($amount);
        if ($decimal === null || !\in_array($currency, PaymentCreator::SUPPORTED_FIAT, true)) {
            return null;
        }
        if (!Decimal::isPositive($decimal) || Decimal::compare($decimal, self::MAX) >= 0) {
            return null;
        }

        return new self($decimal, $currency);
    }

    /** The coded minimum carried by a refusal (anywhere in the exception chain), or null. */
    public static function fromFailure(\Throwable $failure): ?self
    {
        for ($e = $failure, $depth = 0; $e !== null && $depth < 6; $e = $e->getPrevious(), ++$depth) {
            if ($e instanceof LiddieException && $e->errorCode === self::ERROR_CODE) {
                return self::fromBody($e->body);
            }
        }

        return null;
    }

    public static function fromBody(mixed $body): ?self
    {
        $error = \is_array($body) ? ($body['error'] ?? null) : null;
        if (!\is_array($error) || ($error['code'] ?? null) !== self::ERROR_CODE) {
            return null;
        }

        return self::of($error['minimumAmount'] ?? null, $error['minimumCurrency'] ?? null);
    }

    /** Whether $total (a plain decimal in $currency) is below this minimum. Another currency: unknown, so false. */
    public function isAbove(string $total, string $currency): bool
    {
        if (strtoupper($currency) !== $this->currency || !Decimal::isPlainDecimal($total)) {
            return false;
        }

        return Decimal::compare($this->amount, $total) > 0;
    }

    /** "23" -> "23.00", "4.601" -> "4.61": two decimals, never rounded down. */
    public function display(): string
    {
        return self::twoDecimalsUp($this->amount);
    }

    /** A plain decimal with two decimals, rounded up (a minimum must never read lower than it is). */
    public static function twoDecimalsUp(string $amount): string
    {
        [$whole, $fraction] = array_pad(explode('.', Decimal::normalize($amount), 2), 2, '');
        $cents = str_pad(substr($fraction, 0, 2), 2, '0');
        $roundUp = rtrim(substr($fraction, 2), '0') !== '';
        if (!$roundUp) {
            return $whole . '.' . $cents;
        }
        $digits = Decimal::multiplyBy($whole . '.' . $cents, 100);
        $next = self::increment($digits);
        $next = str_pad($next, 3, '0', STR_PAD_LEFT);

        return ltrim(substr($next, 0, -2), '0') === '' ? '0.' . substr($next, -2) : ltrim(substr($next, 0, -2), '0') . '.' . substr($next, -2);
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

    private static function decimal(mixed $value): ?string
    {
        if (\is_string($value)) {
            return Decimal::isPlainDecimal($value) ? Decimal::normalize($value) : null;
        }

        return Decimal::fromJsonNumber($value);
    }
}
