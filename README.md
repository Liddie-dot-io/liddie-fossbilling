<p align="center">
  <img src="https://raw.githubusercontent.com/Liddie-dot-io/liddie-fossbilling/main/assets/social-preview.png" alt="Liddie x FOSSBilling: accept crypto payments for your FOSSBilling invoices" width="640">
</p>

# Liddie for FOSSBilling

Accept crypto payments for FOSSBilling invoices with [Liddie](https://liddie.io).
The payer picks a coin on the invoice payment page, pays on the secure Liddie checkout
page, and the invoice is marked as paid only after the payment is read back from Liddie
and verified.

The extension has two parts:

| Part | Path in FOSSBilling | What it does |
|------|---------------------|--------------|
| Payment gateway | `library/Payment/Adapter/Liddie/` | The payment option on invoices, the webhook endpoint (FOSSBilling `ipn.php`) and the return from the Liddie checkout. |
| Module | `modules/Liddie/` | Extensions > Liddie: connection test, "Check payments now", the list of Liddie payments (those under review first), the payment check on every cron run and the `liddie:reconcile` console command. |

Both share the Liddie plugin core (bundled and scoped under `liddie-core/`, no Composer
dependencies at runtime).

## Requirements

- FOSSBilling 0.8 (tested on 0.8.9) with PHP 8.2 or later (tested on PHP 8.2 and 8.5).
- PHP extensions `curl`, `json` and `pdo_mysql` (already required by FOSSBilling).
- The FOSSBilling cron job running (`*/5 * * * * php /path/to/fossbilling/cron.php`).
- Invoices in **USD or EUR**, matching the display currency of your Liddie account.
- A Liddie account: an API key with permission to create and read payments, and a webhook.
- FOSSBilling served over public HTTPS for webhooks and for the return to your site.
  Without HTTPS, payments are still applied by the payment check on every cron run.

## Install

1. Download `liddie-fossbilling-<version>.zip` from the releases page.
2. Unzip it into the FOSSBilling root, so that `library/Payment/Adapter/Liddie/` and
   `modules/Liddie/` land next to the existing folders. This README, the changelog and the
   license are inside `library/Payment/Adapter/Liddie/`; the zip adds no other top-level
   folder to your FOSSBilling root.
3. In the admin area, open **Extensions**, find **Liddie** and click **Activate**. This
   creates the `liddie_*` tables.
4. Open **System > Payment gateways > New payment gateway** and install **Liddie**.

To build the zip from a checkout: `php bin/build-package.php` (output in `dist/`).

## Upgrade

Your gateway settings, keys and the `liddie_*` tables live in the database and are kept.

1. Download the new `liddie-fossbilling-<version>.zip`.
2. Back up the current `library/Payment/Adapter/Liddie/` and `modules/Liddie/` folders and
   the database, as for any FOSSBilling update.
3. Delete those two folders, then unzip the new release into the FOSSBilling root. Deleting
   first removes files the new release no longer ships.
4. Do not deactivate or uninstall the module or remove the payment gateway to upgrade:
   uninstalling deletes the module files, and removing the gateway deletes its settings.
5. Open **Extensions > Liddie** and click **Test connection**. Opening this page records
   the new version, so the **Extensions** list shows it. The next cron run records it as
   well. New `liddie_*` columns are added on the first request.
6. Pay a small sandbox invoice if you use test mode (see "Verify the installation").

FOSSBilling records a module's version only when the module is activated. Releases before
0.2.0 do not record it, so after an upgrade from them the list shows the new version
from the first cron run or Liddie page visit on 0.2.0.

## Configure

1. In the Liddie dashboard, create an API key (Developers, API keys). Use a `lid_test_`
   key for the sandbox and a `lid_live_` key for real payments.
2. In FOSSBilling, open the Liddie gateway (**System > Payment gateways**) and copy the
   **IPN Callback URL** shown at the bottom (`https://your-site/ipn.php?gateway_id=N`).
3. In the Liddie dashboard, create a webhook that points to that URL and copy its signing
   secret (shown once).
4. Back in the gateway settings:
   - paste the API key and the webhook signing secret into the fields of the mode you use
     (sandbox fields while **Enable Test Mode** is on, live fields when it is off);
   - choose the **Accepted coins** (none lets the payer choose on the
     Liddie checkout page); every coin has a minimum payment amount;
   - optionally set the **Payment lifetime (minutes)**, 1 to 2880 (empty for the Liddie
     default; a lifetime saved in seconds by an earlier release is moved to minutes);
   - keep the **Title** the payer sees: the module sets it to "Pay with crypto" (the one
     title of every Liddie plugin) the first time it sees the gateway still named
     "Liddie"; the payment page names Liddie and shows the coin logos;
   - set **Accepted Currencies** to the currency of your Liddie account (USD or EUR);
   - enable the gateway and **Allow One Time Payments**.
5. Open **Extensions > Liddie** and click **Test connection**.

Saved keys and secrets are never shown again: the fields stay empty, and leaving them empty
keeps the saved value.

## How a payment is verified

- The webhook is a notification, never proof. Its HMAC-SHA256 signature over the raw body
  is checked in constant time with a 300-second window; then the payment is read back from
  Liddie with your API key and must match the invoice (store, invoice reference, amount,
  fiat currency, payment id) before anything changes.
- The move to paid is one conditional database update, so replayed or concurrent
  deliveries pay an invoice exactly once. The payment is then applied the way FOSSBilling's
  own gateways do it: a processed transaction, a credit to the client, and the invoice paid
  from that credit. A failure in that step is finished by the next delivery or cron run,
  never applied twice.
- An underpaid payment, a repeat deposit or anything that does not match is held for
  review (Extensions > Liddie) and never marks the invoice as paid.
- A payment that expired, was cancelled or failed after part of the amount was received is
  never a clean expiry: the invoice is held as **Underpaid** with a note listing Requested,
  Received and Remaining, and the payment page offers no new payment for the full total. It
  shows "Underpaid", "Your payment was received but it is less than the invoice total.
  Support will contact you." and the amount received. Any read that once showed money is
  remembered, so a later read that lost the amount cannot undo it. You refund the payer or
  ask for the remaining amount (for example on a new invoice); an invoice held for review is
  never offered a Liddie payment again.
- The return from the Liddie checkout and the payment check on every cron run use the
  same read-back, so a lost webhook still settles the invoice. The return reads the
  payment back at most once every 15 seconds per invoice, so a reloaded or shared return
  link cannot use up your account's API rate limit, and the page states the payment from
  that one read.
- The payer comes back to the invoice payment page (`invoice/banklink/...?liddie_return=1`),
  not to the bare invoice, and reads the state of the payment there: paid, being confirmed,
  partially paid (with the amount received, the amount remaining and **Continue to
  payment**), expired or cancelled with nothing received (with the coins to pay again), or
  underpaid (with the amount received and the amount remaining). A partially paid payment is
  one block: the sentence, Received, Remaining and **Continue to payment**. Nothing is started
  by the return itself. When Liddie cannot be read at that moment (or answers that it does
  not know the payment), the page shows the last stored state of the payment (Partially
  paid, Underpaid, Under review, Expired or Cancelled, never "being confirmed" for a payment
  that ended) with "We could not check your payment just now. This is its last confirmed
  status." and, for Partially paid and Underpaid, the last confirmed Received and Remaining;
  it then offers no payment step at all, and its sentence ends "Please check again in a
  moment." instead of promising one. A reload within the 15 seconds after that failed read
  reads nothing and shows the same view (the extension remembers the failed read until a
  read succeeds). The plain invoice link shows the same view when the invoice's latest
  payment cannot be read, instead of coins that could not be paid. The extension keeps those last confirmed
  figures per invoice (`liddie_invoice.liddie_snapshot`, display only: nothing that decides
  money reads them). The return does not go through FOSSBilling's `ipn.php`, so it adds no
  transaction to the invoice. Payments started before 0.2.1 keep the return address they
  were created with (`ipn.php`): FOSSBilling records each of those returns as a
  transaction without an amount, and the extension then sends the payer to the same
  payment page (instead of the bare invoice FOSSBilling would show), which states the
  payment.
- Every sentence the payer reads is the invoice wording of the Liddie plugin core: "invoice"
  and "support", never "order" or "the store". While **Enable Test Mode** is on, the payment
  page also says "Test mode: no real money is moved."
- A settled payment for an invoice that FOSSBilling no longer considers unpaid (cancelled,
  refunded, or paid by credits or by an administrator) is never credited to the client: it
  is listed as "Under review" with a note, and you refund the payer or apply it by hand.
  The same happens when the invoice total or currency changed between the moment the
  payment was verified and the moment it was applied.
- Switching to another coin on the payment page while an unpaid payment is open asks
  the payer to confirm first, and warns not to switch if they already sent the payment.
  Only that confirmation cancels the open payment.

### PHP-FPM and other FastCGI servers

Under PHP-FPM (nginx, most shared hosts), FOSSBilling's `ipn.php` answers a JSON webhook
with HTTP 200 **before** the gateway processes it (`fastcgi_finish_request`). Liddie then
never sees the 401 or 503 answers of the extension, so a webhook that could not be
completed (for example a temporary error while reading the payment back) is not delivered
again. Nothing is lost: the payment check on every cron run reads back the open payments
and applies them (a batch per run: half for the newest invoices not checked yet, so a new
invoice is read on the next run, the rest for those checked longest ago). On these servers the FOSSBilling cron job is therefore
required, and **Extensions > Liddie** shows a reminder. With Apache `mod_php` the answers
reach Liddie and it retries as usual.

### Web server access

Only the images of `library/Payment/Adapter/Liddie/` (the gateway logo and the coin icons)
need to be reachable over HTTP. The extension ships a `.htaccess` there that refuses
everything else, including the bundled core manifest (`liddie-core/manifest.json`), on
Apache. nginx ignores `.htaccess`; add this to the FOSSBilling `server` block:

```nginx
location ^~ /library/Payment/Adapter/Liddie/ {
    location ~* \.svg$ { try_files $uri =404; }
    return 404;
}
```

Check it: `curl -I https://your-site/library/Payment/Adapter/Liddie/liddie-core/manifest.json`
must not answer 200.

## Verify the installation

1. Test mode on, sandbox key and secret saved, **Test connection** says "Connected" with
   no warnings.
2. Create an invoice in your Liddie display currency (USD or EUR) of at least 25.00 and open
   its payment page as the client; it says "Test mode: no real money is moved." under the
   title. Pick a coin and continue to the Liddie checkout.
3. In the Liddie sandbox, simulate the payment; the invoice becomes **Paid** within seconds
   (webhook) or at the next cron run (payment check).
4. Run the check by hand at any time: `php console.php liddie:reconcile`.

## Troubleshooting

| Symptom | Cause and fix |
|---------|---------------|
| A coin is disabled with "Minimum 4.60 EUR", or the payer sees "This amount is below the minimum for the selected payment method (minimum 4.60 EUR)." | Every coin has a minimum payment amount. The payment page reads the published minimums in the invoice currency before the payer clicks (`GET /api/v1/min-orders?fiat=EUR`, kept warm by the scheduled check), disables the coins the invoice cannot reach and shows the exact minimum Liddie states in the invoice currency under each one. When Liddie states no minimum in the invoice currency, a coin is disabled only when the invoice is clearly below it, and it shows Liddie's own USD minimum instead ("Minimum 25.00 USD"), never a figure converted at a guessed rate. When Liddie refused a total as below the minimum without a usable figure, that coin stays disabled for that total for 30 minutes. A published list that shows a lower minimum lifts both at once. The payer can pick another coin, or the invoice total must be higher. **Extensions > Liddie** lists the minimum of each offered coin in your Liddie display currency, once a payment has confirmed that currency. |
| The payer sees "This amount is below the minimum to pay with crypto (minimum 4.60 EUR)." (every coin disabled, or no coin offered at checkout) | The invoice total is below the minimum of every offered coin (or, with no coin offered, of every coin), so no payment is started. The figure is the lowest minimum known in the invoice currency (the published list, or the figure Liddie stated in a refusal); while none is known yet in that currency, the sentence quotes Liddie's own lowest USD minimum ("(minimum 5.00 USD)"), never a converted figure, and has no figure only when Liddie gave none. A link that asks for one coin (`?currency=BTC`) gets that coin's sentence and figure ("for the selected payment method (minimum 23.00 EUR)"). Raise the invoice total or offer a coin with a lower minimum. |
| The payer sees "This payment method is not available for invoices in GBP. Please choose another payment method." (with the invoice currency) | The invoice currency is not your Liddie display currency (Liddie takes USD or EUR, and only the display currency of your account). **Extensions > Liddie** shows the refusal; change the display currency in the Liddie dashboard or the **Accepted Currencies** of the gateway. The payment page stops offering the coins for that currency for 15 minutes after a refusal. |
| The payer sees "This payment method is not available right now." | The keys are missing or wrong, or the Liddie module is deactivated. The FOSSBilling log and **Extensions > Liddie** name the problem. |
| The payer sees "This amount may be below the minimum for the selected payment method." | Liddie refused the payment without saying why, and the invoice total is close to the published minimum (converted at an estimated exchange rate). The payer can pick another coin, or the invoice total must be higher. |
| **Test connection** answers "Connected" with warnings | The key works, but the setup makes Liddie refuse some invoices: an accepted currency that is not your Liddie display currency, or a refusal already recorded. Follow the text of each warning. |
| **Test connection**: "The Liddie network edge answered with a security challenge instead of the API." | The Liddie edge challenged the request from your server. The extension never tries to get around it: wait a few minutes and try again. If it persists, contact Liddie support with your server's public IP address. |
| Invoices stay unpaid after a payment | Check that the webhook URL in the Liddie dashboard is the IPN Callback URL of this gateway, that FOSSBilling is reachable over HTTPS, and that the cron job runs (**Extensions > Liddie** shows the last cron run). |
| "Too many requests" on the invoice payment page | FOSSBilling limits payment page loads per IP address (`invoice_payment_ip`, 10 an hour by default). Adjust `rate_limiter.policies` in `config.php` if your clients need more. |
| An invoice is listed as "Under review" | Read its latest note: an underpaid payment, a repeat deposit or a payment that does not match the invoice. Settle it by hand (refund or apply), then click **Mark reviewed**. |
| "Awaiting application" is not 0 | A verified payment could not be applied to its invoice yet (for example a database error). The next cron run retries it; the invoice notes and the FOSSBilling log have the reason. |

## Known limitations

- FOSSBilling's invoice payment page (`modules/Invoice/templates/client/mod_invoice_banklink.html.twig`)
  puts its own card header, "Processing Payment..." with "Thank you for your patience.",
  above the HTML of every gateway, and gives a payment adapter no setting for it: the
  adapter only returns the card body. The Liddie box hides that header on its own card with
  a style rule (`:has()`), so its title "Pay with crypto" heads the page. Browsers without
  `:has()` support (before Chrome 105, Firefox 121, Safari 15.4) still show the header. The
  browser tab title stays "Processing Payment..." (the same template's `meta_title` block,
  which the adapter cannot reach); override that template in your client theme
  (`html_custom/`) to change it.
- FOSSBilling's `ipn.php` records every request it receives as a transaction of the
  invoice before the gateway runs, so each Liddie webhook delivery adds a row with amount
  0.00 and status "Processed" to **Invoices > Transactions**. Only the transaction that
  applies a confirmed payment carries the amount and pays the invoice; the other rows move
  no money. The adapter cannot prevent or remove them without changing FOSSBilling itself.
- In the gateway settings, FOSSBilling writes "Leave blank to keep the saved credential." both
  as the placeholder of a saved key or secret and as the help line below it. The extension
  hides that placeholder for its four key fields, so the sentence shows once (the help line).

## Deactivate or uninstall

- Deactivating the **Liddie** module (Extensions) stops the scheduled payment check and the
  admin page. The gateway then refuses to start new payments, because a payment whose
  webhook is lost would never be applied. Payments already started still settle by webhook.
- Uninstalling the module keeps the `liddie_invoice`, `liddie_payment`, `liddie_note`,
  `liddie_event` and `liddie_meta` tables as the audit trail of past payments. Drop them by
  hand only when you no longer need that record.
- Remove the Liddie payment gateway under **System > Payment gateways** before deleting the
  `library/Payment/Adapter/Liddie/` and `modules/Liddie/` folders.

## Development

```sh
composer install
composer check             # lint + PHPStan + unit tests (run before every release)
composer test              # PHPUnit unit suite: real core and SDK, SQLite, fakes that lie
composer analyse           # PHPStan: level max for the adapter, level 5 for the FOSSBilling glue
composer lint              # php -l and the coding-standard checks (bin/lint.php)
composer test:integration  # the integration script inside the plugin-lab container
```

The bundled core (`src/library/Payment/Adapter/Liddie/liddie-core/`) is generated, never
edited by hand. To update it, run `php bin/build-bundle.php fossbilling --out=<dir>` in a
`liddie-plugin-core` checkout and replace that folder with `<dir>/fossbilling/liddie-core/`.

`tests/Integration/container-integration.php` runs inside a FOSSBilling container against
MariaDB (exactly-once under 6 concurrent workers, idempotent credits); see the file header.

## License

Apache-2.0. The bundled Liddie plugin core and PHP SDK keep their own licenses
(`liddie-core/LICENSE`, `liddie-core/LICENSE-liddie-php`).
