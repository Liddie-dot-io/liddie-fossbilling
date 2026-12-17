<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Admin;

use LiddieFOSSBilling\LiddieGateway;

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
                $logger->log('critical', 'A paid Liddie payment could not be applied to its invoice yet; it will be retried', ['invoiceId' => $invoiceId, 'exception' => $e::class]);
            }
        }

        try {
            $this->gateway->events()->pruneDeliveries();
        } catch (\Throwable $e) {
            $logger->log('warning', 'Could not prune old Liddie webhook delivery keys; the next run tries again', ['exception' => $e::class]);
        }

        try {
            $report = $this->gateway->core()->reconciler()->run();
        } catch (\Throwable $e) {
            $logger->log('error', 'Liddie scheduled check failed', ['exception' => $e::class]);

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
}
