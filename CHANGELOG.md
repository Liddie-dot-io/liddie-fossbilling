# Changelog

All notable changes to Liddie for FOSSBilling are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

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
