# Changelog

All notable changes to Liddie for FOSSBilling are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.2.2] - 2026-12-21

### Fixed

- Core bundle b46ce25 (still 0.3.1). The payment page reads the minimums in the invoice
  currency (`GET /api/v1/min-orders?fiat=EUR`) and uses the exact floor Liddie states there:
  a EUR invoice disables a coin below it and quotes it ("Minimum 23.00 EUR"), at or above it
  the coin is offered, with no USD figure and no exchange-rate band. A refusal is never quoted
  with a figure the refused total meets (a refused 30.00 EUR said "minimum 0.01 USD"). The
  scheduled check warms the list in FOSSBilling's default currency and in the Liddie display
  currency, each once (the plain list when neither is known).
- Core bundle b705eac (still 0.3.1). A EUR invoice with no minimum known in EUR yet (cold
  cache) quotes Liddie's own USD minimum for a disabled coin and in the below-minimum
  sentence ("Minimum 25.00 USD", "(minimum 5.00 USD)", core `MinimumHint::quote()`) instead
  of no figure; never a converted one. The lowest figure for "to pay with crypto" still
  compares figures in the invoice currency only.
- The scheduled payment check no longer starves a new invoice whose webhook was lost behind
  older never-checked invoices (Expired or Underpaid ones settled by webhooks are never marked
  checked): half of each batch goes to the newest never-checked invoices, the rest to the
  least recently checked (`InvoiceOrderStore::findAwaitingPayment()`).
- The live partial-payment figures never go down: a stale read that understated Received
  (and so overstated Remaining) is replaced by the larger last confirmed figure (core
  snapshot, which the return read is merged into, and the partial-payment notes).
- Live Paid, Expired and Cancelled views (and Confirming) carry the status heading above the
  sentence, like Underpaid and the failed-read views. The Liddie admin list shows one badge
  for a held Underpaid invoice ("Underpaid", not also "Under review"; "Mark reviewed" stays).
  The gateway settings say "Leave blank to keep the saved credential." once (the help line;
  the duplicate placeholder is hidden at every width).

- A reload of the return page within the 15-second read-back cooldown after a failed read
  (network failure, or Liddie not knowing the latest payment) no longer shows "You can pay
  the invoice again" with coins whose pick was then refused: it shows the same last
  confirmed view (stored status, notice, last confirmed Received / Remaining, check-again
  sentence, no payment step) until a read succeeds (`ReturnReadOutcome`, key
  `liddie:<invoice>:readfailed` in `liddie_event`; the legacy `ipn.php` return records it
  too). A store that cannot tell offers nothing. The plain invoice link whose latest payment
  cannot be read shows that view instead of a picker that could only be refused.
- Core d46136f + 13a5589 (still 0.3.1): the core itself treats Liddie not knowing the
  invoice's latest payment as a failed read, so the local "Processing with no read of the
  latest payment" workaround in `CheckoutFlow` is removed. After a failed read the sentence
  never promises a step the page does not offer: Expired and Cancelled read "... Please check
  again in a moment." instead of "You can pay the invoice again", and a stored part payment
  stays Partially paid with its last confirmed Received / Remaining and the check-again
  sentence (`CustomerMessages::*_CHECK_AGAIN`). Admin notes print "not confirmed"
  (`Terms::FIGURE_NOT_CONFIRMED`) instead of "?".

- The payment page no longer says "Your payment is being confirmed on the network" when the
  payer comes back and Liddie cannot be read (or answers that it does not know the payment,
  which the core applies as nothing) for an invoice whose payment already ended.
  With core 0.3.1 (`ReturnHandler::view()`), a failed read shows the last STORED state:
  Underpaid, Under review, Expired or Cancelled as stored, with the core notice "We could not
  check your payment just now. This is its last confirmed status." and, for Underpaid, the
  last confirmed Received / Remaining. That view never offers a payment step (no coin
  picker, no Continue to payment, no pay-again link: `ReturnView::mayOfferPayment()`), and
  a stored Underpaid is never replaced by the generic Under review of the hold, also for an
  invoice held before this release (the adapter's own underpaid note decides). The plain
  link of a held invoice whose payment cannot be read shows the same last confirmed figures
  and notice instead of no figures.
- A partially paid payment is one block: the sentence, Received, Remaining, the coin and
  **Continue to payment**, without the second sentence "Your payment for this invoice has
  already started. Continue it on the Liddie checkout page." next to it.
- A below-minimum refusal quotes the figure whenever one is known: when every offered coin
  is below, the lowest minimum of those coins (capped by the core's any-coin figure when a
  coin has none); a link that asks for one coin (`?currency=`) while every coin is below
  gets that coin's sentence and figure instead of the any-coin sentence. The sentence has no
  figure only when none is known in the invoice currency.
- A payment that ended (expired, cancelled or failed) after part of the amount was received
  was applied as a clean expiry: the invoice stayed payable and the payment page offered a
  new payment for the FULL total, so the payer could pay twice. With core ad54105 the invoice
  is held as Underpaid (Under review when the ended payment claims the whole amount), never
  paid, with the admin note "Liddie payment ... status: Underpaid (Expired after part of the
  amount was received). Requested: ... Received: ... Remaining: ...". The payment page never
  offers a coin picker, Continue to payment or a pay-again link once any payment of the
  invoice ended with money received, or while the invoice is held for review, on the return
  and on the plain link alike, from the stored records when Liddie cannot be read: it shows
  the status word "Underpaid", the core sentence "Your payment was received but it is less
  than the invoice total. Support will contact you." and the Received / Remaining figures.
  Zero-trust: money counts as received when the core marker, a partial-payment note or the
  read shows it, so a later read with a stale "0", a missing or a malformed amount never
  clears it; an inflated amount (the whole amount on an ended payment) is Under review with
  no figures; a read naming another payment is never used; when the state of the latest
  payment with money cannot be read, no payment step is offered. A core refusal of a new
  attempt (`ORDER_NOT_PAYABLE`) or an ended attempt the core applied instead of a new one
  (`alreadySettled`) shows the same status view.
- The admin list shows "Underpaid" for an invoice when any of its payments was held
  underpaid, also when a later payment exists, unless the latest payment settled.

### Added

- `InvoiceOrderStore` implements the core port `StoresPaymentSnapshots`: the last confirmed
  state of the invoice's latest Liddie payment (status, Requested, Received, coin) in the new
  column `liddie_invoice.liddie_snapshot` (added to existing installs on first use). Display
  only; nothing that decides money reads it.

### Changed

- Bundles Liddie plugin core 0.3.1 (edb9c60).
- **Extensions > Liddie** shows the environment as "Sandbox (test payments)" / "Production
  (real payments)" and the coin list as "Accepted coins"; the gateway field is "Accepted
  coins" (core `Terms::ENVIRONMENT_SANDBOX`, `ENVIRONMENT_PRODUCTION`, `ACCEPTED_COINS`)
  instead of "Sandbox (test mode)", "Live", "Coins offered" and "Coins offered at checkout".
- The webhook transaction note of a payment held for review reads "was held for review
  (Under review)" (core `Terms::REVIEW_LABEL`) instead of "needs review".
- README, Known limitations: the "0.00 Processed" transaction row FOSSBilling adds for every
  webhook delivery, and the credential hint FOSSBilling shows twice under a saved key.
- Bundles Liddie plugin core ad54105 (after f6cc9f8): `ProcessedEvents::has()` is implemented by
  `EventStore` (a read of `liddie_event` that records nothing and throws when the database
  cannot answer, never "not recorded"). `Terms::NOTE_UNDERPAID` speaks in the Requested /
  Received / Remaining words ("Liddie payment ... status: Underpaid. Requested: ... Received:
  ... Remaining: ... The invoice was not marked as paid: review it, then refund the payer or
  ask for the remaining amount."), never "settled underpaid (received x of y)"; the invoice
  wording of `NOTE_UNDERPAID_ENDED` is mapped as well. The webhook transaction note of an
  underpaid payment reads "received less than the invoice total (Underpaid)" instead of "less
  than the amount due".
- Invoices already sitting on a payment that ended with money are held by the scheduled
  check: it reads every pending or held invoice with a Liddie payment created in the last
  14 days (core lookback). Older ones are not read again; the payment page still refuses a
  new payment for them when a partial-payment note was recorded.
### Changed

- Bundles Liddie plugin core f6cc9f8 (after 1d5d13f). Every below-minimum sentence closes with "Please
  choose another payment method." like the currency and amount refusals.
- The payment lifetime is set in minutes (1 to 2880, empty for the Liddie default), with
  the core label "Payment lifetime (minutes)", help and error (`Terms::PAYMENT_LIFETIME_*`),
  as in every other Liddie plugin. A lifetime saved in seconds is moved once to the minutes
  field (`Admin\LifetimeMinutes`, rounded to the nearest minute, half up) when the module
  page opens, on activation and on the cron; until then the gateway reads it with the same
  rounding. An invalid value is left in place and reported, never moved.
- The two refusals the payer resolves by choosing another payment method, below the minimum
  and a currency Liddie does not take, use the same warning alert (the currency refusal was
  red).
- While the Liddie card is on the page, the client theme's fixed "Top" link is hidden below
  992 px wide (a rule in the card's own style, theme files untouched): at 390 px it covered
  the coin list and the network-fee sentence before the payer scrolled. It replaces the
  empty band the card reserved at its end, which only helped after scrolling to the bottom.
- The partial-payment admin note speaks in the Requested / Received / Remaining words (core
  f6cc9f8 `Terms::NOTE_PARTIALLY_PAID`): "Liddie payment ... status: Partially paid.
  Requested: ... Received: ... Remaining: ... The payer can still send the remaining
  amount." instead of "x of y received so far. Waiting for the rest.".
- On a phone-width screen the four key fields of the gateway settings no longer show
  FOSSBilling's cut placeholder "Leave blank to keep the saved credential."; the same
  sentence stays as the help text under each saved field.
- Bundles Liddie plugin core a8d8601. A partially paid payment shows its figures as a small
  "Received" / "Remaining" list under the notice (core `Terms::RECEIVED` /
  `Terms::REMAINING`), like the other Liddie plugins, instead of "Received: ... Remaining:
  ..." inside the sentence (`Text::partialFigures()`, `CheckoutView::$figures`).
- An invoice in a currency Liddie does not take (or not the account's display currency) now
  reads "This payment method is not available for invoices in GBP. Please choose another
  payment method." (core `CustomerMessages::UNSUPPORTED_CURRENCY_NAMED_INVOICE`, the code
  only when it is three letters); the core sentences without a code end with the same next
  step.
- Bundles Liddie plugin core 5ccd305. A below-minimum refusal is remembered with
  `PublishedMinimums::rememberRefusal()`: a certain refusal from Liddie disables that coin
  for that total for 30 minutes (with the figure Liddie stated in the invoice currency when
  it is usable), so the payer is told at once instead of after another request. It yields
  only to a published list fetched after it that shows a lower minimum or proves the total
  meets it, a later refusal with a lower minimum, or expiry; a lying figure in the refusal
  is never quoted or kept.
- Every payer sentence is the core's invoice wording (`PayerContext::Invoice`): "invoice"
  and "support" instead of "order", "the store" and "add items to your order". The paid
  sentence is "Thank you. Your payment was received and your invoice is paid." Refusals use
  the core sentences: "This invoice cannot be paid. Please contact support." (it was "can no
  longer be paid" or "cannot be found"), "This payment method does not support the currency
  of this invoice." (it named the currency: "Crypto payment is not available for invoices in
  USD."), "This invoice total cannot be paid with this payment method."
- While **Enable Test Mode** is on, the payment page says "Test mode: no real money is moved."
  (core `Terms::TEST_MODE_NOTICE`) under the Liddie title.
- The payment page hides FOSSBilling's generic card header ("Processing Payment...", "Thank
  you for your patience.") on the card that holds the Liddie box, so the box title "Pay with
  crypto" heads the page (README, Known limitations).
- **Extensions > Liddie** labels a payment that cannot be found "Payment not found" (core
  term) instead of "Unknown".

### Fixed

- An invalid lifetime in the stored gateway config no longer stops the gateway with a type
  error: it is listed as a settings problem and payments use the Liddie default.
- A partial payment shown on the payment page (above **Continue to payment**) no longer says
  "Return to the payment page to send the remaining amount": it says "Send the remaining
  amount from the Liddie checkout page." (core `forStatus(..., onPaymentPage: true)`).
- An invoice below the minimum with no coin chosen (every offered coin below, or no coin
  offered at checkout) says "below the minimum to pay with crypto" instead of "for the
  selected payment method".
- The return of a payment started before 0.2.1 (through FOSSBilling's `ipn.php`) no longer
  lands on the bare invoice page ("Payment methods", status Unpaid): once the return is
  handled, the payer is sent to the Liddie payment page of the invoice, which states the
  payment (paid, partially paid with **Continue to payment**, expired or cancelled with the
  coins to pay again). A refused return, a webhook and a transaction reprocessed later are
  not redirected.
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
