# Changelog

All notable changes to Liddie for FOSSBilling are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Changed

- Bundles Liddie plugin core 91672d7. A below-minimum refusal is remembered with
  `PublishedMinimums::rememberRefusal()`: when Liddie refuses a total as below the minimum
  but states no usable figure in the invoice currency (for example a figure in another
  currency), that coin is disabled for that total for 30 minutes, so the payer is told at
  once instead of after another request. A fresh published list that shows a lower minimum
  overrides both a stated figure and that mark at once, so a payable invoice is offered
  again as soon as Liddie lowers a minimum.
- **Extensions > Liddie** labels a payment that cannot be found "Payment not found" (core
  term) instead of "Unknown".

### Fixed

- The payer's return from the Liddie checkout reads the payment from Liddie once: the page
  reuses the core's read-back to state the payment and, for a partial payment, to show what
  was received and what remains with **Continue to payment** (the link and the invoice
  binding are checked on that read). Before, a partial payment was read three times per
  return. One case still reads twice: a single offered coin and nothing received yet, where
  the payment step checks again that the open payment still matches the invoice.
- The received and remaining amounts of a partial payment are shown only when both are at
  most 12 integer digits and 18 decimals, and the remaining amount comes from the core's
  exact `Decimal::subtract()` (the adapter's own subtraction is removed).

## [0.2.1] - 2026-12-17

### Fixed

- The payer returning from the Liddie checkout (after paying or after leaving it) lands on
  the invoice payment page, which reads the payment back and states it: received and
  remaining with **Continue to payment** for a partial payment, the expired or cancelled
  sentence with the coins to pay again, the confirming, underpaid or under-review sentence
  otherwise. Before, the payer landed on a bare "Unpaid" invoice. The return never starts
  or cancels a payment by itself.
- The return no longer goes through FOSSBilling's `ipn.php`, so it no longer adds a
  transaction without an amount to the invoice on every return. Payments started before
  0.2.1 keep their old return address.
- The plain payment link after an expired or cancelled payment says so above the coin
  picker.
- Coin tiles show the core name only ("USDT (Tron)"), without a second line ("Tether USD",
  "USD Coin").
- The payment method title is "Pay with crypto": the module gives it to a gateway that still
  carries FOSSBilling's install name "Liddie" (once; a title the merchant chose is kept).
  The README no longer suggests "Crypto".
- **Extensions > Liddie** uses one word for a payment held for review, "Under review", and
  no longer shows "Needs review" next to it.
- **Extensions > Liddie** lists the minimum of each offered coin in the Liddie display
  currency of the account, as proven by a created payment, and shows no figure until it is
  known, instead of the published USD figure.
- The header buttons of **Extensions > Liddie** wrap on narrow screens instead of making the
  page scroll sideways.

## [0.2.0] - 2026-12-17

### Changed

- Bundles Liddie plugin core 0.3.0. The method title, coin names ("USDT (Tron)",
  "Litecoin"), minimum lines, status words and payer messages now come from the core term
  table, so the wording is the same as in the other Liddie plugins. The payment page says
  "Pay with crypto" and "Choose a coin".
- Coin icons come from the core (official brand colours; Litecoin is now blue).
- The minimum payments come from the core prefetch, cached in `liddie_meta`: coins the
  invoice cannot reach are disabled before the click and show "Minimum <amount> <currency>".
  The cron run refreshes the cache and removes the cache rows of 0.1.2.

### Fixed

- Every minimum on the payment page is in the invoice currency and comes from one source;
  a EUR invoice no longer shows a USD minimum next to a EUR one.
- A partially paid invoice opened from the plain payment link shows the partial payment and
  the remaining amount, and continues the existing payment instead of offering a new one.
- The payment column of **Extensions > Liddie** names the state of the Liddie payment (paid,
  underpaid, expired, under review for a payment that settled on a closed invoice) instead of
  "Awaiting payment" for settled payments.
- The Extensions list shows the installed version after an upgrade: the module records it on
  the next cron run or visit of **Extensions > Liddie**. The README has upgrade steps.

### Security

- An `.htaccess` in the adapter folder lets Apache serve only its images; the bundled core
  manifest, PHP sources and other files answer 403. The README has the matching nginx rule.

### Known limitations

- The "Processing Payment..." heading above the Liddie box belongs to the FOSSBilling
  invoice template and cannot be changed by the adapter (see the README).

## [0.1.2] - 2026-12-17

### Fixed

- The payment page of a paid invoice says it is paid, instead of offering the coin picker
  and then "This order cannot be paid"; a closed invoice says it can no longer be paid.
- Minimum payments are enforced on the payment page: each currency shows its minimum,
  currencies the invoice cannot reach are disabled, an invoice below every minimum says so
  before any request, and a refusal below the minimum names the figure in the invoice
  currency (a figure from Liddie is used only when it agrees with the published minimum).
- An invoice in a currency Liddie does not take for this account (another fiat, or not the
  display currency) gets a clear message instead of "not available right now".
- A partially paid payment and a new payment that replaced an expired one are explained to
  the payer, and the payment page no longer redirects automatically in those cases.
- Setup problems are never shown to payers: they get a generic text, the problems go to the
  FOSSBilling log (they were never logged before), and an IPN answers 503 so Liddie retries.
- New payments are refused while the Liddie module is deactivated.
- The scheduled check logs and notes why a verified payment could not be applied, refreshes
  the cached minimum payments, and holds a client currency mismatch for review instead of
  retrying it forever. Invoice totals are converted without float rounding.
- Invoice notes say "invoice" and name the currency; the orphan-payment note from the core is
  merged into the adapter's note instead of repeating it.
- The `liddie_meta.value` column is widened to TEXT (cached minimums no longer fail on MySQL).
- Admin page: invoice status and Liddie payment state in separate columns, offered currencies
  by name with their minimum, Tabler alerts, a connection test that does not repeat the page
  warnings, one row of header actions, script strings escaped for JavaScript and a message
  when copying the webhook URL fails.
- The release zip puts the README, changelog and license inside
  `library/Payment/Adapter/Liddie/` instead of a new top-level `liddie-docs/` folder.
- Removed an unused coin logo (`assets/coins/base.svg`).

### Added

- `composer check` (lint, PHPStan for the adapter and the FOSSBilling glue, unit tests),
  `composer lint`, and a `composer test:integration` that runs the integration script in
  the lab container. README sections on minimums, display currency and uninstalling.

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
