<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain;

use LiddieFOSSBilling\Vendor\Liddie\LiddieClient;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\Decimal;

/**
 * The last confirmed state of an order's latest Liddie payment, as a read-back showed it
 * when the core applied it: the payer status and the figures (Requested, Received, coin).
 * Remaining is derived, never stored.
 *
 * DISPLAY ONLY. It lets an admin panel or a return page say something true when Liddie
 * cannot be read right now ("last confirmed: Underpaid, Received 0.2 LTC"). Nothing in the
 * core reads it to decide money: it never marks an order paid, never credits, never closes
 * and never offers a payment. It is stored in the order (Port\StoresPaymentSnapshots) as the
 * JSON of toJson(); fromJson() treats that stored text as untrusted and returns null for
 * anything it did not write.
 */
final class PaymentSnapshot
{
    /** Longest stored text accepted back (the core writes about 200 bytes). */
    public const MAX_JSON_BYTES = 1024;

    private const FORMAT = 1;
    private const MAX_FIGURE_LENGTH = 40;
    private const TICKER = '/^[A-Z0-9_]{2,20}$/D';
    private const PAYMENT_ID = '/^[0-9a-fA-F]{24}$/D';

    /** Statuses that mean money arrived for the payment: their Received is never zero. */
    private const MONEY_RECEIVED = [CustomerStatus::Paid, CustomerStatus::PartiallyPaid, CustomerStatus::Underpaid, CustomerStatus::UnderReview];

    public readonly ?string $requested;
    public readonly ?string $received;
    public readonly ?string $coin;

    /**
     * @param string $paymentId The Liddie payment these figures belong to.
     * @param CustomerStatus $status The payer status the core applied for it.
     * @param string|null $requested The crypto amount the payment asked for (plain decimal), null when unknown.
     * @param string|null $received The crypto amount received (plain decimal), null when unknown.
     * @param string|null $coin The Liddie ticker ("LTC", "USDT_TRC20"), null when unknown.
     * @param int $recordedAt Unix time of the read that confirmed it.
     */
    public function __construct(
        public readonly string $paymentId,
        public readonly CustomerStatus $status,
        ?string $requested,
        ?string $received,
        ?string $coin,
        public readonly int $recordedAt,
    ) {
        LiddieClient::assertPaymentId($paymentId);
        $this->requested = self::figure($requested);
        $received = self::figure($received);
        // A status that means money arrived (Paid, Partially paid, Underpaid, Under review) with a
        // Received of zero is a stale or incomplete read, not a figure: it reads as unknown
        // (Terms::FIGURE_NOT_CONFIRMED), never as "Received 0" next to "your payment was received".
        $this->received = $received !== null && !Decimal::isPositive($received) && \in_array($status, self::MONEY_RECEIVED, true) ? null : $received;
        $this->coin = $coin !== null && preg_match(self::TICKER, $coin) === 1 ? $coin : null;
    }

    /**
     * Requested minus Received, exact, written with as many decimals as the longer of the two
     * ("0.22397510"). Null when either is unknown or Received exceeds Requested: never a
     * made-up or negative remainder.
     */
    public function remaining(): ?string
    {
        if ($this->requested === null || $this->received === null) {
            return null;
        }
        $difference = Decimal::subtract($this->requested, $this->received);
        if ($difference === null) {
            return null;
        }
        $scale = max(self::scale($this->requested), self::scale($this->received));
        [$integer, $fraction] = array_pad(explode('.', $difference, 2), 2, '');

        return $scale === 0 ? $integer : $integer . '.' . str_pad($fraction, $scale, '0');
    }

    /**
     * The three figures with the coin TICKER, for a label/value list (Terms::REQUESTED, RECEIVED,
     * REMAINING): "0.5 LTC", "10 USDT_TRC20", the bare amount without a coin, null for an
     * unknown figure (the adapter leaves that row out; it never prints a guess). For text a
     * payer reads use displayFigures(), which prints the coin symbol.
     *
     * @return array{requested: string|null, received: string|null, remaining: string|null}
     */
    public function figures(): array
    {
        return [
            'requested' => $this->withCoin($this->requested, $this->coin),
            'received' => $this->withCoin($this->received, $this->coin),
            'remaining' => $this->withCoin($this->remaining(), $this->coin),
        ];
    }

    /**
     * figures() with the coin SYMBOL of the Liddie registry (Terms::symbol()): "10 USDT" for
     * USDT_TRC20, "0.5 LTC"; an unknown ticker is printed as it is. Same rows, same nulls.
     *
     * @return array{requested: string|null, received: string|null, remaining: string|null}
     */
    public function displayFigures(): array
    {
        $symbol = $this->coin === null ? null : Terms::symbol($this->coin);

        return [
            'requested' => $this->withCoin($this->requested, $symbol),
            'received' => $this->withCoin($this->received, $symbol),
            'remaining' => $this->withCoin($this->remaining(), $symbol),
        ];
    }

    /** Whether the status is one the payer cannot act on any more (the payment ended, or money waits for a person). */
    public function isFinal(): bool
    {
        return \in_array($this->status, [CustomerStatus::Paid, CustomerStatus::Underpaid, CustomerStatus::UnderReview, CustomerStatus::Expired, CustomerStatus::Cancelled], true);
    }

    public function toJson(): string
    {
        return json_encode([
            'v' => self::FORMAT,
            'p' => $this->paymentId,
            's' => $this->status->value,
            'rq' => $this->requested,
            'rc' => $this->received,
            'c' => $this->coin,
            't' => $this->recordedAt,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** The snapshot a stored text describes, or null for anything malformed, foreign or oversized. */
    public static function fromJson(?string $json): ?self
    {
        if ($json === null || $json === '' || \strlen($json) > self::MAX_JSON_BYTES) {
            return null;
        }
        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!\is_array($data) || ($data['v'] ?? null) !== self::FORMAT) {
            return null;
        }
        $paymentId = $data['p'] ?? null;
        $status = \is_string($data['s'] ?? null) ? CustomerStatus::tryFrom($data['s']) : null;
        $recordedAt = $data['t'] ?? null;
        if (!\is_string($paymentId) || $status === null || !\is_int($recordedAt) || $recordedAt < 0) {
            return null;
        }
        foreach (['rq', 'rc', 'c'] as $field) {
            $value = $data[$field] ?? null;
            if ($value !== null && !\is_string($value)) {
                return null;
            }
        }
        if (preg_match(self::PAYMENT_ID, $paymentId) !== 1) {
            return null;
        }
        $requested = self::nullableString($data['rq'] ?? null);
        $received = self::nullableString($data['rc'] ?? null);
        $coin = self::nullableString($data['c'] ?? null);
        $snapshot = new self($paymentId, $status, $requested, $received, $coin, $recordedAt);
        // A figure or coin the constructor had to drop means the text was not ours.
        if (($requested === null) !== ($snapshot->requested === null)
            || ($received === null) !== (self::figure($received) === null)
            || $snapshot->coin !== $coin) {
            return null;
        }

        return $snapshot;
    }

    private static function nullableString(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }

    private function withCoin(?string $amount, ?string $coin): ?string
    {
        if ($amount === null) {
            return null;
        }

        return $coin === null ? $amount : $amount . ' ' . $coin;
    }

    private static function figure(?string $amount): ?string
    {
        if ($amount === null || \strlen($amount) > self::MAX_FIGURE_LENGTH || !Decimal::isPlainDecimal($amount)) {
            return null;
        }

        return Decimal::normalize($amount);
    }

    private static function scale(string $amount): int
    {
        return \strlen(explode('.', $amount, 2)[1] ?? '');
    }
}
