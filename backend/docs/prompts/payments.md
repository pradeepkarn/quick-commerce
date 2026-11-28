# Payments spec (Razorpay first, more gateways later)

Let customers pay online at checkout, starting with Razorpay (UPI, cards, netbanking, wallets), and keep cash on
delivery. Adding a gateway later (PhonePe, Cashfree, Stripe) must mean one driver class and its keys, with no change to
checkout, orders, refunds or shipping.

Branch: `payments`. Module: `App\Payments` (new), shaped like `App\Shipping` (contracts, drivers, a manager).

## Today

- Cash on delivery is the only method: `PaymentMethod::CashOnDelivery`, `PaymentStatus` pending → completed / cancelled.
- `App\Orders\Contracts\PaymentGatewayInterface` (`process(Order): bool`) and `CashOnDeliveryGateway` exist but nothing
  calls them. They are replaced by the new module.
- `match ($order->payment_method)` is exhaustive on purpose in `OrderService::updateParentOrderStatus`,
  `CustomerRefundService::customerChargedForUndeliveredUnits`, `SellerOrderFulfillmentService` (expected COD) and
  `SellerOrderShippingDetailsLookupService` (is COD). Each must decide prepaid explicitly.
- Fee schedules already have collection rules per payment method (`fee_collection_rules`: `rate_bps` + `fee_amount`).
- Customer refunds are manual payouts (UPI or bank, admin records the UTR).

## Design

`App\Payments\Contracts\PaymentGatewayInterface`, one driver per gateway:

| Method | Does |
|---|---|
| `code(): string` | `razorpay`, `cod` |
| `isOnline(): bool` | false for COD |
| `start(Payment $payment): PaymentStartDto` | Creates the gateway's order; returns what the browser needs (key id, gateway order id, amount, prefill) |
| `verifyReturn(Payment $payment, array $payload): PaymentResultDto` | Checks the browser's return (Razorpay: HMAC-SHA256 signature of `order_id|payment_id`) |
| `parseWebhook(Request $request): ?WebhookEventDto` | Verifies the webhook signature, returns event id, type, gateway ids, amount; null when the signature fails |
| `fetch(Payment $payment): PaymentResultDto` | Asks the gateway for the current state (reconciliation, stuck payments) |
| `refund(Payment $payment, int $amountPaise, string $reference): GatewayRefundDto` | Full or partial refund |

- `PaymentGatewayManager` resolves a driver by code from `config/payments.php` (`drivers` => class map). A new gateway =
  a driver class, a config entry, a `PaymentMethod` case, keys in `.env`.
- Razorpay is called with Laravel `Http` (no SDK), so tests use `Http::fake()` (one fake per test: a second call does not
  override the first).
- `PaymentMethod` gets `Online` (`online`). The order stores the method; the `payments` row stores which gateway took
  it. Every exhaustive `match` above gets an `Online` arm: charged for undelivered units = true, expected COD = 0,
  shipping = Prepaid, payment status follows the `payments` row, not delivery.

## Data

`payments`
- `id` ulid, `order_id` (cascade), `gateway` string(30), `mode` (`test` | `live`).
- `gateway_order_id` (unique per gateway), `gateway_payment_id` (nullable, unique per gateway), `method_detail`
  string(30) nullable (`upi`, `card`, `netbanking`, `wallet`, as the gateway reports).
- `amount_paise`, `currency` (`INR`), `status`: `created`, `authorized`, `captured`, `failed`, `expired`.
- `failure_reason` nullable, `captured_at`, `expires_at`, timestamps.
- One order can have several rows (customer retries after a failure); at most one `captured`.

`payment_webhooks`
- `gateway`, `event_id` (unique together), `event_type`, `payment_id` nullable, `payload` json, `processed_at`,
  `error` nullable. A repeated event is stored once and processed once.

`customer_refunds` (existing): add `gateway`, `gateway_refund_id`, `gateway_status` nullable. A refund on an online
order goes through the gateway; COD refunds stay manual.

`payment_settings` (single row, like `HelpdeskSetting`)
- `cod_enabled` bool (default true), `cod_max_order_paise` nullable (blank = no limit),
  `online_enabled` bool (default false), `online_gateway` (`razorpay`), `mode` (`test` | `live`),
  `pending_expiry_minutes` (default 30).

Keys only in `.env`, never in the database or admin:
`RAZORPAY_TEST_KEY_ID`, `RAZORPAY_TEST_KEY_SECRET`, `RAZORPAY_LIVE_KEY_ID`, `RAZORPAY_LIVE_KEY_SECRET`,
`RAZORPAY_WEBHOOK_SECRET`. `live` mode can be chosen only when `APP_ENV=production` and the live keys are set.

Statuses:
- `OrderStatus` and `SellerOrderStatus` get `PendingPayment`. Failed attempts live on the `payments` row;
  refund states come with P3.
- `payments` also has `flag`, `flag_note`, `gateway_refund_id` for late captures, duplicate captures, amount
  mismatches and failed automatic refunds.
- Seller, admin fulfilment and settlement queries exclude `PendingPayment`.

## Flow

1. **Checkout:** the summary shows the methods the settings allow. COD is hidden above `cod_max_order_paise` and when
   `cod_enabled` is off. At least one method must stay on.
2. **Place (online):** `OrderService::place` runs as today (prices, coupon, stock decrement, seller orders, coupon
   redeemed) but with status `PendingPayment`. It does not fire `OrderPlaced`, clear the cart or send mails yet.
   A `payments` row is created and `start()` returns the Razorpay order.
3. **Pay:** Razorpay Checkout opens (script from `checkout.razorpay.com`). On success the browser posts the result to
   `/orders/{order}/payment-return`; the signature is checked, the payment fetched from Razorpay (captured if only
   authorised) and marked `captured`.
4. **Webhook:** `POST /webhooks/payments/razorpay` (CSRF-exempt, no session). `payment.captured`, `payment.failed`,
   `order.paid`, `refund.processed`, `refund.failed`. The webhook is the final word: it confirms an order even when the
   browser closed before the return.
5. **Confirm (once, from whichever comes first):** order and seller orders → `Placed`, payment status `Completed`, then
   what `place` does today after commit: `OrderPlaced` (fees, cart cleared), buy box refresh, customer and seller mails
   (null email handled).
6. **Fail / retry:** a failed payment leaves the order `PendingPayment`; the customer can retry from the order page
   from the pay page (`/orders/{order}/pay`) until it expires. Retries reuse the same Razorpay order and `payments` row.
7. **Expire:** after `pending_expiry_minutes` with no capture: order and seller orders cancelled, stock restocked,
   coupon released, payment `expired`, no mails (the seller never saw it). Run by `payments:expire-unpaid` every 5
   minutes and checked when the customer opens the pay page. Before cancelling, Razorpay is asked for the order's
   payments in case a webhook was missed.
8. **Late capture:** money captured for an order already expired (or a second capture) → refunded in full
   automatically and flagged for admin.
9. **Amount check:** a capture whose amount differs from the order's grand total is not confirmed; flagged for admin.

## Refunds

- Online orders: existing refund sources (returns, undelivered items, cancellations) call `refund()` instead of waiting
  for a manual payout. Partial refunds allowed up to what was captured minus earlier refunds.
- Sent after the database commit (never from inside a transaction that could still roll back), with receipt
  `refund-{id}`. Status `Processing` (new) until Razorpay reports; `processed` straight away marks it `Paid`.
- Refund status follows `refund.processed` / `refund.failed`; `payments:sync-refunds` (hourly) asks Razorpay about
  refunds still processing after 15 minutes. A gateway that refuses the refund leaves it `Pending` for a manual
  payout; a gateway refund that fails marks it `Failed` and asks the customer for UPI or bank details (the existing
  manual path).
- Customers see "Refunded to your original payment method" with the gateway refund id.

## Fees and settlement

- Gateway charge: a collection rule for `online` in the fee schedule (admin, existing screen). 0% = Khilauna absorbs
  it; e.g. 2% = deducted from the seller's payout. No new fee code.
- Razorpay pays Khilauna; sellers are paid by the existing settlements as today. Razorpay Route (split payouts) is out
  of scope.

## Admin

- **Payment settings** page (new, `payments.manage` permission): COD on/off and max order value, online on/off,
  gateway, test/live mode, pending expiry minutes. Shows the webhook URL to paste into Razorpay, whether keys are set
  (never the keys), the last webhook received, and when the scheduler last ran.
- **Payments** list: order, gateway, method, amount, status, gateway ids, flags (late capture, amount mismatch,
  failed refund); filter by status and date; "Check with gateway" calls `fetch()`.
- Order page: payment attempts and gateway refunds.
- **Reconciliation** `payments:reconcile` daily: fetches yesterday's captured payments from Razorpay and flags any with
  no matching captured row, and any captured row the gateway does not report.

## Security

- Amount always comes from the order, never the browser.
- Signatures compared with `hash_equals`; webhook secret separate from the key secret.
- Confirm runs in a transaction with the order row locked, so the return and the webhook racing confirm once.
- Webhook and return routes throttled; webhook payloads stored as received for audit, with no card data (Razorpay
  sends none).

## Chunks

1. **P1 Module and settings:** `App\Payments` contracts, manager, COD driver, `payments`, `payment_webhooks`,
   `payment_settings`, admin settings page, checkout shows methods by settings (COD limit). Old
   `App\Orders\Contracts\PaymentGatewayInterface` removed.
2. **P2 Razorpay checkout:** Razorpay driver, `PendingPayment` statuses, place → pay → return → confirm, webhook,
   retry, expiry command, late capture and amount checks, `Online` arms in every `match`, prepaid shipping, and
   the fee screen's collection fee per payment method (it had no inputs, and old rules used `cod`).
   Until P3, a paid online order cancelled or returned is refunded by the existing manual payout, so keep live mode
   off until P3 is in.
3. **P3 Refunds:** gateway refunds for online orders, refund webhooks, fallback to manual payout, customer wording.
4. **P4 Admin and reconciliation:** payments list, order page section, "Check with gateway", daily reconcile.

Each chunk: Pest tests (`Http::fake()` for Razorpay), delete `bootstrap/cache/config.php`, `composer ci:check` green,
`npm run build` if JS or CSS changed, stop and report. P2 is checked in a real browser with Razorpay test keys on
local and on staging (webhook needs a public URL, so staging).

## Not in this spec

- Other gateways (the design allows them; each is its own small chunk).
- Razorpay Route / split settlements to sellers, EMI and pay-later rules, saved cards, partial COD.
- Payment-method-specific coupons ("10% off on UPI").

## Open questions

1. Expiry time for unpaid orders: 30 minutes (recommended) or longer?
2. When the customer asks to cancel a paid order before it ships: refund automatically (recommended), or wait for
   admin approval?
3. Should a COD order be convertible to online payment after placing ("Pay now" link)? Recommended no for now.
4. **[CA]** Does collecting payments for sellers into Khilauna's account need anything beyond the TCS already handled
   in settlements (payment aggregator rules apply to Razorpay, not to Khilauna)?

## Next, after the artisan makers module (owner, 2026-11-22)

**Hold, then capture.** Today a paid online order is captured at once, so a cancelled prepaid order still costs the
gateway charge (2% + 18% GST on it) even after the refund. Instead: authorise the payment at checkout (Razorpay
`payment_capture: 0`, manual capture), and **capture only when the package is ready to ship**. A cancellation before
that **voids the hold** (the money is released to the customer, no charge to us). Points to settle in its own spec:
Razorpay auto-captures or releases an uncaptured payment after a set time (check the account's capture settings and
how long holds last for UPI, cards and netbanking), what happens when a seller ships late, partly shipped orders,
and the refund screens and customer messages for a released hold. Written up only; not started.
