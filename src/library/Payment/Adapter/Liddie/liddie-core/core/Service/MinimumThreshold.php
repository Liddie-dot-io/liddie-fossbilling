<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service;

/**
 * The minimum of one coin in the store currency, as thresholds in minor units (cents for
 * EUR and USD) that a checkout compares the order total with:
 *
 * - $amount: the figure to show ("23.00"), null when none is known in that currency;
 * - $belowUnits: a total under it is CERTAINLY below the minimum (disable the coin);
 * - $hintUnits: a total under it shows the minimum but keeps the coin selectable
 *   (possibly below: the figure is an estimate);
 * - $aboveUnits: a total at or above it is PROVEN to meet the minimum: the exact figure (the
 *   floor a list read in the store currency states, a USD list figure or a stated one) or,
 *   in EUR, the worst rate of the 0.8 to 1.6 band.
 *   Never an estimate. Null when nothing proves it. A refusal record yields to it only when
 *   the list it comes from was fetched after the refusal (PublishedMinimums).
 *
 * The thresholds only drive the checkout display. Liddie's answer to the payment request
 * stays the final word: a coin that passes here can still be refused.
 */
final class MinimumThreshold
{
    public function __construct(
        public readonly string $currency,
        public readonly int $decimals,
        public readonly ?string $amount,
        public readonly ?int $belowUnits,
        public readonly ?int $hintUnits,
        public readonly ?int $aboveUnits = null,
    ) {
    }

    public static function none(string $currency, int $decimals): self
    {
        return new self($currency, $decimals, null, null, null);
    }

    public function isKnown(): bool
    {
        return $this->belowUnits !== null || $this->hintUnits !== null;
    }

    /** Whether a total of $units minor units is proven to meet the minimum. */
    public function provesMet(int $units): bool
    {
        return $this->aboveUnits !== null && $units >= $this->aboveUnits;
    }
}
