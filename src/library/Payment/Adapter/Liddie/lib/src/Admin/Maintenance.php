<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Admin;

use LiddieFOSSBilling\LiddieGateway;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Log\RedactingLogger;

/**
 * The scheduled safety net (FOSSBilling cron, the liddie:reconcile command and the admin
 * "Check payments now" action): reads back the payments of invoices still awaiting
 * payment, through the same path as the webhook, and finishes any paid invoice whose
 * FOSSBilling side effects did not complete. Never throws: a failure is logged and
 * reported, and the next run tries again.
 */
final class Maintenance
{
    public function __construct(private readonly LiddieGateway $gateway)
    {
    }

    /**
     * @return array{checked: int, paid: int, held: int, failures: int, stopped: ?string, completed: int, stillDue: int}
     */
    public function run(): array
    {
        $logger = $this->gateway->logger();
        $completed = 0;
        $failures = 0;
        foreach ($this->gateway->orders()->dueFulfilments() as $invoiceId) {
            try {
                if ($this->gateway->orders()->completeFulfilment($invoiceId)) {
                    $completed++;
                } else {
                    $logger->log('error', 'A settled Liddie payment was not credited: the invoice changed or is no longer unpaid; it is flagged for review', ['invoiceId' => $invoiceId]);
                }
            } catch (\Throwable $e) {
                $failures++;
                $reason = self::reason($e);
                $logger->log('critical', 'A paid Liddie payment could not be applied to its invoice yet; it will be retried: ' . $reason, ['invoiceId' => $invoiceId, 'exception' => $e::class, 'cause' => $e->getPrevious() !== null ? $e->getPrevious()::class : null]);
                $this->noteFailure($invoiceId, $reason);
            }
        }


        try {
            $this->gateway->events()->pruneDeliveries();
        } catch (\Throwable $e) {
            $logger->log('warning', 'Could not prune old Liddie webhook delivery keys; the next run tries again: ' . self::reason($e), ['exception' => $e::class]);
        }

        try {
            // Reads the published minimums when the cached list is older than ten minutes, so a
            // payment page rarely waits for them, and drops the cache rows of the adapter's own minimums store (0.1.2 and earlier).
            // The list is read in each currency a payment page reads it in (min-orders?fiat=):
            // the store's default currency and the account's display currency.
            foreach ($this->minimumCurrencies() as $currency) {
                $this->gateway->minimums()->usdMinimums($currency);
            }
            $this->gateway->database()->execute('DELETE FROM liddie_meta WHERE name LIKE ?', ['minimums:%']);
        } catch (\Throwable $e) {
            $logger->log('warning', 'Could not refresh the Liddie minimum payments; the next run tries again: ' . self::reason($e), ['exception' => $e::class]);
        }

        try {
            $report = $this->gateway->core()->reconciler()->run();
        } catch (\Throwable $e) {
            $logger->log('error', 'Liddie scheduled check failed: ' . self::reason($e), ['exception' => $e::class, 'cause' => $e->getPrevious() !== null ? $e->getPrevious()::class : null]);

            return ['checked' => 0, 'paid' => 0, 'held' => 0, 'failures' => $failures + 1, 'stopped' => 'error', 'completed' => $completed, 'stillDue' => \count($this->gateway->orders()->dueFulfilments())];
        }

        return [
            'checked' => $report->ordersChecked,
            'paid' => $report->ordersMarkedPaid,
            'held' => $report->ordersHeld,
            'failures' => $report->failures + $failures,
            'stopped' => $report->stoppedReason,
            'completed' => $completed,
            'stillDue' => \count($this->gateway->orders()->dueFulfilments()),
        ];
    }

    /**
     * The currencies whose minimums list the scheduled check keeps warm: FOSSBilling's default
     * currency and the display currency Liddie last proved for the account (StoreAlerts), each
     * once. Null (the plain list) when neither is known, as before 0.2.2.
     *
     * @return list<string|null>
     */
    private function minimumCurrencies(): array
    {
        $currencies = [];
        try {
            $row = $this->gateway->database()->fetchRow('SELECT code FROM currency WHERE is_default = 1 LIMIT 1');
            $code = \is_string($row['code'] ?? null) ? strtoupper($row['code']) : '';
            if (preg_match('/^[A-Z]{3}$/D', $code) === 1) {
                $currencies[] = $code;
            }
        } catch (\PDOException | \RuntimeException) {
            // No FOSSBilling currency table (a test database): the display currency still applies.
        }
        $display = (new StoreAlerts($this->gateway->database(), $this->gateway->clock()))->displayCurrency();
        if ($display !== null && !\in_array($display, $currencies, true)) {
            $currencies[] = $display;
        }

        return $currencies === [] ? [null] : $currencies;
    }

    /**
     * The failure in words, with its cause chain, for the log (the core's RedactingLogger
     * scrubs keys and secrets) and the merchant note. Bounded in length.
     */
    private static function reason(\Throwable $e): string
    {
        $parts = [];
        for ($current = $e, $depth = 0; $current !== null && $depth < 3; $current = $current->getPrevious(), ++$depth) {
            $message = trim(preg_replace('/\s+/', ' ', $current->getMessage()) ?? '');
            $parts[] = $message === '' ? $current::class : $message;
        }

        return substr(implode(' (caused by: ', $parts) . str_repeat(')', \count($parts) - 1), 0, 500);
    }

    /** A merchant note on the invoice, once per distinct reason, so the admin page names it. */
    private function noteFailure(int $invoiceId, string $reason): void
    {
        try {
            $key = 'liddie:' . $invoiceId . ':apply-failed:' . substr(hash('sha256', $reason), 0, 16);
            if ($this->gateway->events()->remember($key)) {
                $this->gateway->orders()->addNote((string) $invoiceId, 'The verified Liddie payment could not be applied to the invoice yet; the scheduled check retries it. Reason: ' . RedactingLogger::scrub($reason));
            }
        } catch (\Throwable $e) {
            $this->gateway->logger()->log('warning', 'Could not record why a Liddie payment was not applied', ['invoiceId' => $invoiceId, 'exception' => $e::class]);
        }
    }
}
