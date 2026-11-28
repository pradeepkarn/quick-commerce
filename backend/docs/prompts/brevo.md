# Marketing email with Brevo

Status: **B1 built** (2026-11-15, branch brevo-b1). B2 not started.

## Goal

Send offers, new-product news and cart reminders by email to customers who **asked for them**, using Brevo.
Order emails (confirmation, shipping, refunds, password reset) keep working exactly as now: the site already sends
them through Brevo SMTP. WhatsApp comes later, through Meta directly (separate plan).

## What already exists

- Brevo account on the **Free plan**: khilauna.com authenticated (DKIM + DMARC), sender `Khilauna <noreply@khilauna.com>`
  verified. The site's order emails go through `smtp-relay.brevo.com`.
- **No marketing consent anywhere**: the `users` table has no opt-in field, and no newsletter form exists. So today
  **nobody** may be sent marketing email, and existing customers are **not** added to Brevo.
- Carts are stored in the database (`carts.user_id`, `last_activity_at`), so cart reminders are possible for
  signed-in customers.
- Order events exist: `OrderPlaced`, `SellerOrderShipped`, `SellerOrderDelivered`, `SellerOrderCancelled`.
- Queue: database queue with supervisor on the server.

## Rules

- **Opt-in only** (India's DPDP Act): a separate, **unticked** checkbox, clear words, easy to withdraw. Never tied to
  placing an order. Every change is logged (who, when, where, IP).
- **One-click unsubscribe** in every marketing email, and it reaches the site. Unsubscribing from marketing never stops
  order emails.
- Only opted-in people's data goes to Brevo: name, email, city or state, and order summary numbers. No addresses,
  no phone numbers, no payment details.
- The **API key** goes in the server's `.env` by the owner (`BREVO_API_KEY`). The code never logs it.
- If Brevo is down or the key is missing, the site carries on normally; syncing retries later.
- No "free" promises and no trademarked characters in email content.

## Phase B1: consent and contacts

**Asking**
- **Sign-up** (email, mobile and Google): unticked "Email me offers and new arrivals from Khilauna. Unsubscribe anytime."
  For mobile or Google sign-ups without an email, the box shows once an email is added.
- **Checkout**: the same unticked box, shown only if the customer hasn't answered yet.
- **Account → Settings**: an "Offers by email" on/off switch.
- **Footer "Get offers by email" form** for visitors who aren't signed in: **double opt-in** (they get a confirm link;
  only confirmed emails are added). This stops people being signed up by someone else.

**Storing**
- `users`: `marketing_email` (bool), `marketing_email_at`.
- `newsletter_subscribers` for visitors: email, status (pending / subscribed / unsubscribed), confirm token,
  source, timestamps. When that email later creates an account, it joins the account.
- `marketing_consents` log: email, user_id, action (opt_in / opt_out / confirm), source (signup, checkout, settings,
  footer, brevo_unsubscribe, admin), IP, user agent, time. Never edited.

**Syncing to Brevo** (queued job, retried)
- Opt-in: create or update the contact in the **"Khilauna customers"** or **"Newsletter"** list with attributes
  FIRSTNAME, CITY, STATE, ORDERS_COUNT, TOTAL_SPENT, LAST_ORDER_DATE, FIRST_ORDER_DATE, SIGNUP_SOURCE.
- Order placed, delivered or cancelled: refresh those numbers (opted-in only).
- Opt-out on the site: the contact is unsubscribed in Brevo (blocklisted for marketing).
- Unsubscribe in Brevo: a **Brevo webhook** calls the site (secret URL token) and turns the opt-in off, with a log row.

**Admin → Settings → Email marketing**
- On/off switch (off by default), the two Brevo list IDs, "Test connection", counts (opted in, pending, synced,
  failed) and the last sync errors.
- Customer page in admin shows the consent status and history.
- Privacy policy: a short paragraph on marketing email and Brevo as the email processor.

## Phase B2: events for automatic emails

- Opted-in contacts only. The site sends Brevo events: `order_placed`, `order_delivered`, `cart_abandoned`.
- **Cart reminder**: every 15 minutes, signed-in customers' carts with items, idle 1 to 24 hours, not ordered since,
  and not already reminded for that cart. The event carries up to 3 items (name, picture, price, link) and a link
  back to the cart. At most one reminder per cart, and none if the items are out of stock.
- In Brevo (I set these up after B2, you approve each before it's switched on):
  - **Welcome** email when someone opts in.
  - **Cart reminder** after `cart_abandoned`.
  - **"How was it?"** after `order_delivered`, linking to the review page.
  - Email templates in the brand colours with the logo.

## Limits and costs to decide

- **Free plan: 300 emails a day, shared with order emails.** A campaign that uses them up stops order emails for the
  rest of the day. Until the plan is upgraded, campaigns are sent in batches under 200 a day. Starter is ₹625 a month
  (5,000 emails a month), Standard ₹1,345 a month.
- **Event-triggered automations** (cart reminder, after-delivery email) may need the **Standard** plan in Brevo. I'll
  check in the account before building B2 and tell you first.

## Tests

Consent: unticked by default, saved and logged at each place, double opt-in for the footer form, withdraw from
settings; nobody without consent is ever sent to Brevo (HTTP fake); opt-out and webhook unsubscribe; webhook needs
the secret; Brevo errors don't break sign-up or checkout and are retried; cart reminder picks the right carts only
once; admin settings permission.

## Not in this plan

WhatsApp (separate plan, Meta Cloud API), SMS, moving order emails off Brevo, and importing existing customers
(they never opted in).

## As built (B1, 2026-11-15)

- Code lives in `App\Marketing`: `MarketingConsents` (answers, the consent log, the footer double opt-in, unsubscribe),
  `BrevoClient` (contacts, lists, attributes, account), `Jobs\SyncMarketingContact` (queued, 4 tries, one per email
  at a time) and `Http\NewsletterController` (footer form, confirm link, webhook).
- Tables: `users.marketing_email` and `marketing_email_at`, `newsletter_subscribers`, `marketing_consents`,
  `marketing_contacts` (where each email stands in Brevo), `marketing_settings`.
- Asked at: sign-up (unticked; an unticked box isn't recorded, so checkout asks once), checkout (only customers with an
  email who never answered), the Account → Profile switch, and the footer form (confirm link valid for 7 days).
- A first "no" is logged but nothing is sent anywhere. Changing the account email moves the contact to the new address.
- Order changes (placed, delivered, cancelled) refresh opted-in customers' numbers through
  `App\Listeners\RefreshMarketingContactOnOrderChange`. Test, archived and cancelled orders are not counted.
- Admin → Email marketing (`marketing.view` / `marketing.manage`): counts, Test connection, "Prepare Brevo" (creates the
  STATE, ORDERS_COUNT, TOTAL_SPENT, FIRST_ORDER_DATE, LAST_ORDER_DATE and SIGNUP_SOURCE fields and the lists
  "Khilauna customers" and "Khilauna newsletter"), the on/off switch, "Send waiting contacts now", the webhook address,
  sync errors and the latest consent answers. Switching on sends everyone who agreed while it was off.
- Customer page in admin: "Offers by email" status and the consent history.
- Server `.env`, set by the owner: `BREVO_API_KEY` and `BREVO_WEBHOOK_SECRET` (a long random text).
- Still to do by hand: the privacy policy paragraph (a CMS page, edited in admin).
- Tests: `tests/Feature/Marketing/MarketingEmailTest.php`.
