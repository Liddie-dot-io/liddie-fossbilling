<?php

declare(strict_types=1);

/**
 * Liddie admin API (session calls are CSRF-checked by FOSSBilling).
 *
 * Copyright 2026 Liddie. SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Liddie\Api;

class Admin extends \FOSSBilling\Api\AbstractApi
{
    /** Overview of the gateway and the recent Liddie payments. */
    public function overview(): array
    {
        $this->checkPermissions('liddie', 'view');

        return $this->getService()->overview();
    }

    /** Calls the Liddie API with the saved key and reports the result in safe words. */
    public function test_connection(): array
    {
        $this->checkPermissions('liddie', 'manage');

        return $this->getService()->testConnection();
    }

    /** Runs the payment check now (the same job the cron runs). */
    public function check_payments(): array
    {
        $this->checkPermissions('liddie', 'manage');

        return $this->getService()->runPaymentCheck();
    }

    /** Clears the "needs review" flag of an invoice after a person looked at it. */
    public function clear_review(array $data): bool
    {
        $this->checkPermissions('liddie', 'manage');
        $id = $data['invoice_id'] ?? null;
        if (!is_numeric($id) || (int) $id < 1) {
            throw new \FOSSBilling\InformationException('Invoice ID is missing', null, 400);
        }

        return $this->getService()->clearReview((int) $id);
    }
}
