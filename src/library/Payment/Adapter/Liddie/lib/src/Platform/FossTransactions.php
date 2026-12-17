<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Platform;

use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Ipn\IpnResult;

/**
 * Writes the outcome of an IPN request onto its FOSSBilling transaction record (the
 * admin's Transactions list), without overwriting what the payment application recorded.
 */
final class FossTransactions
{
    public function __construct(private readonly Database $db)
    {
    }

    public function record(int $transactionId, IpnResult $result): void
    {
        $this->db->execute(
            'UPDATE `transaction` SET status = CASE WHEN status = ? THEN status ELSE ? END, note = ?, error = ?, error_code = ?, '
            . 'invoice_id = COALESCE(invoice_id, ?), txn_id = COALESCE(txn_id, ?), updated_at = ? WHERE id = ?',
            [
                'processed',
                $result->ok() ? 'processed' : 'error',
                substr($result->note, 0, 1000),
                $result->ok() ? null : substr($result->note, 0, 250),
                $result->ok() ? null : $result->httpStatus,
                $result->invoiceId,
                $result->paymentId,
                date('Y-m-d H:i:s'),
                $transactionId,
            ],
        );
    }
}
