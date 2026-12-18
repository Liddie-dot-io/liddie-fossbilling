# Extension directory listing (draft)

Draft entry for the FOSSBilling extension directory (extensions.fossbilling.org). The
directory lists an extension from metadata reviewed by the FOSSBilling team; confirm the
current submission format with their contribution guide before submitting. Nothing has
been submitted.

## Metadata

| Field | Value |
|-------|-------|
| ID | `liddie` |
| Type | Payment gateway (adapter `Liddie`) with a companion module (`mod`, id `liddie`) |
| Name | Liddie |
| Author | Liddie (https://liddie.io) |
| License | Apache-2.0 |
| Latest version | 0.2.1 |
| Compatibility | FOSSBilling 0.8 (tested on 0.8.9), PHP 8.2 or later |
| Download | GitHub release asset `liddie-fossbilling-0.2.1.zip` (to be published) |
| Source | GitHub repository `liddie-fossbilling` under the Liddie organization (to be published) |
| Documentation | README of the repository; https://docs.liddie.io |
| Icon | `src/modules/Liddie/icon.svg` |
| Tags | payments, cryptocurrency, bitcoin, stablecoins, invoices |

## Short description

Accept crypto payments for FOSSBilling invoices with Liddie.

## Description

Liddie for FOSSBilling adds a crypto payment option to your invoices. The client
picks a coin (Bitcoin, Litecoin, Ethereum, USDT and USDC on several networks, and
more), pays on the secure Liddie checkout page, and the invoice is marked as paid as soon
as Liddie confirms the payment.

- Invoices are marked as paid only after the payment is read back from Liddie and matches
  the invoice: webhooks are verified (HMAC-SHA256, constant time, timestamp window) and
  treated as notifications, never as proof.
- Every invoice is paid exactly once, even with replayed or concurrent notifications; the
  payment is recorded as a FOSSBilling transaction and client credit, like the bundled
  gateways.
- A lost notification is recovered by the return from the checkout and by a payment check
  on every cron run.
- Underpaid payments (also one that expired after part of the amount was received) and repeat
  deposits are held for review in Extensions > Liddie; the client is never asked to pay the
  full total again.
- Clear messages for the client, including the minimum payment amount of each currency.
- Sandbox mode with separate keys, connection test, and a `liddie:reconcile` console
  command.

Requires a Liddie account and invoices in USD or EUR.

## Screenshots to attach

1. Invoice payment page: currency picker.
2. Invoice payment page: an amount below the minimum of the selected currency.
3. Extensions > Liddie: connection status, payment list and review notes.
4. Gateway settings (keys masked).
