<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Ipn;

use LiddieFOSSBilling\Checkout\ReturnReadOutcome;
use LiddieFOSSBilling\LiddieGateway;
use LiddieFOSSBilling\Store\InvoiceOrderStore;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Domain\Outcome;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\I18n\Terms;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\WebhookResponse;

/**
 * Handles what FOSSBilling's ipn.php received for the Liddie gateway. Two kinds:
 *
 * - A Liddie webhook (POST, JSON, x-liddie-sig): handed byte-for-byte to the core, which
 *   verifies the HMAC over the raw body and the timestamp window, reads the payment back
 *   with the merchant key and applies the decision once. The webhook is a hint, never proof.
 * - The payer returning from the hosted checkout (GET ...&redirect=1&invoice_hash=...): the
 *   invoice hash is compared in constant time, then the payment is read back through the
 *   same path. Only payments started before 0.2.1 return this way; the adapter then sends the
 *   payer to the Liddie payment page, which states the payment (LegacyReturn).
 *
 * Anything else is refused and changes nothing.
 */
final class IpnProcessor
{
    /**
     * A payer return reads the payment back at most once per this many seconds per invoice.
     * The return URL is reachable by anyone holding the invoice link, and every read-back
     * spends the merchant-wide API rate limit that webhooks and checkouts of other customers
     * share. The webhook and the scheduled check settle the invoice in any case.
     */
    public const RETURN_COOLDOWN_SECONDS = 15;

    public function __construct(private readonly LiddieGateway $gateway)
    {
    }

    /**
     * @param array<array-key, mixed> $ipn The request as FOSSBilling stored it (get, post, server, http_raw_post_data).
     */
    public function process(int $transactionId, array $ipn): IpnResult
    {
        $headers = self::headers($ipn['server'] ?? null);
        $rawBody = \is_string($ipn['http_raw_post_data'] ?? null) ? $ipn['http_raw_post_data'] : '';
        $query = \is_array($ipn['get'] ?? null) ? $ipn['get'] : [];

        if (isset($headers['x-liddie-sig']) || isset($headers['x-liddie-timestamp']) || $rawBody !== '') {
            return $this->webhook($transactionId, $rawBody, $headers);
        }
        if (isset($query['invoice_hash'], $query['invoice_id'])) {
            return $this->payerReturn($transactionId, $query);
        }

        return IpnResult::failed(IpnResult::KIND_UNKNOWN, 400, 'Not a Liddie notification; nothing was changed.');
    }

    /** @param array<string, string> $headers */
    private function webhook(int $transactionId, string $rawBody, array $headers): IpnResult
    {
        $orders = $this->gateway->orders();
        $orders->useTransaction($transactionId);
        try {
            $response = $this->gateway->core()->webhookHandler()->handle($rawBody, $headers);
        } finally {
            $orders->useTransaction(null);
        }

        if ($response->result === WebhookResponse::REJECTED) {
            return IpnResult::failed(IpnResult::KIND_WEBHOOK, 401, 'Liddie webhook refused: the signature or the timestamp is not valid. Nothing was changed.');
        }

        // The signature is valid: the body may be read for the transaction record only.
        [, $paymentId, $parentId] = self::describe($rawBody);
        $invoiceId = null;
        foreach ([$paymentId, $parentId] as $id) {
            if ($invoiceId === null && $id !== null) {
                $invoiceId = $orders->invoiceOfPayment($id);
            }
        }
        if ($response->httpStatus >= 500) {
            return IpnResult::failed(IpnResult::KIND_WEBHOOK, 503, 'Liddie webhook: could not be completed now; Liddie will deliver it again.', $invoiceId, $paymentId);
        }
        $detail = match (true) {
            $response->result === WebhookResponse::IGNORED => 'acknowledged. It is not for an invoice of this store, or there was nothing to do.',
            $response->result === WebhookResponse::DUPLICATE => 'acknowledged. It repeats a notification already handled, so nothing was read again or changed.',
            $response->outcome !== null => $this->outcomeNote($response->outcome, $invoiceId),
            default => 'acknowledged.',
        };

        return IpnResult::handled(IpnResult::KIND_WEBHOOK, 'Liddie webhook: ' . $detail, $invoiceId, $paymentId);
    }

    /** What the read-back decided, in the merchant's words, with the invoice total and currency. */
    private function outcomeNote(Outcome $outcome, ?int $invoiceId): string
    {
        $invoice = $invoiceId === null ? null : $this->gateway->billing()->invoice($invoiceId);
        $total = $invoice === null ? '' : sprintf(' for invoice #%d (%s %s)', $invoice->id, $invoice->total, $invoice->currency);

        return match ($outcome) {
            Outcome::Fulfil => sprintf('payment confirmed by Liddie%s after reading it back with your API key. %s', $total, $this->appliedNote($invoiceId)),
            Outcome::Underpaid => sprintf('the Liddie payment%s received less than the invoice total (Underpaid). The invoice stays unpaid and is flagged for review; the payer is not asked to pay the full total again.', $total),
            Outcome::Review => sprintf('the Liddie payment%s was held for review (%s). The invoice stays unpaid; see the Liddie page under Extensions.', $total, Terms::REVIEW_LABEL),
            Outcome::Expired => sprintf('the Liddie payment%s expired without being paid. The invoice stays unpaid.', $total),
            Outcome::Cancelled => sprintf('the Liddie payment%s was cancelled. The invoice stays unpaid.', $total),
            Outcome::Pending => sprintf('the Liddie payment%s is not complete yet. Nothing was changed.', $total),
        };
    }

    /** Whether the confirmed payment was applied to the invoice, as the adapter recorded it. */
    private function appliedNote(?int $invoiceId): string
    {
        $row = $invoiceId === null ? null : $this->gateway->orders()->row($invoiceId);

        return match (true) {
            $row === null => 'It is not attached to an invoice of this store.',
            ($row['state'] ?? null) === InvoiceOrderStore::STATE_PAID && ($row['fulfilment'] ?? null) === InvoiceOrderStore::FULFILMENT_DONE => 'The invoice is marked as paid.',
            ($row['state'] ?? null) === InvoiceOrderStore::STATE_PAID => 'The invoice is being marked as paid; the scheduled check finishes it if this request could not.',
            default => 'It was not credited to the client: see the Liddie page under Extensions.',
        };
    }

    /** @param array<array-key, mixed> $query */
    private function payerReturn(int $transactionId, array $query): IpnResult
    {
        $invoiceRaw = $query['invoice_id'];
        $hash = $query['invoice_hash'];
        if (!\is_string($invoiceRaw) || preg_match('/^[1-9][0-9]{0,17}$/D', $invoiceRaw) !== 1 || !\is_string($hash) || $hash === '') {
            return IpnResult::failed(IpnResult::KIND_RETURN, 400, 'Return from the Liddie checkout refused: malformed invoice reference.');
        }
        $invoiceId = (int) $invoiceRaw;
        $invoice = $this->gateway->billing()->invoice($invoiceId);
        if ($invoice === null || !hash_equals($invoice->hash, $hash)) {
            return IpnResult::failed(IpnResult::KIND_RETURN, 403, 'Return from the Liddie checkout refused: the invoice reference does not match.');
        }

        $orders = $this->gateway->orders();
        $before = $orders->find((string) $invoiceId);
        if ($before === null || $before->paymentIds === []) {
            return IpnResult::handled(IpnResult::KIND_RETURN, 'Payer returned from the Liddie checkout; this invoice has no Liddie payment, so nothing was read back.', $invoiceId, null);
        }
        if (!$orders->claimReturnCheck($invoiceId, self::RETURN_COOLDOWN_SECONDS)) {
            return IpnResult::handled(
                IpnResult::KIND_RETURN,
                sprintf('Payer returned from the Liddie checkout; the payment was read back less than %d seconds ago, so it was not read again (the webhook and the scheduled check continue).', self::RETURN_COOLDOWN_SECONDS),
                $invoiceId,
                $before->latestPaymentId(),
            );
        }

        $orders->useTransaction($transactionId);
        try {
            $view = $this->gateway->core()->returnHandler()->view((string) $invoiceId);
        } finally {
            $orders->useTransaction(null);
        }
        // The payment page reads nothing within the cooldown this read claimed: it keeps this outcome.
        (new ReturnReadOutcome($this->gateway->events(), $this->gateway->logger()))->remember($invoiceId, $view->readFailed);
        $status = $view->status;
        $order = $orders->find((string) $invoiceId);

        return IpnResult::handled(
            IpnResult::KIND_RETURN,
            'Payer returned from the Liddie checkout; payment read back from Liddie, status: ' . $status->value . '.',
            $invoiceId,
            $order?->latestPaymentId(),
        );
    }

    /**
     * Lower-cased request headers from the $_SERVER copy FOSSBilling stored.
     *
     * @return array<string, string>
     */
    public static function headers(mixed $server): array
    {
        if (!\is_array($server)) {
            return [];
        }
        $headers = [];
        foreach ($server as $name => $value) {
            if (!\is_string($name) || !\is_string($value)) {
                continue;
            }
            if (str_starts_with($name, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = $value;
            } elseif ($name === 'CONTENT_TYPE') {
                $headers['content-type'] = $value;
            }
        }

        return $headers;
    }

    /**
     * Event and payment ids of a body whose signature was already verified.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private static function describe(string $rawBody): array
    {
        try {
            $payload = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [null, null, null];
        }
        if (!\is_array($payload)) {
            return [null, null, null];
        }
        $event = \is_string($payload['event'] ?? null) && preg_match('/^[a-z_.]{3,64}$/D', $payload['event']) === 1 ? $payload['event'] : null;

        return [$event, self::paymentId($payload['paymentId'] ?? null), self::paymentId($payload['parentPaymentId'] ?? null)];
    }

    private static function paymentId(mixed $value): ?string
    {
        return \is_string($value) && preg_match('/^[0-9a-fA-F]{24}$/D', $value) === 1 ? $value : null;
    }
}
