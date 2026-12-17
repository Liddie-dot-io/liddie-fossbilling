<?php

declare(strict_types=1);

namespace LiddieFOSSBilling\Admin;

use LiddieFOSSBilling\Db\Database;
use LiddieFOSSBilling\Db\Row;
use LiddieFOSSBilling\Db\Schema;
use LiddieFOSSBilling\Vendor\Liddie\LiddieException;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieFOSSBilling\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;

/**
 * Store-level problems the merchant must fix, kept in liddie_meta and shown on the Liddie
 * admin page and in the "Test connection" answer until a payment proves them fixed.
 *
 * - currency:<FIAT>: Liddie refused to create a payment because <FIAT> (the invoice
 *   currency) is not the account's display currency (409 DISPLAY_CURRENCY_CHANGED). The
 *   display currency in effect is recorded when Liddie named it. Cleared by the next
 *   payment created for an invoice in <FIAT>.
 * - configuration: Liddie refused the key (revoked, wrong environment, missing permission).
 *   Cleared by the next payment created.
 *
 * Also kept: the account's display currency once Liddie proved it (a payment created for an
 * invoice in that currency, or the currency Liddie named in a 409), so the admin page quotes
 * minimums only in the currency Liddie applies to this merchant.
 *
 * A refusal of the payer's checkout is otherwise only a log line, and an invoice that never
 * got a payment has no liddie_invoice row: without this record the merchant sees nothing.
 */
final class StoreAlerts
{
    public const KIND_CURRENCY = 'currency';
    public const KIND_CONFIGURATION = 'configuration';

    private const PREFIX = 'alert:';
    private const DISPLAY = 'display_currency';
    private const FIAT = '/^[A-Z]{3}$/D';

    public function __construct(private readonly Database $db, private readonly Clock $clock)
    {
        Schema::ensure($db);
    }

    /** Record what a refused payment creation says about the store's setup, if anything. */
    public function recordCreationFailure(PaymentCreationFailed $failure, int $invoiceId, string $invoiceCurrency): void
    {
        if ($failure->reason !== PaymentCreationFailed::CONFIGURATION) {
            return;
        }
        $api = $failure->getPrevious();
        $code = $api instanceof ApiFailure ? $api->errorCode : null;
        $at = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $currency = strtoupper($invoiceCurrency);
        if ($code === 'DISPLAY_CURRENCY_CHANGED' && preg_match(self::FIAT, $currency) === 1) {
            $this->put(self::PREFIX . self::KIND_CURRENCY . ':' . $currency, [
                'invoiceId' => $invoiceId,
                'invoiceCurrency' => $currency,
                'displayCurrency' => self::displayCurrencyOf($api),
                'at' => $at,
            ]);
            $named = self::displayCurrencyOf($api);
            if ($named !== null) {
                $this->rememberDisplayCurrency($named);
            }

            return;
        }
        $this->put(self::PREFIX . self::KIND_CONFIGURATION, [
            'invoiceId' => $invoiceId,
            'kind' => $api instanceof ApiFailure ? $api->kind->value : 'unknown',
            'at' => $at,
        ]);
    }

    /** A payment was created for an invoice in this currency: the setup works for it now. */
    public function recordCreated(string $invoiceCurrency): void
    {
        $this->db->execute('DELETE FROM liddie_meta WHERE name IN (?, ?)', [
            self::PREFIX . self::KIND_CURRENCY . ':' . strtoupper($invoiceCurrency),
            self::PREFIX . self::KIND_CONFIGURATION,
        ]);
        // Liddie only creates payments in the account's display currency.
        $this->rememberDisplayCurrency(strtoupper($invoiceCurrency));
    }

    /**
     * The account's display currency as Liddie last proved it (a created payment or a 409
     * naming it); null until then. Never guessed from the store's own currencies.
     */
    public function displayCurrency(): ?string
    {
        $row = $this->db->fetchRow('SELECT value FROM liddie_meta WHERE name = ?', [self::DISPLAY]);

        return self::fiat($row['value'] ?? null);
    }

    private function rememberDisplayCurrency(string $currency): void
    {
        if (preg_match(self::FIAT, $currency) !== 1) {
            return;
        }
        if ($this->db->execute('UPDATE liddie_meta SET value = ? WHERE name = ?', [$currency, self::DISPLAY]) === 0) {
            $this->db->execute($this->db->insertIgnore() . ' INTO liddie_meta (name, value) VALUES (?, ?)', [self::DISPLAY, $currency]);
        }
    }

    /**
     * The display currency Liddie named when it last refused an invoice in $invoiceCurrency,
     * if that refusal is at most $maxAgeSeconds old and named another currency. The checkout
     * then refuses that invoice currency locally instead of asking Liddie again; once the
     * record is older, the next checkout asks Liddie again (the merchant may have fixed it).
     */
    public function displayCurrencyRefusing(string $invoiceCurrency, int $maxAgeSeconds): ?string
    {
        $currency = strtoupper($invoiceCurrency);
        foreach ($this->all() as $alert) {
            if ($alert['kind'] !== self::KIND_CURRENCY || $alert['invoiceCurrency'] !== $currency || $alert['displayCurrency'] === null || $alert['displayCurrency'] === $currency) {
                continue;
            }
            $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $alert['at'], new \DateTimeZone('UTC'));
            if ($at === false) {
                continue;
            }
            $age = $this->clock->now()->getTimestamp() - $at->getTimestamp();
            if ($age >= 0 && $age <= $maxAgeSeconds) {
                return $alert['displayCurrency'];
            }
        }

        return null;
    }

    /**
     * @return list<array{kind: string, invoiceId: int, invoiceCurrency: ?string, displayCurrency: ?string, failure: ?string, at: string}>
     */
    public function all(): array
    {
        $rows = $this->db->fetchAll('SELECT name, value FROM liddie_meta WHERE name LIKE ? ORDER BY name ASC LIMIT 20', [self::PREFIX . '%']);
        $alerts = [];
        foreach ($rows as $row) {
            $name = Row::str($row['name']);
            try {
                $value = json_decode(Row::str($row['value']), true, 4, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }
            if (!\is_array($value)) {
                continue;
            }
            $kind = str_starts_with($name, self::PREFIX . self::KIND_CURRENCY . ':') ? self::KIND_CURRENCY : ($name === self::PREFIX . self::KIND_CONFIGURATION ? self::KIND_CONFIGURATION : null);
            if ($kind === null) {
                continue;
            }
            $alerts[] = [
                'kind' => $kind,
                'invoiceId' => Row::int($value['invoiceId'] ?? null),
                'invoiceCurrency' => self::fiat($value['invoiceCurrency'] ?? null),
                'displayCurrency' => self::fiat($value['displayCurrency'] ?? null),
                'failure' => \is_string($value['kind'] ?? null) && preg_match('/^[a-z_]{1,32}$/D', $value['kind']) === 1 ? $value['kind'] : null,
                'at' => \is_string($value['at'] ?? null) ? substr($value['at'], 0, 19) : '',
            ];
        }

        return $alerts;
    }

    /** @param array<string, mixed> $value */
    private function put(string $name, array $value): void
    {
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if ($this->db->execute('UPDATE liddie_meta SET value = ? WHERE name = ?', [$json, $name]) === 0) {
            $this->db->execute($this->db->insertIgnore() . ' INTO liddie_meta (name, value) VALUES (?, ?)', [$name, $json]);
        }
    }

    /** The display currency Liddie named in its 409 answer, when it is a plain fiat code. */
    private static function displayCurrencyOf(?\Throwable $api): ?string
    {
        $sdk = $api?->getPrevious();
        if (!$sdk instanceof LiddieException || !\is_array($sdk->body)) {
            return null;
        }
        $error = $sdk->body['error'] ?? null;

        return \is_array($error) ? self::fiat($error['currency'] ?? null) : null;
    }

    private static function fiat(mixed $value): ?string
    {
        return \is_string($value) && preg_match(self::FIAT, $value) === 1 ? $value : null;
    }
}
