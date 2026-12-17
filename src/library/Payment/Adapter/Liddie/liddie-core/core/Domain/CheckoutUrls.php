<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain;

/**
 * Where the hosted checkout sends the payer back. The return URL must carry the
 * adapter's own proof that the visitor owns the order (an order key or a signed token);
 * the core never trusts it for anything but showing a status after a read-back.
 */
final class CheckoutUrls
{
    public function __construct(
        public readonly string $returnUrl,
        public readonly string $cancelUrl,
    ) {
        foreach ([$returnUrl, $cancelUrl] as $url) {
            if (\strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false || preg_match('#^https?://#i', $url) !== 1) {
                throw new \InvalidArgumentException('Return and cancel URLs must be absolute http(s) URLs of at most 2048 characters');
            }
        }
    }
}
