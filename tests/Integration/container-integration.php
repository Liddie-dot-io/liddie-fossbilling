<?php

declare(strict_types=1);

/*
 * Integration test of the FOSSBilling glue against the real platform and MariaDB. Runs
 * INSIDE the plugin-lab container (it needs FOSSBilling's bootstrap and database), with the
 * adapter mounted at library/Payment/Adapter/Liddie and the lab set up by
 * plugin-lab/platforms/fossbilling/setup.sh:
 *
 *   docker compose exec -T fossbilling sh -c 'cat > /tmp/liddie-it.php' < tests/Integration/container-integration.php
 *   docker compose exec -T -u www-data fossbilling php /tmp/liddie-it.php
 *
 * It never calls Liddie: payment ids are synthetic and the money path is driven through
 * the adapter's store, exactly as the core drives it after a verified read-back.
 * Exit code 0 when every check passed. Prints only ids and counters.
 */

use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Platform\FossFactory;
use LiddieFOSSBilling\Platform\FossInvoiceBilling;
use LiddieFOSSBilling\Store\InvoiceOrderStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\SystemClock;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

chdir('/var/www/html');
require '/var/www/html/load.php';
$di = include '/var/www/html/di.php';
$di['translate']();
require_once '/var/www/html/library/Payment/Adapter/Liddie/lib/bootstrap.php';

$failures = 0;
$check = static function (bool $ok, string $what) use (&$failures): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) {
        $failures++;
    }
};

$gatewayId = (int) $di['dbal']->fetchOne("SELECT id FROM pay_gateway WHERE gateway = 'Liddie' ORDER BY id ASC LIMIT 1");
$clientId = (int) $di['dbal']->fetchOne("SELECT id FROM client WHERE email = 'customer@lab.invalid'");
if ($gatewayId === 0 || $clientId === 0) {
    fwrite(STDERR, "The lab is not set up: run plugin-lab/platforms/fossbilling/setup.sh\n");
    exit(2);
}

/** A fresh approved, unpaid USD invoice of the lab customer. */
$newInvoice = static function (string $total) use ($di, $clientId): int {
    $client = $di['db']->getExistingModelById('Client', $clientId);
    $invoice = $di['mod_service']('Invoice')->prepareInvoice($client, [
        'items' => [['title' => 'Liddie integration test', 'price' => $total, 'quantity' => 1]],
        'approve' => true,
    ]);

    return (int) $invoice->id;
};
$syntheticPaymentId = static fn (): string => bin2hex(random_bytes(12));

$db = FossFactory::database($di);
$billing = new FossInvoiceBilling($di, $db);
$store = static fn (Database $db): InvoiceOrderStore => new InvoiceOrderStore($db, $billing, new SystemClock(), $gatewayId);

$credits = static fn (int $invoiceId): int => (int) $di['dbal']->fetchOne(
    "SELECT COUNT(*) FROM client_balance b JOIN transaction t ON b.type = 'transaction' AND b.rel_id = t.id WHERE t.invoice_id = ?",
    [$invoiceId],
);

// 1. The snapshot reads the invoice as FOSSBilling computes it.
$invoiceId = $newInvoice('12.34');
$snapshot = $billing->invoice($invoiceId);
$check($snapshot !== null && $snapshot->total === '12.34' && $snapshot->currency === 'USD' && $snapshot->isUnpaid(), 'invoice snapshot: total, currency and status');
$check($billing->invoice(999999999) === null, 'invoice snapshot: unknown invoice is null');

$clientBalance = static fn (): float => (float) $di['dbal']->fetchOne('SELECT COALESCE(SUM(amount), 0) FROM client_balance WHERE client_id = ?', [$clientId]);
$balanceBefore = $clientBalance();

// 2. markPaid on MariaDB: one winner, the invoice paid from one credit, a processed transaction.
$orders = $store($db);
$paymentId = $syntheticPaymentId();
$orders->attachPayment((string) $invoiceId, $paymentId);
$first = $orders->markPaid((string) $invoiceId, $paymentId);
$second = $orders->markPaid((string) $invoiceId, $paymentId);
$status = $di['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', [$invoiceId]);
$tx = $di['dbal']->fetchAssociative('SELECT status, txn_id, amount, currency, type FROM transaction WHERE invoice_id = ? AND txn_id = ?', [$invoiceId, $paymentId]);
$check($first && !$second, 'markPaid: exactly one winner');
$check($status === 'paid', 'markPaid: FOSSBilling invoice is paid');
$check($credits($invoiceId) === 1, 'markPaid: exactly one credit on the client balance');
$check(is_array($tx) && $tx['status'] === 'processed' && $tx['currency'] === 'USD' && $tx['type'] === 'payment' && (float) $tx['amount'] === 12.34, 'markPaid: a processed payment transaction carries the Liddie payment id');
$check(abs($clientBalance() - $balanceBefore) < 0.00001, 'markPaid: the credit was spent on the invoice (client balance unchanged)');

// 3. applyPayment is idempotent on its own (a crash between the credit and the bookkeeping).
$billing->applyPayment($invoiceId, $paymentId, $gatewayId, null, '12.34', 'USD');
$check($credits($invoiceId) === 1 && abs($clientBalance() - $balanceBefore) < 0.00001, 'applyPayment again: no second credit, balance unchanged');

// A redelivery on a new IPN request carries a new FOSSBilling transaction id: still no second credit.
$di['dbal']->executeStatement("INSERT INTO transaction (gateway_id, status, ipn, created_at, updated_at) VALUES (?, 'received', '{}', NOW(), NOW())", [$gatewayId]);
$redeliveryTx = (int) $di['dbal']->lastInsertId();
$billing->applyPayment($invoiceId, $paymentId, $gatewayId, $redeliveryTx, '12.34', 'USD');
$check($credits($invoiceId) === 1 && abs($clientBalance() - $balanceBefore) < 0.00001, 'applyPayment on a new IPN transaction: no second credit');

// 4. Concurrency: N processes race to mark the same invoice paid with the same payment.
$raceInvoice = $newInvoice('20.00');
$racePayment = $syntheticPaymentId();
$store($db)->attachPayment((string) $raceInvoice, $racePayment);
$workerSource = '/tmp/liddie-it-worker-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($workerSource, <<<'PHP'
<?php
declare(strict_types=1);
chdir('/var/www/html');
require '/var/www/html/load.php';
$di = include '/var/www/html/di.php';
require_once '/var/www/html/library/Payment/Adapter/Liddie/lib/bootstrap.php';
$db = LiddieFOSSBilling\Platform\FossFactory::database($di);
$store = new LiddieFOSSBilling\Store\InvoiceOrderStore($db, new LiddieFOSSBilling\Platform\FossInvoiceBilling($di, $db), new LiddieFOSSBilling\Vendor\Liddie\PluginCore\Support\SystemClock(), (int) $argv[3]);
try {
    echo $store->markPaid($argv[1], $argv[2]) ? 'won' : 'lost';
} catch (\Throwable $e) {
    echo 'error:' . $e::class;
}
PHP);
$workers = [];
for ($i = 0; $i < 6; $i++) {
    $process = proc_open(['php', $workerSource, (string) $raceInvoice, $racePayment, (string) $gatewayId], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        fwrite(STDERR, "could not start a worker\n");
        exit(2);
    }
    $workers[] = [$process, $pipes];
}
$outcomes = [];
foreach ($workers as [$process, $pipes]) {
    $outcomes[] = trim((string) stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
}
unlink($workerSource);
$counts = array_count_values($outcomes);
$row = $db->fetchRow('SELECT paid_transitions, fulfilment FROM liddie_invoice WHERE invoice_id = ?', [$raceInvoice]);
$check(($counts['won'] ?? 0) === 1, 'race: exactly one of 6 concurrent workers won (' . json_encode($counts) . ')');
$check((int) ($row['paid_transitions'] ?? 0) === 1 && ($row['fulfilment'] ?? null) === InvoiceOrderStore::FULFILMENT_DONE, 'race: one paid transition, fulfilment done');
$check($credits($raceInvoice) === 1, 'race: exactly one credit');

// 5. A different payment can never pay an invoice another payment already paid.
$other = $syntheticPaymentId();
$store($db)->attachPayment((string) $raceInvoice, $other);
$check(!$store($db)->markPaid((string) $raceInvoice, $other) && $credits($raceInvoice) === 1, 'second payment on a paid invoice: refused, no credit');

// 6. A payment id cannot be attached to two invoices.
$third = $newInvoice('5.00');
try {
    $store($db)->attachPayment((string) $third, $paymentId);
    $check(false, 'attachPayment: a payment id bound to another invoice is refused');
} catch (\RuntimeException) {
    $check(true, 'attachPayment: a payment id bound to another invoice is refused');
}

// 7. An invoice cancelled in FOSSBilling is not payable by Liddie any more.
$di['dbal']->executeStatement("UPDATE invoice SET status = 'canceled' WHERE id = ?", [$third]);
$check($store($db)->find((string) $third)?->state->canBecomePaid() === false, 'cancelled invoice: not payable');

// 8. The 0.1.1 columns exist on MariaDB (added to an existing install by Schema::ensure).
$columns = array_column($di['dbal']->fetchAllAssociative('SHOW COLUMNS FROM liddie_invoice'), 'Field');
$check(array_diff(['paid_amount', 'paid_currency', 'return_checked_at'], $columns) === [], 'schema: the 0.1.1 columns are present');
$check(in_array('liddie_snapshot', $columns, true), 'schema: the 0.2.2 snapshot column is present');

// 8b. The last confirmed payment state (core StoresPaymentSnapshots) round-trips on MariaDB.
$snapInvoice = $newInvoice('6.00');
$snapText = '{"v":1,"p":"' . $syntheticPaymentId() . '","s":"underpaid","rq":"0.5","rc":"0.2","c":"LTC","t":1766000000}';
$store($db)->saveLiddieSnapshot((string) $snapInvoice, $snapText);
$check($store($db)->loadLiddieSnapshot((string) $snapInvoice) === $snapText && $store($db)->loadLiddieSnapshot('999999999') === null, 'snapshot store: one text per invoice, none for another');

// 9. A settled payment for an invoice cancelled, refunded or already paid in FOSSBilling is never credited.
foreach (['canceled', 'refunded', 'paid'] as $fbStatus) {
    $invoice = $newInvoice('11.11');
    $payment = $syntheticPaymentId();
    $store($db)->attachPayment((string) $invoice, $payment);
    $di['dbal']->executeStatement('UPDATE invoice SET status = ? WHERE id = ?', [$fbStatus, $invoice]);
    $before = $clientBalance();
    $won = $store($db)->markPaid((string) $invoice, $payment);
    $row = $db->fetchRow('SELECT state, needs_review, paid_transitions FROM liddie_invoice WHERE invoice_id = ?', [$invoice]);
    $notes = (int) $di['dbal']->fetchOne('SELECT COUNT(*) FROM liddie_note WHERE invoice_id = ?', [$invoice]);
    $check(
        !$won && $credits($invoice) === 0 && abs($clientBalance() - $before) < 0.00001
            && ($row['state'] ?? null) === 'pending' && (int) ($row['needs_review'] ?? 0) === 1 && (int) ($row['paid_transitions'] ?? 1) === 0 && $notes === 1,
        'settled payment for a ' . $fbStatus . ' invoice: no credit, balance unchanged, flagged for review with a note',
    );
}

// 10. An invoice edited between the paid transition and the credit is not credited with the new total.
$edited = $newInvoice('15.00');
$editedPayment = $syntheticPaymentId();
$store($db)->attachPayment((string) $edited, $editedPayment);
// The state a crash right after the transition leaves behind: paid, fulfilment due, verified at 15.00 USD.
$db->execute("UPDATE liddie_invoice SET state = 'paid', paid_by_payment_id = ?, paid_transitions = 1, fulfilment = 'due', paid_amount = '15.00', paid_currency = 'USD' WHERE invoice_id = ?", [$editedPayment, $edited]);
$di['dbal']->executeStatement('UPDATE invoice_item SET price = 99 WHERE invoice_id = ?', [$edited]);
$before = $clientBalance();
$completed = $store($db)->completeFulfilment($edited);
$row = $db->fetchRow('SELECT state, needs_review, fulfilment FROM liddie_invoice WHERE invoice_id = ?', [$edited]);
$check(
    !$completed && $credits($edited) === 0 && abs($clientBalance() - $before) < 0.00001
        && ($row['state'] ?? null) === 'on_hold' && ($row['fulfilment'] ?? null) === 'none' && (int) ($row['needs_review'] ?? 0) === 1
        && $di['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', [$edited]) === 'unpaid',
    'invoice edited before the credit: not credited, released for review, invoice still unpaid',
);

// 11. The core's "money was received" marker on MariaDB: has() reads without recording, and an
// ended payment with money is held through the core applier (never paid, never a clean expiry).
$events = new LiddieFOSSBilling\Store\EventStore($db, new SystemClock());
$endedInvoice = $newInvoice('49.90');
$endedPayment = $syntheticPaymentId();
$store($db)->attachPayment((string) $endedInvoice, $endedPayment);
$marker = 'liddie:' . $endedInvoice . ':received:' . $endedPayment;
$check(!$events->has($marker) && !$events->has($marker), 'has(): an absent key reads false and records nothing');
$applier = new LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\SettlementApplier($store($db), $events, new LiddieFOSSBilling\Log\FossLogger($di['logger']));
$order = $store($db)->find((string) $endedInvoice);
$endedRead = ['_id' => $endedPayment, 'status' => 'EXPIRED', 'currency' => 'LTC', 'amount' => 0.5, 'amountExact' => '0.5', 'amountPaid' => 0.2, 'amountPaidExact' => '0.2'];
$result = $order === null ? null : $applier->apply($order, $endedPayment, LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\ReadBackDecision::decide($endedRead), $endedRead);
$row = $db->fetchRow('SELECT state, needs_review, paid_transitions FROM liddie_invoice WHERE invoice_id = ?', [$endedInvoice]);
$note = (string) $di['dbal']->fetchOne('SELECT note FROM liddie_note WHERE invoice_id = ? ORDER BY id DESC LIMIT 1', [$endedInvoice]);
$check(
    $result !== null && $result->decision->outcome === LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Outcome::Underpaid
        && $events->has($marker) && ($row['state'] ?? null) === 'on_hold' && (int) ($row['needs_review'] ?? 0) === 1 && (int) ($row['paid_transitions'] ?? 1) === 0
        && $credits($endedInvoice) === 0 && str_contains($note, 'Underpaid (Expired after part of the amount was received). Requested: 0.5 LTC. Received: 0.2 LTC. Remaining: 0.3 LTC.'),
    'ended payment with money: held as Underpaid with the figures, marker recorded, no credit',
);
// A later read that lost the amount (stale zero) still holds it: the marker answers.
$stale = ['amountPaid' => 0, 'amountPaidExact' => '0'] + $endedRead;
$again = $order === null ? null : $applier->apply($order, $endedPayment, LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\ReadBackDecision::decide($stale), $stale);
$check($again !== null && $again->decision->outcome === LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Outcome::Underpaid && $credits($endedInvoice) === 0, 'ended payment, later stale zero: still Underpaid, no credit');

// 12. The scheduled reconcile never starves a new invoice (core b705eac): half the batch for the
// newest never-checked invoices, the rest least recently checked; held (Underpaid) ones stay candidates.
sleep(1);
$since = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$lane = [];
foreach (range(1, 4) as $unused) {
    $id = $newInvoice('7.00');
    $store($db)->attachPayment((string) $id, $syntheticPaymentId());
    $lane[] = $id;
}
[$la, $lb, $lc, $ld] = $lane;
$store($db)->holdForReview((string) $la);
$listed = static fn (int $limit): array => array_map(static fn ($o): int => (int) $o->id, $store($db)->findAwaitingPayment($since, $limit));
$check($listed(1) === [$ld], 'reconcile: the newest never-checked invoice is read on the next run');
$check($listed(3) === [$ld, $lc, $la], 'reconcile: half the batch for the newest, the rest least recently checked, a held invoice included');
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
foreach ([$la, $lb, $lc, $ld] as $i => $id) {
    $store($db)->markChecked((string) $id, $now->modify('+' . $i . ' seconds'));
}
$check($listed(100) === [$la, $lb, $lc, $ld], 'reconcile: once checked, least recently checked first, no duplicates');

echo $failures === 0 ? "ALL PASSED\n" : $failures . " FAILED\n";
exit($failures === 0 ? 0 : 1);
