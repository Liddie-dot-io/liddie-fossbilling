# Changelog

All notable changes to Liddie for FOSSBilling are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Changed

- The bundled Liddie plugin core is rebuilt from core commit 109a29d (`liddie-core/`):
  a signed `underpaid: false` no longer overrides a large shortfall on the read-back; an
  exact replay of a signed webhook is acknowledged without another read-back; money settled
  on a closed or cancelled invoice raises the review flag; a payment created under an old
  store id flags its invoice for review; a coin switch while money is already arriving keeps
  the payer on the first payment.
- A code-less refusal whose total is only probably under the minimum now tells the payer the
  amount "may be below the minimum", as the core does.
- The payment page shows the coin of the payment the payer is really sent to.
- The scheduled job deletes webhook replay keys older than one day (the webhook timestamp
  window is five minutes); merchant note keys are kept.

## [0.1.1] - 2026-12-17

### Fixed

- A settled payment for an invoice that is cancelled, refunded or already paid in
  FOSSBilling is no longer credited to the client: the move to paid now also requires the
  FOSSBilling invoice to be unpaid, and the invoice is flagged for review with a note.
- The invoice total and currency verified at the move to paid are stored; a credit retried
  after a failure is refused (and flagged for review) if the invoice changed in between.
- A payment refused because the invoice currency is not the Liddie display currency is now
  shown on the Liddie admin page and in **Test connection**, which also warns when the
  gateway accepts more than one currency. Previously the connection test said "Connected".
- On non-USD invoices, the below-minimum message no longer quotes the USD minimum.
- Switching currency on the payment page no longer cancels the open payment on a plain
  page load: the payer confirms first, through a link bound to the invoice and the payment.
- The payer return reads the payment back at most once every 15 seconds per invoice; a
  return for an invoice without a Liddie payment is recorded as such.
- The admin page warns on PHP-FPM servers, where FOSSBilling acknowledges webhooks before
  the gateway runs; the README documents why the cron job is required there.

## [0.1.0] - 2026-12-17

### Added

- Payment gateway `Liddie` for FOSSBilling invoices (USD or EUR): currency picker on the
  invoice payment page, payment on the hosted Liddie checkout, clear payer messages for
  refusals (including the minimum payment amount of the selected currency), with the
  option to pick another currency on the same page.
- Webhook handling through FOSSBilling's `ipn.php`: HMAC-SHA256 over the raw body in
  constant time, 300-second window, read-back of the payment from Liddie before any change,
  exactly-once move to paid with a conditional database update, and payment application
  through a FOSSBilling transaction and client credit like the bundled gateways.
- Return from the Liddie checkout and a payment check on every FOSSBilling cron run that
  use the same read-back path, so a lost webhook still settles the invoice.
- Review list for underpaid payments, repeat deposits and payments that do not match their
  invoice; none of them marks an invoice as paid.
- Module `Liddie` (Extensions > Liddie): connection test, "Check payments now", payment
  list with notes, "Mark reviewed", and the `liddie:reconcile` console command.
- Bundled, scoped Liddie plugin core and PHP SDK (no runtime Composer dependencies).
