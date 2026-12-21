<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Checkout;

use LiddieFOSSBilling\Store\EventStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Logger;

/**
 * Whether the latest return read-back of an invoice failed, kept for the requests within the
 * return cooldown (IpnProcessor::RETURN_COOLDOWN_SECONDS), which read nothing. Without it a
 * reload within the cooldown after a failed read would show the recorded state as if it were
 * live (the picker, "You can pay the invoice again") and the pick would then be refused.
 *
 * Display only, one key per invoice in liddie_event ("liddie:<invoice>:readfailed"): set by a
 * failed read, removed by a successful one. A store that cannot tell is read as "failed", so
 * the page offers nothing rather than a payment step it cannot back. A failed write only costs
 * the notice on those requests: every page still re-checks the invoice before money moves.
 */
final class ReturnReadOutcome
{
    public function __construct(private readonly EventStore $events, private readonly Logger $logger)
    {
    }

    public static function key(int $invoiceId): string
    {
        return 'liddie:' . $invoiceId . ':readfailed';
    }

    /** Keeps the outcome of the read just made (never throws). */
    public function remember(int $invoiceId, bool $readFailed): void
    {
        try {
            if ($readFailed) {
                $this->events->remember(self::key($invoiceId));
            } else {
                $this->events->forget(self::key($invoiceId));
            }
        } catch (\Throwable $e) {
            $this->logger->log('warning', 'Return page: could not keep the outcome of the payment read-back', ['invoiceId' => $invoiceId, 'exception' => $e::class]);
        }
    }

    /** Whether the latest read failed; true when the store cannot tell (never throws). */
    public function lastFailed(int $invoiceId): bool
    {
        try {
            return $this->events->has(self::key($invoiceId));
        } catch (\Throwable $e) {
            $this->logger->log('warning', 'Return page: could not tell whether the last payment read-back failed; offering no payment step', ['invoiceId' => $invoiceId, 'exception' => $e::class]);

            return true;
        }
    }
}
