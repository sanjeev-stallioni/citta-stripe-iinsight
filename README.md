# CITTA Stripe to iinsight Bridge

A lightweight, single-file WordPress plugin that receives **Stripe payment
webhooks**, verifies them, logs each event, and emails the CITTA team. It also
contains a clearly-marked placeholder for **Phase 2** — automatic client "case"
creation in [iinsight](https://api-aus.iinsightonline.com/home).

Built for CITTA, a trauma-informed NDIS recovery service. The code favours
calm, predictable, auditable behaviour over cleverness.

---

## What it does (Phase 1 — live)

1. Receives Stripe webhooks at a dedicated REST endpoint.
2. **Verifies the Stripe signature** (HMAC-SHA256) before trusting any data.
3. Processes only `checkout.session.completed` (paid) events; safely ignores
   the rest. This event carries the Payment Link's `program` metadata plus the
   customer details, so program detection works without code changes.
4. Extracts customer name, email, phone, amount, currency and program.
5. **Logs** each event to a custom database table (with idempotency so Stripe's
   duplicate deliveries never double-process).
6. **Emails** an admin notification to the configured address.
7. Fires a `citta_stripe_payment_processed` action and leaves a labelled TODO
   for the iinsight API call.

## What it will do (Phase 2 — placeholder only)

Create the client case in iinsight automatically once the Business Division,
Service Contract, Finance Template IDs, default assignee/team, and service-
account credentials are confirmed. See the `PHASE 2` block in
`citta-stripe-iinsight.php`.

---

## Installation

1. Copy the `citta-stripe-iinsight/` folder into `wp-content/plugins/`.
2. In **WordPress admin → Plugins**, activate **CITTA Stripe to iinsight
   Bridge**. Activation creates the `{prefix}citta_stripe_events` table.
3. Go to **Settings → CITTA Stripe**.
4. Copy the **webhook endpoint URL** shown at the top of the page, e.g.
   `https://your-site.com/wp-json/citta/v1/stripe-webhook`.

## Connecting Stripe

1. In the [Stripe Dashboard](https://dashboard.stripe.com/webhooks), add a new
   webhook endpoint and paste the URL above.
2. Subscribe it to the **`checkout.session.completed`** event.
3. Copy the endpoint's **Signing secret** (starts with `whsec_`).
4. Paste it into **Settings → CITTA Stripe → Stripe Signing Secret** and save.

> The stored secret is never displayed back or written to any log. Leave the
> field blank when saving to keep the existing secret.

## Program metadata

So the plugin can label payments, each Stripe Payment Link must set a
**Metadata** key named **`program`** (in the Payment Link's metadata section in
the dashboard) with one of:

| `program` value      | Displayed as               | Price (AUD) |
| -------------------- | -------------------------- | ----------- |
| `foundation`         | Citta Foundation Program   | $2,327.88   |
| `integration_circle` | Citta Integration Circle   | $1,581.28   |

This works because the plugin listens to `checkout.session.completed`, and
Stripe copies the Payment Link's metadata onto the Checkout Session. (Note: this
metadata does **not** appear on the PaymentIntent, which is why the plugin does
not use the `payment_intent.succeeded` event.) Because the program is read from
metadata, you can change a program's **price** in Stripe at any time without
breaking program detection. Unknown or missing values are still logged; they
simply show the raw key.

---

## Settings reference

| Setting                    | Default                     | Notes                                                        |
| -------------------------- | --------------------------- | ------------------------------------------------------------ |
| Stripe Signing Secret      | _(empty)_                   | `whsec_...`; required for webhooks to be accepted.           |
| Notification Email         | _(set in settings)_         | Where payment notifications are sent.                        |
| Logging                    | On                          | Records events; also powers idempotency.                     |
| Admin Emails               | On                          | Sends the notification email per payment.                    |
| Email Subject              | _(built-in default)_        | Editable subject line; supports merge tags. Blank = default. |
| Email Body                 | _(built-in default)_        | Editable HTML body; supports merge tags. Blank = default.    |
| Delete Data on Uninstall   | Off                         | When off, history & settings survive plugin deletion.        |

### Editing the notification email

The recipient, **subject**, and **HTML body** are all editable under
**Settings → CITTA Stripe** — nothing about the email is hardcoded. Use these
merge tags in the subject or body and they're replaced per payment:

| Tag | Replaced with |
| --- | --- |
| `{program}` | Program name (e.g. Citta Foundation Program) |
| `{amount}` | Amount with currency (e.g. AUD $2,327.88) |
| `{name}` | Customer full name |
| `{first_name}` / `{last_name}` | Customer first / last name |
| `{email}` | Customer email |
| `{phone}` | Customer phone |
| `{currency}` | Currency code (e.g. AUD) |
| `{payment_intent}` | Stripe payment intent ID |
| `{timestamp}` | Date/time the payment was received |

Leave either field blank and save to restore the built-in default. Customer
values are HTML-escaped when merged, so they can't break the layout; the body
is sanitised with `wp_kses_post()` on save (scripts/iframes stripped, email-safe
table/inline-style markup kept).

## Event log

**Settings → CITTA Stripe Log** lists the 50 most recent events (newest first):
date, payment intent, customer, email, program, amount and iinsight status.
Each row has a **View raw payload** section for debugging.

---

## Lifecycle behaviour

- **Activation** — creates the table (via `dbDelta`) and seeds default options.
- **Deactivation** — does **not** drop the table or delete settings; logs and
  config are preserved.
- **Uninstall (delete)** — drops the table and removes options **only if**
  "Delete Data on Uninstall" was enabled. Otherwise nothing is destroyed.

## Security notes

- Webhook signature is verified **before** any other processing.
- Signatures compared with `hash_equals()` (constant-time); timestamps outside
  a 5-minute window are rejected as possible replays.
- All DB writes use `$wpdb` prepared statements / format arrays.
- All admin output is escaped; the settings form uses the WordPress Settings
  API nonce.
- The signing secret and full card data are never logged.

## HTTP responses returned to Stripe

| Code | Meaning                                                            |
| ---- | ----------------------------------------------------------------- |
| 200  | Handled, ignored, or duplicate — Stripe stops retrying.           |
| 400  | Malformed request (empty body / invalid JSON).                    |
| 401  | Missing or invalid signature.                                     |
| 500  | Not configured or unexpected server error — Stripe will retry.    |

## Requirements

- WordPress 5.8+
- PHP 7.4+

## Extending (Phase 2 hook)

```php
add_action( 'citta_stripe_payment_processed', function ( $data ) {
    // $data contains sanitised payment + customer fields.
    // Implement the iinsight case-creation call here.
} );
```

---

_Version 1.0.0 — Phase 1 (webhook, logging, email) complete; Phase 2 (iinsight
case creation) stubbed and clearly marked in the code._
