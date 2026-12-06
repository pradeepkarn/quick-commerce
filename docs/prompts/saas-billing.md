# Chunk 6 — Plans and subscription billing

Status — **approved 2026-12-06 with the defaults in section 12**, and one addition from the owner: everything is
managed from the admin panel (plans, prices, limits, trial plan and length, grace days, each merchant's plan). Branch
`saas/6-billing`, based on `saas/5-merchants-stores`. Each phase in section 11 is approved separately.

Written 2026-12-06 against `c43e003`.

## 1. Goal

Merchants pay Sprynt a monthly fee for the store panel and apps, on top of the commission on orders. Each merchant is on
one **plan**. A plan sets the monthly price, an optional commission rate, a free trial and limits (stores, products,
staff, riders). The fee is collected by **Razorpay Subscriptions** (UPI AutoPay or card), Sprynt issues a **GST tax
invoice** for every charge, and a merchant who stops paying loses selling after a grace period, but keeps their records.

Out of scope: annual billing, coupons for plans, add-ons (extra stores bought one by one), white-label apps, metered
billing, Razorpay Route, paying from inside the mobile apps (section 9).

## 2. What already exists and is reused

| Area | Today | Chunk 6 use |
| --- | --- | --- |
| Merchants | `seller_profiles` with KYC status (draft, pending, approved, rejected, suspended) | Billing status is **separate** from KYC status. A merchant must be KYC-approved before billing matters. |
| Access | `SellerAccess::can()` gives approved merchants full role permissions and suspended ones only ViewOrders and FulfilOrders | A lapsed subscription narrows permissions the same way (section 7). |
| Store visibility | `StoreAvailability::publicStores()` shows unarchived stores of approved merchants | Also requires a serving subscription. |
| Razorpay | `RazorpayGateway` (orders, payments, refunds, webhooks), `PaymentWebhookService` with webhook dedupe, test/live mode in `PaymentSetting` | Same keys, same webhook endpoint and dedupe; subscription events are routed to the new Billing module. |
| GST invoices | Goods invoices (SP), platform fee invoices to customers (SF), monthly fee invoices to sellers (KF), all from ORIGINITEMS (`config/invoices.php`) | New series for subscription invoices, same supplier details and number style. |
| Commission | `FeeScheduleService` global, date-versioned schedules; `FeeCalculator` resolves a commission slab per vertical and price | A plan may override only the commission rate, through the selection path Chunk 5 kept for this (section 6). |
| Admin | `/admin` Livewire, RBAC via `AdminPermissions` + `permissions:sync`, activity log | New Plans and Subscriptions screens and permissions. |
| Scheduler | `routes/console.php` daily jobs | New `billing:sweep`. |

## 3. Data model

All money is integer paise. Prices on plans are **before GST** (decision D5).

### `plans`
| Column | Notes |
| --- | --- |
| id | |
| code | unique, e.g. `starter`; stable for config and seeders |
| name, description | shown to merchants |
| monthly_price_paise | before GST; 0 allowed (free plan) |
| commission_bps | nullable. Null = use the platform fee schedule. Set = replaces the slab commission rate for this merchant's orders (section 6). |
| max_stores, max_listings_per_store, max_staff, max_riders | nullable = unlimited |
| is_public | listed on the merchant billing page; private plans are assigned by admins (pilots, deals) |
| is_active | inactive plans can't be chosen; current subscribers keep them |
| sort_order | |
| razorpay_plan_id_test, razorpay_plan_id_live | created on save; Razorpay plans can't change price, so a price change creates a new Razorpay plan (section 5.4) |
| timestamps | |

### `billing_settings` (single row, Admin -> Plans & Billing -> Settings)
| Column | Notes |
| --- | --- |
| auto_trial | start the free trial when a merchant's KYC is approved |
| trial_plan_id | whose limits apply during the trial |
| trial_days | length of the free trial |
| grace_days | full access after a failed payment or the trial's end, before selling pauses |

### `merchant_subscriptions`
One current row per merchant (unique partial index on merchant where `ended_at` is null), older rows kept as history.

| Column | Notes |
| --- | --- |
| id | ULID |
| merchant_id | `seller_profiles.id` |
| plan_id | |
| plan_snapshot | json: name, price, GST rate, commission_bps, limits **at the time the plan was taken**; limits and commission are read from here, so editing a plan never changes current subscribers silently |
| status | `trialing`, `active`, `past_due`, `lapsed`, `cancelled`, `complimentary` (section 4) |
| billing | `razorpay` or `manual` (admin-assigned, paid outside Razorpay or free) |
| trial_ends_at, current_period_start, current_period_end, grace_ends_at | |
| cancel_at_period_end | merchant asked to stop at the end of the paid month |
| razorpay_subscription_id, razorpay_mode | |
| ended_at | set when replaced by a new row or cancelled for good |
| timestamps | |

### `subscription_invoices`
| Column | Notes |
| --- | --- |
| id | ULID |
| merchant_subscription_id, merchant_id | |
| number | `SB{fy}-00001`, own series (decision D5 confirms prefix) |
| period_start, period_end | |
| taxable_paise, cgst_paise, sgst_paise, igst_paise, total_paise | CGST+SGST when the merchant's GSTIN state is Haryana, otherwise IGST (same rule as KF invoices) |
| sac, gst_rate | from config, CA to confirm (section 5.5) |
| supplier, recipient | json snapshots (ORIGINITEMS; merchant legal name, GSTIN, address) |
| razorpay_payment_id | unique, nullable for manual payments; makes webhook replays harmless |
| manual_reference | for manual payments (bank transfer UTR) |
| issued_at | |

### `subscription_events`
Append-only log for support and audits: webhook event id, type, old and new status, admin id and note for admin actions.

## 4. Subscription states

```
            ┌──────────── admin assigns ───────────────▶ complimentary (no charge, never lapses)
  approved ─┤
            └─▶ trialing ──trial ends, no mandate──▶ past_due ──grace ends──▶ lapsed
                    │                                   ▲  │                     │
                    │ mandate set up                    │  │ paid                │ paid
                    ▼                                   │  ▼                     ▼
                  active ──charge fails──────────────────┘ active ◀──────────── active
                    │
                    └─ merchant cancels ─▶ active until period end ─▶ cancelled (same effect as lapsed)
```

- **trialing**: full access for the trial length set in admin, from KYC approval (decision D3). No card or UPI needed
  to start.
- **active**: Razorpay charged the current month, or a manual payment was recorded.
- **past_due**: a charge failed or the trial ended without a mandate. **Full access continues** during the grace days
  (decision D4, default 7), with a red banner in the panel and the seller app, and emails.
- **lapsed / cancelled**: selling stops (section 7). Records, finance, KYC and the billing page stay open. Paying again
  makes it **active at once**; nothing is deleted.
- **complimentary**: admin-assigned, free, never lapses (pilot shops, own stores).

Razorpay's own states map onto these. When a charge fails, Razorpay retries it; after 4 failed attempts the
subscription is marked `halted` and sends `subscription.halted`. Sprynt moves to `past_due` on the **first** failure
(`subscription.pending`) so the merchant is warned early, and to `lapsed` only when Sprynt's grace ends, whatever
Razorpay's retry timing is.

## 5. Payments with Razorpay Subscriptions

### 5.1 Starting a subscription
1. Owner opens **Billing** in the web store panel, picks a public plan.
2. Backend creates a Razorpay subscription for the plan's Razorpay plan id (`total_count` covering 10 years, notes with
   the merchant id). If the merchant is still in trial, `start_at` is the trial end, so the first real charge happens
   when the trial ends.
3. The panel opens Razorpay Checkout with `subscription_id`. The merchant approves the mandate with UPI AutoPay or a
   card. Razorpay takes a small authorisation payment and refunds it automatically.
4. Webhooks (`subscription.authenticated`, `subscription.activated`, `subscription.charged`) update the row; the panel
   also verifies the checkout signature so the screen updates without waiting.

### 5.2 Every month
Razorpay charges automatically and sends `subscription.charged`. Sprynt records the payment, moves the period forward,
issues the GST invoice and emails it. Indian rules apply automatically through Razorpay and the bank: the customer's bank
sends a pre-debit notice at least 24 hours before each charge, and recurring charges up to ₹15,000 run without an OTP
after the one-time mandate approval. Plan prices should stay under ₹15,000 a month including GST so charges don't need
the merchant's OTP every month.

### 5.3 Webhooks handled
`subscription.authenticated`, `.activated`, `.charged`, `.pending`, `.halted`, `.cancelled`, `.completed`, `.paused`,
`.resumed`, `.updated`. Same endpoint, signature check and `payment_webhooks` dedupe as order payments; the Payments
module hands `subscription.*` events to Billing through a contract (keeps the module boundary that the architecture tests
check). A nightly reconcile fetches every non-final Razorpay subscription and fixes any missed webhook.

### 5.4 Changing plans and prices
- **Built (Phase 2)**: any plan change is a new Razorpay subscription whose first charge is at the end of the trial or
  of the month already paid; once the merchant approves the mandate, the new plan's limits apply at once and the old
  subscription is cancelled at its cycle end (at once if it was unpaid). No proration (decision D6). Razorpay's own
  "update subscription" is not used, since UPI AutoPay mandates can't always be changed.
- **Upgrade**: new limits apply at once; the new price applies from the next charge (no mid-month proration in v1,
  decision D6).
- **Downgrade**: limits apply when the new mandate is approved; the lower price from the next period. If the merchant is over a new limit (say 3 stores on a 1-store plan), nothing is
  deleted or hidden; they just can't add more until they are under it (section 8).
- **Plan price change by admin**: creates a new Razorpay plan. Current subscribers keep their price until an admin moves
  them (with notice), new subscribers get the new price.
- **Cancel**: stops at the end of the paid period (`cancel_at_period_end`), then `cancelled`.

### 5.5 GST invoices
- Supplier: ORIGINITEMS, the same GSTIN and address as the other platform invoices (`config/invoices.php`).
- Recipient: the merchant's legal name, GSTIN and address from KYC, so merchants can claim input tax credit.
- GST 18%. The SAC needs the CA: sources disagree between 998314, 998315 and 997331 for SaaS subscriptions. Default in
  config: **998315** until the CA confirms. Same treatment of CGST+SGST vs IGST as the KF fee invoices.
- One invoice per successful charge (and per recorded manual payment). Printable page plus PDF download, like the
  existing invoices; listed on the Billing page and in admin.
- The amount sent to Razorpay is price + GST. The invoice splits it back exactly in paise (the same rounding rules as
  the KF invoices).

## 6. Commission per plan

Chunk 5 kept the global, date-versioned fee schedule and left one hook: a per-merchant selection at quote time. Chunk 6
uses it only for the **commission rate**:

- `plans.commission_bps` null → today's slab commission from the active fee schedule (no change).
- Set → that flat rate replaces the slab rate for the merchant's order lines; closing, collection and shipping fees stay
  from the schedule. The rate is taken from the subscription's `plan_snapshot` on the order's quote date and is already
  frozen in each order's fee snapshot, so changing plans never changes past orders.
- Golden money fixtures from Chunk 5 must still match for merchants without a plan rate; new fixtures cover a plan rate.

## 7. When a subscription lapses

Mirrors the Chunk 5 suspension rule ("block new selling immediately; finish accepted orders; keep records"):

| | Lapsed or cancelled |
| --- | --- |
| Customer app | The merchant's stores leave `nearby`, serviceability and catalogue (same as an archived store). Carts at those stores show "store unavailable". |
| Orders already placed | Still visible, can be packed and handed to riders. Refunds and settlements carry on as normal. |
| Store panel and seller app | Read-only: view orders, finish accepted orders, finance, statements, invoices, KYC, Billing. No new products, price/stock changes, store opening, staff or rider changes. A banner explains how to reactivate. |
| Payouts | Continue for money already earned (it is the merchant's money). |
| Riders | A merchant's own riders keep finishing assigned jobs; no new jobs because no new orders. |

Implementation: one `BillingAccess::isServing(merchant)` check used by `StoreAvailability` and by `SellerAccess::can()`
(lapsed → only ViewOrders, FulfilOrders and the new ManageFinance/ManageBilling permissions). KYC suspension is checked
first; billing second.

## 8. Plan limits

Enforced with one `PlanLimits::assertCanAdd(merchant, limit)` call, run from the model events of Store, Listing,
StoreStaff and Rider so every path (panel, app, import, admin) is covered. It throws `PlanLimitReached`, a validation
error on `plan`. The API
answers 422 with a new error code **`plan_limit`** and a message like "Your Starter plan allows 1 store. Upgrade to add
more." Web forms show the same message on the field.

| Limit | Counted as | Checked in |
| --- | --- | --- |
| Stores | unarchived stores of the merchant | a new store, or one brought back from the archive |
| Listings per store | active listings in that store | a listing created active, reactivated, or restored |
| Staff | distinct managers and pickers across the merchant's stores (owner not counted) | a new store staff membership |
| Riders | active merchant riders | a merchant rider created or reactivated |

A merchant with no subscription has no limits (only possible when the admin turns automatic trials off).

Over a limit after a downgrade: existing items stay and keep working; only adding is blocked. Admins can raise limits per
merchant only by assigning a private plan (no one-off overrides in v1).

## 9. Screens

**Super-admin (`/admin`)**
- Plans: list, create, edit (name, description, limits, trial, public/active, commission), price change (creates a new
  Razorpay plan), "sync to Razorpay" status per mode.
- Subscriptions: list with filters (status, plan, trial ending, past due), merchant page tab with current plan, history,
  invoices and events.
- Actions, each written to the activity log with a note: assign plan (Razorpay or manual/complimentary), extend trial,
  extend grace, record manual payment (issues an invoice), cancel now / at period end.
- Permissions: `billing.plans.manage`, `billing.subscriptions.view`, `billing.subscriptions.manage` via
  `AdminPermissions` and `permissions:sync`.

**Store panel (`/seller/billing`, owner only)**
- Current plan, status, trial or next charge date, usage against each limit, plan cards to choose or change, mandate
  setup (Razorpay Checkout), cancel, invoices.
- Banner across the panel when trialing (last 3 days), past due, or lapsed.

**Seller app**
- Read-only: plan name, status and the banner text; usage on the dashboard. **No payment inside the app** (decision D7):
  Apple and Google have rules on selling subscriptions inside apps, so the app tells the owner to manage billing on the
  website, and does not link to a payment page.

**Emails to the owner**: trial ends in 3 days, trial ended, payment failed, grace ends tomorrow, selling paused,
reactivated, invoice for each charge. Push and SMS later.

## 10. Tests

- Plan limits for each limit type, at the limit and after a downgrade; error code and message.
- State machine: trial → active; failed charge → past_due → lapsed by the sweep; payment → active; cancel at period end;
  complimentary never lapses.
- Webhooks: each event type, signature failure, replayed event (no double invoice), out-of-order events, reconcile fixing
  a missed `subscription.charged`.
- Lapsed merchant: stores leave nearby/serviceability/catalogue, cart blocked, accepted orders still packable, panel and
  API refuse catalogue/stock/staff/rider changes with 403, finance and billing stay open.
- Invoices: CGST+SGST vs IGST, paise rounding, numbering per financial year, manual payment invoice.
- Commission: plan rate applies to new orders only; golden fixtures unchanged without a plan rate.
- Architecture: Billing is reached only through its contracts; Payments does not use Billing models and the reverse.
- Admin permissions and activity log entries for each admin action.

## 11. Phases (each approved and checked separately)

| Phase | Deliverable | Acceptance |
| --- | --- | --- |
| 1. Plans, limits and trials | Tables, seeded plans, admin Plans, Settings and Merchants screens (assign complimentary / paid manually / trial, extend trial, history), automatic trial on KYC approval, `billing:start-trials` for existing merchants, plan limits checked whenever a store, active listing, staff member or own rider is added, Billing page on the website (plan, usage), seller app plan card | Limits tests, trial created on approval, existing demo merchants get the trial (decision D8) |
| 2. Razorpay Subscriptions and invoices | Razorpay plan sync, subscribe/change/cancel from the Billing page, webhooks + reconcile, GST invoices and emails, admin subscription screens and actions | Webhook and invoice tests; a test-mode subscription charged from the Razorpay dashboard ("Charge this now") end to end |
| 3. Grace, lapse and commission | `billing:sweep`, past_due/lapsed transitions, store hiding, read-only access, banners and emails; plan commission in `FeeCalculator` | Lapse tests, money fixtures, seeded app flow: lapse hides the store, paying brings it back |

Every phase ends with the Chunk 5 checks: full test suite green, no new PHPStan errors, Pint clean, `npm run
typecheck`, `npm test -w @sprynt/api`, `route:list`, and `migrate:fresh --seed` on a disposable database.

## 11a. Status

All three phases are built on `saas/6-billing` (2026-12-06): `432aee3` plans, trials and limits; `269e9db` Razorpay
Subscriptions and GST invoices; phase 3 grace, lapse, reminders and plan commission. Open: the CA's confirmation of the
SAC (config/billing.php), Razorpay test and live keys, the Razorpay webhook with the subscription events, and a real
test-mode subscription run end to end.

## 12. Decisions for the owner

Defaults are what this plan assumes. Change any of them before Phase 1.

| # | Question | Default |
| --- | --- | --- |
| D1 | Plan lineup and prices (before GST) | **Starter ₹499/month**: 1 store, 300 products, 2 staff, 2 riders. **Growth ₹1,499/month**: 3 stores, 2,000 products per store, 10 staff, 10 riders. **Pro ₹3,999/month**: unlimited. All under ₹15,000 so no monthly OTP. |
| D2 | Commission per plan | Same commission for all plans (schedule rates) in v1; the column exists so a plan can carry a lower rate later. |
| D3 | Free trial | **30 days** from KYC approval, no card or UPI needed to start; Starter limits during the trial. |
| D4 | Grace after a failed payment or trial end | **7 days** of full access with warnings, then selling pauses. |
| D5 | Prices shown | Before GST ("₹499 + 18% GST"), GST invoice from ORIGINITEMS, series prefix `SB`, SAC 998315 until the CA confirms. |
| D6 | Plan changes | Upgrades: limits now, price from next charge. Downgrades: from next period. No proration. |
| D7 | Paying in the mobile apps | No. Web store panel only; the app shows status and says "manage billing on the website". |
| D8 | Existing and pilot merchants | Get a 30-day trial when Phase 1 is deployed; admins can make any of them complimentary. |
| D9 | Annual billing | Later (not in Chunk 6). |
